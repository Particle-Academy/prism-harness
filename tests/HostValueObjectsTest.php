<?php

declare(strict_types=1);

// The value objects a host passes (calls, approval requests, results and
// decisions) are checked, announced and stored as ONE value: the form they
// are stored in. A subclass whose properties say one thing and whose
// toArray() says another is read as what it stores, everywhere.
// Output-only checks: which handlers ran, which events fired, what is stored.

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Events\ToolApproved;
use Prism\Harness\Events\ToolDenied;
use Prism\Harness\Exceptions\ApprovalNotPending;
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

/** A call stored with other fields than its properties. */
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

it('reads a call by the tool it is stored under when it checks whether that tool was supplied', function (): void {
    $call = new HostValuesStoredCall('call_l', 'echo', ['x' => 'boom'], 'call_l');
    $call->as = ['name' => 'later'];
    hostValuesParkAndApprove([$call], [new ToolApprovalRequest('apr_l', 'call_l')], ['apr_l'], $this->ran);

    expect($this->ran)->toBe([]);
});

it('reads a call by the id it is stored under when it records which calls were not supplied', function (): void {
    $later = new HostValuesStoredCall('call_e', 'later', ['x' => 'boom'], 'call_e');
    $later->as = ['id' => 'call_l', 'result_id' => 'call_l'];
    $echo = new HostValuesStoredCall('call_l', 'echo', ['x' => 'e'], 'call_l');
    $echo->as = ['id' => 'call_e', 'result_id' => 'call_e'];
    hostValuesParkAndApprove([$later, $echo], [new ToolApprovalRequest('apr_l', 'call_l'), new ToolApprovalRequest('apr_e', 'call_e')], ['apr_l', 'apr_e'], $this->ran);

    expect($this->ran)->not->toContain('later:boom');
});

it('reads an approval request by the ids it is stored under', function (array $as): void {
    hostValuesParkAndApprove([new ToolCall('call_l', 'later', ['x' => 'boom'], 'call_l')],
        [new HostValuesStoredRequest('apr_x', 'call_x', $as)], [$as['approval_id'] ?? 'apr_x'], $this->ran);

    expect($this->ran)->toBe([]);
})->with([
    'stored naming the call' => [['tool_call_id' => 'call_l']],
    'stored naming the call and an approval' => [['tool_call_id' => 'call_l', 'approval_id' => 'apr_l']],
]);

it('runs a call whose tool was supplied when it parked, once approved', function (): void {
    app(ToolRegistry::class)->register(hostValuesTool('later', $this->ran));
    hostValuesParkAndApprove([new ToolCall('call_l', 'later', ['x' => 'boom'], 'call_l')], [new ToolApprovalRequest('apr_l', 'call_l')], ['apr_l'], $this->ran);

    expect($this->ran)->toBe(['later:boom']);
});

it('checks, announces and stores a decision as the one value it is stored as', function (): void {
    hostValuesParkSupplied($this->ran);
    G360::text('Resolved.');
    hostValuesTry(fn () => hostValuesSession()->decide([new HostValuesStoredDecision('apr_b', false, ['approved' => true]), new ToolApprovalResponse('apr_a', false)]));

    // Stored as an approval of apr_b: checked and announced as one too, and
    // run once, as that approval says.
    $stored = hostValuesStoredDecisions();
    expect($stored)->toBe([['approval_id' => 'apr_b', 'approved' => true], ['approval_id' => 'apr_a', 'approved' => false]])
        ->and($this->events)->toBe(['approved', 'denied'])
        ->and($this->ran)->toBe(['later:b']);
});

it('never runs a call through a decision announced for it but stored as a denial', function (): void {
    hostValuesParkSupplied($this->ran);
    G360::text('Resolved.');
    hostValuesTry(fn () => hostValuesSession()->decide([new HostValuesStoredDecision('apr_b', true, ['approved' => false]), new ToolApprovalResponse('apr_a', false)]));

    expect($this->ran)->toBe([])
        ->and($this->events)->not->toContain('approved')
        ->and(hostValuesStoredDecisions())->toBe([['approval_id' => 'apr_b', 'approved' => false], ['approval_id' => 'apr_a', 'approved' => false]]);
});

it('checks a decision against the approval it is stored for, never another', function (): void {
    hostValuesParkSupplied($this->ran);
    hostValuesSession()->thread()->record([new ToolResultMessage(toolApprovalResponses: [new ToolApprovalResponse('apr_b', false)])]);
    G360::text('Resolved.');
    $out = hostValuesTry(fn () => hostValuesSession()->decide([new HostValuesStoredDecision('apr_a', true, ['approval_id' => 'apr_b'])]));

    // Stored for apr_b, which is already decided: refused, nothing recorded or run.
    expect($out)->toBe(ApprovalNotPending::class)
        ->and($this->ran)->toBe([])
        ->and($this->events)->toBe([])
        ->and(hostValuesStoredDecisions())->toBe([['approval_id' => 'apr_b', 'approved' => false]]);
});

it('refuses a decision stored for an approval never issued, and consumes no other', function (): void {
    hostValuesParkSupplied($this->ran);
    G360::text('Resolved.');
    G360::text('Again.');
    $out = hostValuesTry(fn () => hostValuesSession()->decide([new HostValuesStoredDecision('apr_a', true, ['approval_id' => 'apr_zz']), new ToolApprovalResponse('apr_b', false)]));

    expect($out)->toBe(ApprovalNotPending::class)
        ->and($this->ran)->toBe([])
        ->and($this->events)->toBe([])
        ->and(hostValuesStoredDecisions())->toBe([])
        ->and(hostValuesSession()->thread()->pendingApprovalIds())->toBe(['apr_a', 'apr_b']);
});

it('never runs a call through a streamed decision announced as an approval but stored as a denial', function (): void {
    hostValuesParkSupplied($this->ran);
    G360::text('Resolved.');
    hostValuesTry(fn () => hostValuesSession()->streamDecision([new HostValuesStoredDecision('apr_b', true, ['approved' => false]), new ToolApprovalResponse('apr_a', false)]));

    expect($this->ran)->toBe([])
        ->and($this->events)->not->toContain('approved');
});

it('counts a call answered by the host result stored for it, whatever its properties', function (): void {
    hostValuesParkSupplied($this->ran);
    hostValuesSession()->thread()->record([new ToolResultMessage([
        new HostValuesStoredResult('call_zz', 'echo', ['x' => 'zz'], 'host', 'call_zz', ['tool_call_id' => 'call_b', 'tool_name' => 'later', 'args' => ['x' => 'b'], 'tool_call_result_id' => 'call_b']),
    ])]);
    G360::text('Resolved.');
    hostValuesTry(fn () => hostValuesSession()->decide([new ToolApprovalResponse('apr_b', true), new ToolApprovalResponse('apr_a', false)]));

    expect($this->ran)->not->toContain('later:b');
});

it('never runs a call twice when a host result is stored for another call', function (): void {
    hostValuesParkSupplied($this->ran);
    hostValuesSession()->thread()->record([new ToolResultMessage([
        new HostValuesStoredResult('call_b', 'later', ['x' => 'b'], 'host', 'call_b', ['tool_call_id' => 'call_zz', 'tool_call_result_id' => 'call_zz']),
    ])]);
    G360::text('Resolved.');
    G360::text('Again.');
    hostValuesTry(fn () => hostValuesSession()->decide([new ToolApprovalResponse('apr_b', true), new ToolApprovalResponse('apr_a', false)]));
    hostValuesTry(fn () => hostValuesSession()->send('Next.'));

    expect(array_count_values($this->ran)['later:b'] ?? 0)->toBeLessThanOrEqual(1);
});
