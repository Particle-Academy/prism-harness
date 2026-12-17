<?php

declare(strict_types=1);

// The value objects a host passes (tool calls, approval requests, tool
// results and decisions) are checked against their own serialised form. One
// whose properties say one thing and whose toArray() says another, on a field
// core defines, is refused before anything happens: nothing is recorded, no
// handler runs and no event fires. A subclass that only adds fields of its own
// passes. Output-only checks: handlers, events, stored rows.

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Events\ToolApproved;
use Prism\Harness\Events\ToolDenied;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Exceptions\InconsistentHostValue;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\Plans\Plans;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Subagents\RunTrees;
use Prism\Harness\Subagents\SubagentRunner;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Fixtures\Participant;
use Tests\Support\G360;

/** A call stored with other fields than its properties (or only extra ones). */
class HostValuesStoredCall extends ToolCall
{
    /** @var array<string, mixed> */
    public array $as = [];

    public function toArray(): array
    {
        return [...parent::toArray(), ...$this->as];
    }
}

/** A request stored with other fields than its properties. */
readonly class HostValuesStoredRequest extends ToolApprovalRequest
{
    /** @param  array<string, mixed>  $as */
    public function __construct(string $approvalId, string $toolCallId, public array $as = [])
    {
        parent::__construct($approvalId, $toolCallId);
    }

    public function toArray(): array
    {
        return [...parent::toArray(), ...$this->as];
    }
}

/** A decision stored with other fields than its properties. */
readonly class HostValuesStoredDecision extends ToolApprovalResponse
{
    /** @param  array<string, mixed>  $as */
    public function __construct(string $approvalId, bool $approved, public array $as = [])
    {
        parent::__construct($approvalId, $approved);
    }

    public function toArray(): array
    {
        return [...parent::toArray(), ...$this->as];
    }
}

/** A result stored with other fields than its properties. */
readonly class HostValuesStoredResult extends ToolResult
{
    /** @param  array<string, mixed>  $as */
    public function __construct(string $toolCallId, string $toolName, array $args, mixed $result, ?string $resultId, public array $as = [])
    {
        parent::__construct($toolCallId, $toolName, $args, $result, $resultId);
    }

    public function toArray(): array
    {
        return [...parent::toArray(), ...$this->as];
    }
}

beforeEach(function (): void {
    Http::preventStrayRequests();
    G360::reset();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['echo', 'later']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['later', 'echo']);
    foreach ([ModeRegistry::class, PrismHarness::class, AgentRuntime::class, SubagentRunner::class, RunTrees::class, Plans::class] as $class) {
        app()->forgetInstance($class);
    }
    $this->ran = [];
    $this->events = [];
    $events = &$this->events;
    app(ToolRegistry::class)->register(hostValuesTool('echo', $this->ran));
    Event::listen(ToolApproved::class, function (ToolApproved $e) use (&$events): void {
        $events[] = 'approved';
    });
    Event::listen(ToolDenied::class, function (ToolDenied $e) use (&$events): void {
        $events[] = 'denied';
    });
});

function hostValuesTool(string $name, array &$ran): Tool
{
    return (new Tool)->as($name)->for(ucfirst($name).'.')->withStringParameter('x', 'X')
        ->using(function (string $x) use (&$ran, $name): string {
            $ran[] = $name.':'.$x;

            return $name.'-ran';
        });
}

function hostValuesSession(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

function hostValuesTry(Closure $work): string
{
    try {
        $out = $work();
        if ($out instanceof Generator) {
            iterator_to_array($out, false);
        }

        return 'recorded';
    } catch (Throwable $e) {
        return $e::class;
    }
}

/** Record a host step, register `later` (not supplied when it parked), approve `$approve`, then send a new message. */
function hostValuesParkAndApprove(array $calls, array $requests, array $approve, array &$ran): void
{
    hostValuesTry(fn () => hostValuesSession()->thread()->record([new UserMessage('Do.'), new AssistantMessage('', $calls, toolApprovalRequests: $requests)]));
    app(ToolRegistry::class)->register(hostValuesTool('later', $ran));
    G360::text('Resolved.');
    G360::text('Again.');
    hostValuesTry(fn () => hostValuesSession()->decide(array_map(fn (string $id) => new ToolApprovalResponse($id, true), $approve)));
    hostValuesTry(fn () => hostValuesSession()->send('Next.'));
}

/** Park a host step asking about `echo` (call_a, apr_a) and `later` (call_b, apr_b), both supplied. */
function hostValuesParkSupplied(array &$ran): void
{
    app(ToolRegistry::class)->register(hostValuesTool('later', $ran));
    hostValuesSession()->thread()->record([new UserMessage('Do.'), new AssistantMessage('', [
        new ToolCall('call_a', 'echo', ['x' => 'a'], 'call_a'),
        new ToolCall('call_b', 'later', ['x' => 'b'], 'call_b'),
    ], toolApprovalRequests: [new ToolApprovalRequest('apr_a', 'call_a'), new ToolApprovalRequest('apr_b', 'call_b')])]);
}

/** @return list<array{approval_id: mixed, approved: mixed}> every stored decision row's decisions, oldest first (not the results that repeat them) */
function hostValuesStoredDecisions(): array
{
    $decisions = [];
    foreach (DB::table('harness_thread_messages')->where('type', 'tool_result')->orderBy('position')->pluck('payload') as $payload) {
        $row = json_decode((string) $payload, true);
        if (($row['tool_results'] ?? []) !== [] || isset($row['harness_answers_step'])) {
            continue;
        }
        foreach ($row['tool_approval_responses'] ?? [] as $response) {
            $decisions[] = ['approval_id' => $response['approval_id'] ?? null, 'approved' => $response['approved'] ?? null];
        }
    }

    return $decisions;
}

const HOST_VALUES_REFUSAL = 'Prism\Harness\Exceptions\InconsistentHostValue';

/** @return list<array{type: string, payload: array<array-key, mixed>}> every stored row */
function hostValuesRows(): array
{
    return DB::table('harness_thread_messages')->orderBy('position')->get()
        ->map(fn ($row): array => ['type' => $row->type, 'payload' => json_decode((string) $row->payload, true)])->all();
}

it('refuses a tool call whose serialised form differs from its properties, and records nothing', function (array $as, string $id): void {
    $call = new HostValuesStoredCall($id, 'echo', ['x' => 'boom'], $id);
    $call->as = $as;
    app(ToolRegistry::class)->register(hostValuesTool('later', $this->ran));
    $out = hostValuesTry(fn () => hostValuesSession()->thread()->record([new UserMessage('Do.'), new AssistantMessage('', [$call], toolApprovalRequests: [new ToolApprovalRequest('apr_l', $id)])]));
    $decided = hostValuesTry(fn () => hostValuesSession()->decide([new ToolApprovalResponse('apr_l', true)]));

    expect($out)->toBe(HOST_VALUES_REFUSAL)
        ->and($decided)->toBe(ApprovalNotPending::class)
        ->and(hostValuesRows())->toBe([])
        ->and($this->ran)->toBe([])
        ->and($this->events)->toBe([]);
})->with([
    'another tool' => [['name' => 'later'], 'call_l'],
    'another id' => [['id' => 'call_e', 'result_id' => 'call_e'], 'call_l'],
    'other arguments' => [['arguments' => ['x' => 'other']], 'call_l'],
    'stored as unusable, a field core writes only for such a call' => [['arguments_malformed' => true], 'call_l'],
]);

it('refuses an approval request whose serialised form differs from its properties, and records nothing', function (array $as): void {
    $out = hostValuesTry(fn () => hostValuesSession()->thread()->record([new UserMessage('Do.'), new AssistantMessage('',
        [new ToolCall('call_l', 'later', ['x' => 'boom'], 'call_l')], toolApprovalRequests: [new HostValuesStoredRequest('apr_x', 'call_x', $as)])]));

    expect($out)->toBe(HOST_VALUES_REFUSAL)
        ->and(hostValuesRows())->toBe([])
        ->and($this->ran)->toBe([])
        ->and($this->events)->toBe([]);
})->with([
    'stored naming another call' => [['tool_call_id' => 'call_l']],
    'stored naming another call and approval' => [['tool_call_id' => 'call_l', 'approval_id' => 'apr_l']],
]);

it('refuses an approval request stored with an arguments marker it does not carry, and records nothing', function (): void {
    $out = hostValuesTry(fn () => hostValuesSession()->thread()->record([new UserMessage('Do.'), new AssistantMessage('',
        [new ToolCall('call_l', 'later', ['x' => 'boom'], 'call_l')], toolApprovalRequests: [new HostValuesStoredRequest('apr_l', 'call_l', ['arguments_format' => 1])])]));

    expect($out)->toBe(HOST_VALUES_REFUSAL)
        ->and(hostValuesRows())->toBe([])
        ->and($this->ran)->toBe([])
        ->and($this->events)->toBe([]);
});

it('refuses a tool result whose serialised form differs from its properties, and records nothing more', function (array $as): void {
    hostValuesParkSupplied($this->ran);
    $before = hostValuesRows();
    $out = hostValuesTry(fn () => hostValuesSession()->thread()->record([new ToolResultMessage([
        new HostValuesStoredResult('call_zz', 'echo', ['x' => 'zz'], 'host', 'call_zz', $as),
    ])]));

    expect($out)->toBe(HOST_VALUES_REFUSAL)
        ->and(hostValuesRows())->toBe($before)
        ->and($this->ran)->toBe([])
        ->and($this->events)->toBe([]);
})->with([
    'stored for another call' => [['tool_call_id' => 'call_b', 'tool_name' => 'later', 'args' => ['x' => 'b'], 'tool_call_result_id' => 'call_b']],
    'stored with another result' => [['result' => 'other']],
]);

it('refuses a decision whose serialised form differs from its properties, before anything happens', function (string $how, array $decisions): void {
    hostValuesParkSupplied($this->ran);
    $before = hostValuesRows();
    G360::text('Resolved.');
    $out = hostValuesTry(fn () => $how === 'stream' ? hostValuesSession()->streamDecision($decisions) : hostValuesSession()->decide($decisions));

    expect($out)->toBe(HOST_VALUES_REFUSAL)
        ->and(hostValuesRows())->toBe($before)
        ->and(hostValuesSession()->thread()->pendingApprovalIds())->toBe(['apr_a', 'apr_b'])
        ->and($this->ran)->toBe([])
        ->and($this->events)->toBe([]);
})->with([
    'a denial stored as an approval' => ['decide', [new HostValuesStoredDecision('apr_b', false, ['approved' => true]), new ToolApprovalResponse('apr_a', false)]],
    'an approval stored as a denial' => ['decide', [new HostValuesStoredDecision('apr_b', true, ['approved' => false]), new ToolApprovalResponse('apr_a', false)]],
    'stored for another approval' => ['decide', [new HostValuesStoredDecision('apr_a', true, ['approval_id' => 'apr_b'])]],
    'stored for an approval never issued' => ['decide', [new HostValuesStoredDecision('apr_a', true, ['approval_id' => 'apr_zz']), new ToolApprovalResponse('apr_b', false)]],
    'streamed, an approval stored as a denial' => ['stream', [new HostValuesStoredDecision('apr_b', true, ['approved' => false]), new ToolApprovalResponse('apr_a', false)]],
]);

it('refuses a request passed to approve() whose serialised form names another approval', function (): void {
    hostValuesParkSupplied($this->ran);
    $before = hostValuesRows();
    G360::text('Resolved.');
    $out = hostValuesTry(fn () => hostValuesSession()->approve(new HostValuesStoredRequest('apr_a', 'call_a', ['approval_id' => 'apr_b'])));

    expect($out)->toBe(HOST_VALUES_REFUSAL)
        ->and(hostValuesRows())->toBe($before)
        ->and($this->ran)->toBe([])
        ->and($this->events)->toBe([]);
});

it('runs a call whose tool was supplied when it parked, once approved', function (): void {
    app(ToolRegistry::class)->register(hostValuesTool('later', $this->ran));
    hostValuesParkAndApprove([new ToolCall('call_l', 'later', ['x' => 'boom'], 'call_l')], [new ToolApprovalRequest('apr_l', 'call_l')], ['apr_l'], $this->ran);

    expect($this->ran)->toBe(['later:boom']);
});

it('accepts a subclass that only adds fields of its own, and stores it as core does', function (): void {
    app(ToolRegistry::class)->register(hostValuesTool('later', $this->ran));
    $call = new HostValuesStoredCall('call_l', 'later', ['x' => 'boom'], 'call_l');
    $call->as = ['host_note' => 'kept out'];
    $out = hostValuesTry(fn () => hostValuesSession()->thread()->record([new UserMessage('Do.'), new AssistantMessage('', [$call],
        toolApprovalRequests: [new HostValuesStoredRequest('apr_l', 'call_l', ['host_note' => 'x'])])]));
    G360::text('Resolved.');
    $decided = hostValuesTry(fn () => hostValuesSession()->decide([new HostValuesStoredDecision('apr_l', true, ['host_note' => 'y'])]));
    $step = collect(hostValuesRows())->firstWhere('type', 'assistant')['payload'];

    expect($out)->toBe('recorded')
        ->and($decided)->toBe('recorded')
        ->and($this->ran)->toBe(['later:boom'])
        ->and($this->events)->toBe(['approved'])
        ->and(json_encode($step))->not->toContain('host_note');
});

it('refuses a usable call when an item also names a refused call, and never runs it: the row is sealed once', function (): void {
    $first = hostValuesTry(fn () => hostValuesSession()->thread()->record([new UserMessage('Go.'), new AssistantMessage('', [
        new ToolCall('fc_v', 'echo', '{"x":"hi"}', 'call_v'),
        new ToolCall('fc_m', 'echo', 'RAW not json', 'call_m'),
    ], additionalContent: ['output_items' => [
        ['type' => 'function_call', 'id' => 'fc_m', 'call_id' => 'call_v', 'name' => 'echo', 'arguments' => '{"x":"hi"}'],
        ['type' => 'function_call', 'id' => 'fc_x', 'call_id' => 'call_m', 'name' => 'echo', 'arguments' => 'RAW twin'],
    ]], toolApprovalRequests: [new ToolApprovalRequest('apr_v', 'fc_v'), new ToolApprovalRequest('apr_m', 'fc_m')])]));
    G360::text('Done.');
    hostValuesTry(fn () => hostValuesSession()->decide([new ToolApprovalResponse('apr_v', true), new ToolApprovalResponse('apr_m', true)]));
    $step = collect(hostValuesRows())->firstWhere('type', 'assistant')['payload'];

    expect($first)->toBe('recorded')
        ->and($step['tool_calls'][0]['arguments'])->toBe(']')
        ->and($step['tool_calls'][0]['arguments_malformed'] ?? false)->toBeTrue()
        ->and($step['tool_calls'][1]['arguments'])->toBe(']')
        ->and(json_encode(hostValuesRows()))->not->toContain('RAW')
        ->and($this->ran)->toBe([]);
});

it('runs only calls it stored as usable, whatever names the items carry', function (): void {
    $seed = (int) (getenv('PRISM_PROPERTY_SEED') ?: 20261217);
    mt_srand($seed);
    $pick = static fn (array $of): mixed => $of[mt_rand(0, count($of) - 1)];
    $ids = ['a', 'b', 'c'];
    for ($example = 0; $example < 40; $example++) {
        DB::table('harness_thread_messages')->delete();
        G360::reset();
        $this->ran = [];
        $calls = [];
        $requests = [];
        foreach (array_slice($ids, 0, mt_rand(1, 3)) as $id) {
            $calls[] = new ToolCall('fc_'.$id, 'echo', $pick(['{"x":"'.$id.'"}', 'RAW not json']), 'call_'.$id);
            $requests[] = new ToolApprovalRequest('apr_'.$id, 'fc_'.$id);
        }
        $items = [];
        for ($i = 0, $n = mt_rand(0, 3); $i < $n; $i++) {
            $items[] = ['type' => $pick(['function_call', 'reasoning']), 'id' => $pick(['fc_', 'call_']).$pick($ids), 'call_id' => $pick(['fc_', 'call_']).$pick($ids)];
        }
        $session = G360::session('P2-'.$example);
        hostValuesTry(fn () => $session->thread()->record([new UserMessage('Go.'), new AssistantMessage('', $calls,
            additionalContent: $items === [] ? [] : ['output_items' => $items], toolApprovalRequests: $requests)]));
        G360::text('Done.');
        hostValuesTry(fn () => G360::session('P2-'.$example)->decide(array_map(fn (ToolApprovalRequest $r) => new ToolApprovalResponse($r->approvalId, true), $requests)));
        $step = collect(hostValuesRows())->firstWhere('type', 'assistant')['payload'] ?? ['tool_calls' => []];
        $usable = collect($step['tool_calls'])->reject(fn (array $c): bool => ($c['arguments_malformed'] ?? false) === true)
            ->map(fn (array $c): string => 'echo:'.($c['arguments']['x'] ?? ''))->all();
        $stray = array_diff($this->ran, $usable);
        if ($stray !== []) {
            throw new RuntimeException('A call ran that was not stored usable (replay: PRISM_PROPERTY_SEED='.$seed.', example '.$example.'): '.json_encode($stray));
        }
    }
    expect(true)->toBeTrue();
});

/** An object that is not a core value, whatever its serialised form says. */
class HostValuesNotACoreValue implements JsonSerializable
{
    public function __construct(public mixed $form) {}

    public function jsonSerialize(): mixed
    {
        return $this->form;
    }
}

it('refuses a list entry that is not the core value it stands for, with the code, and records nothing', function (Closure $messages, string $kind): void {
    $thrown = null;
    try {
        hostValuesSession()->thread()->record($messages());
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(InconsistentHostValue::class)
        ->and($thrown instanceof InconsistentHostValue ? $thrown->code() : null)->toBe('inconsistent_host_value')
        ->and($thrown?->getMessage())->toBe("The {$kind} passed to the harness does not match its own serialised form, so it was refused.")
        ->and(hostValuesRows())->toBe([])
        ->and($this->ran)->toBe([])
        ->and($this->events)->toBe([]);
})->with([
    'a tool call' => [fn () => [new UserMessage('Do.'), new AssistantMessage('', [new HostValuesNotACoreValue([['id' => 7]])])], 'tool call'],
    'a tool result' => [fn () => [new UserMessage('Do.'), new AssistantMessage('', [new ToolCall('call_l', 'later', ['x' => 'a'], 'call_l')]),
        new ToolResultMessage([new HostValuesNotACoreValue(['tool_call_id' => 'call_l', 'tool_name' => 5])])], 'tool result'],
    'a decision' => [fn () => [new ToolResultMessage([], [new HostValuesNotACoreValue(['approval_id' => 7, 'approved' => true])])], 'decision'],
    'an approval request' => [fn () => [new UserMessage('Do.'), new AssistantMessage('', [new ToolCall('call_l', 'later', ['x' => 'a'], 'call_l')],
        toolApprovalRequests: [new HostValuesNotACoreValue(['approval_id' => 7, 'tool_call_id' => 7])])], 'approval request'],
]);
