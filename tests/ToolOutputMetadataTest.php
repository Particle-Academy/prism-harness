<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Exceptions\InconsistentHostValue;
use Prism\Harness\Exceptions\UnmappableContent;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Support\UnserialisableResult;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Artifact;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolOutput;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Fixtures\Participant;

// An artifact's metadata is stored and replayed as JSON, so it holds only what
// JSON carries as itself: null, booleans, numbers that are finite, text,
// arrays and plain objects of those, and a JsonSerializable whose output is
// one of those. Anything else (a closure, a resource, an enum, an object that
// would be written as an empty or partial map) is the tool failing, with the
// fixed text; the other calls of the step keep their own results. The value
// is resolved once, and that copy is what is sent, stored and read back,
// with its objects and lists as they were.

final class ToolOutputMetadataPrivateState
{
    public function __construct(private string $secret = 'kept back') {}
}

final class ToolOutputMetadataSerializable implements JsonSerializable
{
    public function jsonSerialize(): mixed
    {
        return ['kind' => 'serialized', 'rows' => [1, 2.5, null, true]];
    }
}

/** Clean the first time it is asked, and not after: only the first answer may count. */
final class ToolOutputMetadataStateful implements JsonSerializable
{
    public static int $calls = 0;

    public function jsonSerialize(): mixed
    {
        return ++self::$calls === 1 ? ['n' => 1] : ['n' => fn (): int => 2];
    }
}

final class ToolOutputMetadataItself implements JsonSerializable
{
    public static int $calls = 0;

    public function jsonSerialize(): mixed
    {
        self::$calls++;

        return $this;
    }
}

/** An artifact whose serialised form says other than its properties. */
readonly class ToolOutputMetadataDisagreeing extends Artifact
{
    public function toArray(): array
    {
        return [...parent::toArray(), 'metadata' => (object) ['stored' => 'other']];
    }
}

/** An artifact subclass whose serialised form agrees with its properties. */
readonly class ToolOutputMetadataAgreeing extends Artifact {}

enum ToolOutputMetadataBacked: string
{
    case One = 'one';
}

enum ToolOutputMetadataPure
{
    case One;
}

function toolOutputMetadataSession(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/** @return array{0: list<array<string, mixed>>, 1: array<string, int>} the tool_result blocks of each request, and the handler runs */
function toolOutputMetadataSend(Closure $metadata, bool $concurrent = false, ?Closure $output = null): array
{
    config()->set('prism.providers.anthropic.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'anthropic');
    config()->set('prism-harness.agent.model', 'claude-sonnet-5-5');
    config()->set('prism-harness.agent.modes.chat.system_prompt', 'p');
    config()->set('prism-harness.agent.modes.chat.tools', ['report', 'lookup']);
    config()->set('concurrency.default', 'sync');

    $runs = ['report' => 0, 'lookup' => 0];
    $report = (new Tool)->as('report')->for('Report.')->withStringParameter('q', 'Q')
        ->using(function (string $q) use (&$runs, $metadata, $output): ToolOutput {
            $runs['report']++;

            return $output instanceof Closure ? $output() : new ToolOutput('report text', [new Artifact('ZGF0YQ==', 'text/plain', $metadata())]);
        });
    $lookup = (new Tool)->as('lookup')->for('Look up.')->withStringParameter('q', 'Q')
        ->using(function (string $q) use (&$runs): string {
            $runs['lookup']++;

            return 'found';
        });
    if ($concurrent) {
        $report->concurrent();
        $lookup->concurrent();
    }
    app(ToolRegistry::class)->registerMany([$report, $lookup]);

    $reply = fn (array $content, string $stop): string => (string) json_encode(['id' => 'msg', 'type' => 'message', 'role' => 'assistant',
        'model' => 'claude-sonnet-5-5', 'content' => $content, 'stop_reason' => $stop, 'stop_sequence' => null,
        'usage' => ['input_tokens' => 3, 'output_tokens' => 2]]);
    Http::preventStrayRequests();
    Http::fakeSequence()
        ->push($reply([['type' => 'tool_use', 'id' => 'toolu_report', 'name' => 'report', 'input' => ['q' => 'x']],
            ['type' => 'tool_use', 'id' => 'toolu_lookup', 'name' => 'lookup', 'input' => ['q' => 'y']]], 'tool_use'))
        ->push($reply([['type' => 'text', 'text' => 'done']], 'end_turn'))
        ->push($reply([['type' => 'text', 'text' => 'again']], 'end_turn'));
    $session = toolOutputMetadataSession();

    $session->send('go');
    // The next turn replays the step from the stored thread.
    $session->send('next');

    $sent = [];
    foreach (Http::recorded()->all() as [$request]) {
        $results = [];
        foreach (json_decode((string) $request->body(), true)['messages'] as $message) {
            foreach (is_array($message['content']) ? $message['content'] : [] as $block) {
                if (($block['type'] ?? null) === 'tool_result') {
                    $results[(string) $block['tool_use_id']] = $block['content'];
                }
            }
        }
        $sent[] = $results;
    }

    return [$sent, $runs];
}

/** The artifact metadata of the call `$id`, as the thread reads it back; null when it has no artifact. */
function toolOutputMetadataStored(string $id): mixed
{
    foreach (toolOutputMetadataSession()->thread()->messages() as $message) {
        if (! $message instanceof ToolResultMessage) {
            continue;
        }
        foreach ($message->toolResults as $result) {
            if ($result->toolCallId === $id) {
                return ($result->artifacts[0] ?? null)?->metadata;
            }
        }
    }

    return 'no stored result';
}

/** The artifact metadata of the call `$id`, as the stored row's JSON holds it. */
function toolOutputMetadataStoredJson(string $id): string
{
    foreach (toolOutputMetadataSession()->thread()->storedMessages()->where('type', 'tool_result')->get() as $row) {
        $payload = json_decode((string) $row->getRawOriginal('payload'));
        foreach ($payload->tool_results ?? [] as $result) {
            if (($result->tool_call_id ?? null) === $id) {
                return (string) json_encode($result->artifacts[0]->metadata ?? null);
            }
        }
    }

    return 'no stored result';
}

/** @return array<string, mixed> metadata `$levels` arrays deep, itself the first */
function toolOutputMetadataNest(int $levels): array
{
    $value = [];
    for ($level = 1; $level < $levels; $level++) {
        $value = ['x' => $value];
    }

    return $value;
}

it('records a tool whose artifact metadata JSON cannot carry as itself as the tool failing, and its sibling keeps its result', function (Closure $metadata): void {
    [$sent, $runs] = toolOutputMetadataSend($metadata);

    $expected = ['toolu_report' => UnserialisableResult::MESSAGE, 'toolu_lookup' => 'found'];
    expect($runs)->toBe(['report' => 1, 'lookup' => 1])
        ->and($sent)->toHaveCount(3)
        ->and($sent[1])->toBe($expected)
        ->and($sent[2])->toBe($expected)
        ->and(toolOutputMetadataStored('toolu_report'))->toBeNull();
})->with([
    'a closure' => [fn (): array => ['x' => fn (): int => 1]],
    'a resource' => [fn (): array => ['x' => fopen('php://memory', 'r')]],
    'an object with private properties' => [fn (): array => ['x' => new ToolOutputMetadataPrivateState]],
    'a closure nested in arrays' => [fn (): array => ['a' => ['b' => ['c' => [1, fn (): int => 1]]]]],
    'an object nested in arrays' => [fn (): array => ['a' => [['b' => new ToolOutputMetadataPrivateState]]]],
    'a number that is not finite, nested' => [fn (): array => ['a' => ['b' => NAN]]],
    'a closure in a plain object' => [fn (): array => ['x' => (object) ['a' => (object) ['b' => fn (): int => 1]]]],
    'a JsonSerializable whose output holds a closure' => [fn (): array => ['x' => new class implements JsonSerializable
    {
        public function jsonSerialize(): mixed
        {
            return ['inner' => fn (): int => 1];
        }
    }]],
    'a backed enum' => [fn (): array => ['x' => ToolOutputMetadataBacked::One]],
    'a pure enum' => [fn (): array => ['x' => ToolOutputMetadataPure::One]],
    'a DateTime' => [fn (): array => ['x' => new DateTimeImmutable('2020-01-01T00:00:00Z')]],
    'an ArrayObject' => [fn (): array => ['x' => new ArrayObject(['a' => 1])]],
    'a plain object that holds itself' => [function (): array {
        $object = new stdClass;
        $object->self = $object;

        return ['x' => $object];
    }],
]);

it('keeps artifact metadata JSON carries as itself, sent, stored and read back with its objects and lists as they were', function (Closure $metadata, string $json, array $read): void {
    [$sent, $runs] = toolOutputMetadataSend($metadata);

    $expected = ['toolu_report' => 'report text', 'toolu_lookup' => 'found'];
    $back = toolOutputMetadataStored('toolu_report');
    expect($runs)->toBe(['report' => 1, 'lookup' => 1])
        ->and($sent[1])->toBe($expected)
        ->and($sent[2])->toBe($expected)
        ->and(toolOutputMetadataStoredJson('toolu_report'))->toBe($json)
        ->and(json_encode((new Artifact('ZGF0YQ==', 'text/plain', is_array($back) ? $back : []))->toArray()['metadata']))->toBe($json)
        ->and($back)->toEqual($read);
})->with([
    'plain nested arrays' => [fn (): array => ['a' => ['b' => [1, 2.5, null, true, 'text']], 'list' => []],
        '{"a":{"b":[1,2.5,null,true,"text"]},"list":[]}', ['a' => (object) ['b' => [1, 2.5, null, true, 'text']], 'list' => []]],
    'a JsonSerializable' => [fn (): array => ['x' => new ToolOutputMetadataSerializable],
        '{"x":{"kind":"serialized","rows":[1,2.5,null,true]}}', ['x' => (object) ['kind' => 'serialized', 'rows' => [1, 2.5, null, true]]]],
    'a plain object, nested' => [fn (): array => ['x' => (object) ['a' => 1, 'b' => [(object) ['c' => 'text']]]],
        '{"x":{"a":1,"b":[{"c":"text"}]}}', ['x' => (object) ['a' => 1, 'b' => [(object) ['c' => 'text']]]]],
    'an empty object' => [fn (): array => ['x' => new stdClass],
        '{"x":{}}', ['x' => new stdClass]],
    'an empty object and an empty list, two deep' => [fn (): array => ['x' => (object) ['y' => new stdClass, 'z' => []]],
        '{"x":{"y":{},"z":[]}}', ['x' => (object) ['y' => new stdClass, 'z' => []]]],
    'an object with numeric keys' => [fn (): array => ['x' => (object) ['0' => 'a', '1' => 'b']],
        '{"x":{"0":"a","1":"b"}}', ['x' => (object) ['0' => 'a', '1' => 'b']]],
]);

it("takes a JsonSerializable's output once, and sends, stores and reads back that answer", function (): void {
    ToolOutputMetadataStateful::$calls = 0;
    [$sent, $runs] = toolOutputMetadataSend(fn (): array => ['x' => new ToolOutputMetadataStateful]);

    $expected = ['toolu_report' => 'report text', 'toolu_lookup' => 'found'];
    expect(ToolOutputMetadataStateful::$calls)->toBe(1)
        ->and($runs)->toBe(['report' => 1, 'lookup' => 1])
        ->and($sent[1])->toBe($expected)
        ->and($sent[2])->toBe($expected)
        ->and(toolOutputMetadataStoredJson('toolu_report'))->toBe('{"x":{"n":1}}');
});

it("takes a JsonSerializable's output once in a host's tool result, and stores that answer", function (): void {
    ToolOutputMetadataStateful::$calls = 0;
    toolOutputMetadataSession()->thread()->record([
        new UserMessage('Do.'),
        new AssistantMessage('', [new ToolCall('call_h', 'lookup', ['q' => 'h'])]),
        new ToolResultMessage([new ToolResult('call_h', 'lookup', ['q' => 'h'], 'host', null,
            [new Artifact('ZGF0YQ==', 'text/plain', ['x' => new ToolOutputMetadataStateful])])]),
    ]);

    expect(ToolOutputMetadataStateful::$calls)->toBe(1)
        ->and(toolOutputMetadataStoredJson('call_h'))->toBe('{"x":{"n":1}}');
});

it('refuses a JsonSerializable that answers with itself at once, as the tool failing', function (): void {
    ToolOutputMetadataItself::$calls = 0;
    [$sent] = toolOutputMetadataSend(fn (): array => ['x' => new ToolOutputMetadataItself]);

    expect(ToolOutputMetadataItself::$calls)->toBe(1)
        ->and($sent[1])->toBe(['toolu_report' => UnserialisableResult::MESSAGE, 'toolu_lookup' => 'found']);
});

// The stored row holds the metadata inside its own containers, so 506 levels
// of metadata are the most a row can store and read back; deeper is the tool
// failing, never the whole turn refused or a stored row that cannot be read.
it('keeps metadata as deep as the stored row can hold, and makes one level deeper the tool failing', function (int $levels, string $report): void {
    [$sent, $runs] = toolOutputMetadataSend(fn (): array => toolOutputMetadataNest($levels));

    $expected = ['toolu_report' => $report, 'toolu_lookup' => 'found'];
    expect($runs)->toBe(['report' => 1, 'lookup' => 1])
        ->and($sent)->toHaveCount(3)
        ->and($sent[1])->toBe($expected)
        ->and($sent[2])->toBe($expected)
        ->and(toolOutputMetadataSession()->thread()->storedMessages()->where('type', 'tool_result')->count())->toBe(1);
})->with([
    'the deepest the row holds' => [506, 'report text'],
    'one level deeper' => [507, UnserialisableResult::MESSAGE],
    'two levels deeper' => [508, UnserialisableResult::MESSAGE],
]);

it('refuses with the code, and stores nothing of the step, when a tool the harness does not wrap returns such metadata', function (): void {
    try {
        toolOutputMetadataSend(fn (): array => ['a' => ['b' => fn (): int => 1]], concurrent: true);
        $refusal = null;
    } catch (UnmappableContent $e) {
        $refusal = $e;
    }

    expect($refusal?->code())->toBe('unserialisable_value')
        ->and(toolOutputMetadataSession()->thread()->storedMessages()->where('type', 'tool_result')->count())->toBe(0);
});

/** @return list<string> every stored row's payload, as the database holds it */
function toolOutputMetadataRawRows(): array
{
    return array_map('strval', DB::table('harness_thread_messages')->orderBy('position')->pluck('payload')->all());
}

/** Whether every stored row reads back as JSON, as arrays and as objects alike. */
function toolOutputMetadataRowsReadable(): bool
{
    foreach (toolOutputMetadataRawRows() as $raw) {
        if (! is_array(json_decode($raw, true)) || ! json_decode($raw) instanceof stdClass) {
            return false;
        }
    }

    return true;
}

// A tool the harness does not wrap (here, one that runs concurrently) reaches
// the write with its value as it returned it. The write measures the ROW the
// value sits in, so metadata the row could store but not read back is refused
// with the code, and nothing of the step is stored: every row the thread
// holds reads back.
it('stores metadata from a tool the harness does not wrap only as deep as the stored row can read back', function (int $levels, bool $kept): void {
    $refusal = null;
    try {
        toolOutputMetadataSend(fn (): array => toolOutputMetadataNest($levels), concurrent: true);
    } catch (UnmappableContent $e) {
        $refusal = $e;
    }

    $results = toolOutputMetadataSession()->thread()->storedMessages()->where('type', 'tool_result')->count();
    expect(toolOutputMetadataRowsReadable())->toBeTrue()
        ->and($refusal?->code())->toBe($kept ? null : 'unserialisable_value')
        ->and($refusal?->getMessage())->toBe($kept ? null : 'A value in this message cannot be stored as JSON, so the message was not recorded.')
        ->and($results)->toBe($kept ? 1 : 0)
        ->and(json_encode(toolOutputMetadataStored('toolu_report'), 0, 1024))->toBe(json_encode($kept ? toolOutputMetadataNest($levels) : 'no stored result', 0, 1024));
})->with([
    'the deepest the row holds' => [506, true],
    'one level deeper' => [507, false],
    'two levels deeper' => [508, false],
]);

// A host's own write is measured the same way, and refused before anything
// is written: no row of the write is stored, and the thread still reads.
it("refuses a host's tool result whose metadata the stored row could not read back, and writes nothing", function (int $levels, bool $kept): void {
    $refusal = null;
    try {
        toolOutputMetadataSession()->thread()->record([
            new UserMessage('Do.'),
            new AssistantMessage('', [new ToolCall('call_h', 'lookup', ['q' => 'h'])]),
            new ToolResultMessage([new ToolResult('call_h', 'lookup', ['q' => 'h'], 'host', null,
                [new Artifact('ZGF0YQ==', 'text/plain', toolOutputMetadataNest($levels))])]),
        ]);
    } catch (UnmappableContent $e) {
        $refusal = $e;
    }

    expect(toolOutputMetadataRowsReadable())->toBeTrue()
        ->and($refusal?->code())->toBe($kept ? null : 'unserialisable_value')
        ->and($refusal?->getMessage())->toBe($kept ? null : 'A value in this message cannot be stored as JSON, so the message was not recorded.')
        ->and(toolOutputMetadataRawRows())->toHaveCount($kept ? 3 : 0)
        ->and(json_encode(toolOutputMetadataStored('call_h'), 0, 1024))->toBe(json_encode($kept ? toolOutputMetadataNest($levels) : 'no stored result', 0, 1024));
})->with([
    'the deepest the row holds' => [506, true],
    'one level deeper' => [507, false],
    'two levels deeper' => [508, false],
]);

// A tool's returned artifact whose serialised form disagrees with its own
// properties is the tool failing, with the bare inconsistent_host_value
// message: what the thread stores and what the model is sent is that text,
// never the artifact read one way or the other. Its sibling keeps its result.
it('records a tool whose returned artifact disagrees with its own serialised form as the tool failing, with the bare message', function (): void {
    $message = InconsistentHostValue::of('tool result')->getMessage();
    [$sent, $runs] = toolOutputMetadataSend(fn (): array => [], output: fn (): ToolOutput => new ToolOutput('report text',
        [new ToolOutputMetadataDisagreeing('ZGF0YQ==', 'text/plain', ['real' => 1])]));

    $expected = ['toolu_report' => $message, 'toolu_lookup' => 'found'];
    expect($message)->toBe('The tool result passed to the harness does not match its own serialised form, so it was refused.')
        ->and($runs)->toBe(['report' => 1, 'lookup' => 1])
        ->and($sent[1])->toBe($expected)
        ->and($sent[2])->toBe($expected)
        ->and(toolOutputMetadataStored('toolu_report'))->toBeNull()
        ->and(DB::table('harness_thread_messages')->where('type', 'tool_result')->value('payload'))->not->toContain('real')
        ->and(DB::table('harness_thread_messages')->where('type', 'tool_result')->value('payload'))->not->toContain('other');
});

it('keeps a returned artifact subclass that agrees with its own serialised form', function (): void {
    [$sent] = toolOutputMetadataSend(fn (): array => [], output: fn (): ToolOutput => new ToolOutput('report text',
        [new ToolOutputMetadataAgreeing('ZGF0YQ==', 'text/plain', ['real' => 1])]));

    expect($sent[1])->toBe(['toolu_report' => 'report text', 'toolu_lookup' => 'found'])
        ->and(toolOutputMetadataStoredJson('toolu_report'))->toBe('{"real":1}');
});

it("refuses a host's tool result holding an artifact that disagrees with its own serialised form, and writes nothing", function (): void {
    $refusal = null;
    try {
        toolOutputMetadataSession()->thread()->record([
            new UserMessage('Do.'),
            new AssistantMessage('', [new ToolCall('call_h', 'lookup', ['q' => 'h'])]),
            new ToolResultMessage([new ToolResult('call_h', 'lookup', ['q' => 'h'], 'host', null,
                [new ToolOutputMetadataDisagreeing('ZGF0YQ==', 'text/plain', ['real' => 1])])]),
        ]);
    } catch (InconsistentHostValue $e) {
        $refusal = $e;
    }

    expect($refusal?->code())->toBe('inconsistent_host_value')
        ->and($refusal?->getMessage())->toBe('The tool result passed to the harness does not match its own serialised form, so it was refused.')
        ->and(toolOutputMetadataRawRows())->toBe([]);
});

// A tool the harness does not wrap (here, one that runs concurrently) reaches
// the write with the artifact as it returned it: core has already run it and
// sent its result, so the write refuses the step with the code, and nothing
// of the step is stored.
it('refuses with the code, and stores nothing of the step, when a tool the harness does not wrap returns a disagreeing artifact', function (): void {
    $refusal = null;
    try {
        toolOutputMetadataSend(fn (): array => [], concurrent: true, output: fn (): ToolOutput => new ToolOutput('report text',
            [new ToolOutputMetadataDisagreeing('ZGF0YQ==', 'text/plain', ['real' => 1])]));
    } catch (InconsistentHostValue $e) {
        $refusal = $e;
    }

    expect($refusal?->code())->toBe('inconsistent_host_value')
        ->and(toolOutputMetadataSession()->thread()->storedMessages()->where('type', 'tool_result')->count())->toBe(0);
});
