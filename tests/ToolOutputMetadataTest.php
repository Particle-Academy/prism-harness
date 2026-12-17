<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Harness\Exceptions\UnmappableContent;
use Prism\Harness\PrismHarness;
use Prism\Harness\Support\UnserialisableResult;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Artifact;
use Prism\Prism\ValueObjects\ToolOutput;
use Tests\Fixtures\Participant;

// An artifact's metadata is stored and replayed as JSON, so it holds only what
// JSON carries as itself: null, booleans, numbers that are finite, text,
// arrays and plain objects of those, and a JsonSerializable whose output is
// one of those. Anything else (a closure, a resource, an object that would be
// written as an empty or partial map) is the tool failing, with the fixed
// text; the other calls of the step keep their own results.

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

/** @return array{0: list<array<string, mixed>>, 1: array<string, int>} the tool_result blocks of each request, and the handler runs */
function toolOutputMetadataSend(Closure $metadata, bool $concurrent = false): array
{
    config()->set('prism.providers.anthropic.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'anthropic');
    config()->set('prism-harness.agent.model', 'claude-sonnet-5-5');
    config()->set('prism-harness.agent.modes.chat.system_prompt', 'p');
    config()->set('prism-harness.agent.modes.chat.tools', ['report', 'lookup']);
    config()->set('concurrency.default', 'sync');

    $runs = ['report' => 0, 'lookup' => 0];
    $report = (new Tool)->as('report')->for('Report.')->withStringParameter('q', 'Q')
        ->using(function (string $q) use (&$runs, $metadata): ToolOutput {
            $runs['report']++;

            return new ToolOutput('report text', [new Artifact('ZGF0YQ==', 'text/plain', $metadata())]);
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
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');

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

/** The artifact metadata stored for the call `$id`, or null when it has no artifact. */
function toolOutputMetadataStored(string $id): mixed
{
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    foreach ($session->thread()->storedMessages()->orderBy('position')->get() as $row) {
        foreach ($row->payload['tool_results'] ?? [] as $result) {
            if (is_array($result) && ($result['tool_call_id'] ?? null) === $id) {
                return $result['artifacts'][0]['metadata'] ?? null;
            }
        }
    }

    return 'no stored result';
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
]);

it('keeps artifact metadata JSON carries as itself, and the result it came with', function (Closure $metadata, mixed $stored): void {
    [$sent, $runs] = toolOutputMetadataSend($metadata);

    $expected = ['toolu_report' => 'report text', 'toolu_lookup' => 'found'];
    expect($runs)->toBe(['report' => 1, 'lookup' => 1])
        ->and($sent[1])->toBe($expected)
        ->and($sent[2])->toBe($expected)
        ->and(toolOutputMetadataStored('toolu_report'))->toBe($stored);
})->with([
    'plain nested arrays' => [fn (): array => ['a' => ['b' => [1, 2.5, null, true, 'text']], 'list' => []],
        ['a' => ['b' => [1, 2.5, null, true, 'text']], 'list' => []]],
    'a JsonSerializable' => [fn (): array => ['x' => new ToolOutputMetadataSerializable],
        ['x' => ['kind' => 'serialized', 'rows' => [1, 2.5, null, true]]]],
    // A plain object, as decoded JSON holds one, is carried as itself; read
    // back, a map with keys is an array.
    'a plain object, nested' => [fn (): array => ['x' => (object) ['a' => 1, 'b' => [(object) ['c' => 'text']]]],
        ['x' => ['a' => 1, 'b' => [['c' => 'text']]]]],
]);

it('refuses with the code, and stores nothing of the step, when a tool the harness does not wrap returns such metadata', function (): void {
    try {
        toolOutputMetadataSend(fn (): array => ['a' => ['b' => fn (): int => 1]], concurrent: true);
        $refusal = null;
    } catch (UnmappableContent $e) {
        $refusal = $e;
    }

    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    expect($refusal?->code())->toBe('unserialisable_value')
        ->and($session->thread()->storedMessages()->where('type', 'tool_result')->count())->toBe(0);
});
