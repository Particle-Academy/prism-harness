<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Tests\Fixtures\Participant;

// A decision is recorded only for an approval a step of the thread is
// waiting on. Any other is refused with approval_not_pending: nothing is
// written, nothing is sent and nothing runs. Every assertion reads the
// refusal code, the request count, the calls that ran or the stored rows.

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.anthropic.api_key', 'sk-ant-test');
    config()->set('prism-harness.agent.provider', 'anthropic');
    config()->set('prism-harness.agent.model', 'claude-sonnet-5-5');
    config()->set('prism-harness.agent.modes.chat.tools', ['gate']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['gate']);
    $this->ran = [];
    $ran = &$this->ran;
    app(ToolRegistry::class)->registerMany([(new Tool)->as('gate')->for('Gated.')->withStringParameter('q', 'q')
        ->using(function (string $q) use (&$ran): string {
            $ran[] = $q;

            return 'ran';
        })]);
    $this->sent = 0;
    $sent = &$this->sent;
    Http::fake(function (Request $request) use (&$sent) {
        $sent++;

        return Http::response(['id' => 'msg_n', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
            'content' => [['type' => 'text', 'text' => 'ok']], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
    });
});

function notPendingSession(): Session
{
    app()->forgetInstance(PrismHarness::class);

    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

function notPendingOutcome(Closure $turn): ?string
{
    try {
        $turn();
    } catch (Throwable $failure) {
        return $failure instanceof HasErrorCode ? $failure->code() : 'raw:'.$failure::class;
    }

    return null;
}

function notPendingHostStep(string $approvalId): void
{
    notPendingSession()->thread()->record([
        new AssistantMessage('', [new ToolCall('toolu_h', 'gate', ['q' => 'host'])], [], [new ToolApprovalRequest($approvalId, 'toolu_h', ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
    ], null);
}

dataset('decision entries', [
    'decide' => [fn (array $decisions) => notPendingSession()->decide($decisions)],
    'streamDecision' => [fn (array $decisions) => iterator_to_array(notPendingSession()->streamDecision($decisions), false)],
]);

it('refuses with approval_not_pending a decision for an approval no step is waiting on, and writes, sends and runs nothing', function (Closure $entry): void {
    $before = DB::table('harness_thread_messages')->count();

    expect(notPendingOutcome(fn () => $entry([new ToolApprovalResponse('apr_none', true)])))->toBe('approval_not_pending')
        ->and(DB::table('harness_thread_messages')->count())->toBe($before)
        ->and($this->sent)->toBe(0)
        ->and($this->ran)->toBe([]);
})->with('decision entries');

it('refuses a batch holding a decision for an approval the waiting step did not ask, and writes nothing', function (Closure $entry): void {
    notPendingHostStep('apr_wait');
    $before = DB::table('harness_thread_messages')->count();

    expect(notPendingOutcome(fn () => $entry([new ToolApprovalResponse('apr_wait', true), new ToolApprovalResponse('apr_other', true)])))->toBe('approval_not_pending')
        ->and(DB::table('harness_thread_messages')->count())->toBe($before)
        ->and($this->sent)->toBe(0)
        ->and($this->ran)->toBe([]);
})->with('decision entries');

it('records a decision for the approval a host-recorded step is waiting on, and the approved call runs once', function (Closure $entry): void {
    notPendingHostStep('apr_wait');

    expect(notPendingOutcome(fn () => $entry([new ToolApprovalResponse('apr_wait', true)])))->toBeNull()
        ->and($this->ran)->toBe(['host'])
        ->and($this->sent)->toBe(1);
})->with('decision entries');

it('keeps the open approval open when a decision naming no asked approval is refused, and the right one then runs its call once', function (Closure $entry, array $ids): void {
    notPendingHostStep('apr_wait');
    $before = DB::table('harness_thread_messages')->count();

    expect(notPendingOutcome(fn () => $entry(array_map(fn (string $id): ToolApprovalResponse => new ToolApprovalResponse($id, true), $ids))))->toBe('approval_not_pending')
        ->and(DB::table('harness_thread_messages')->count())->toBe($before)
        ->and($this->sent)->toBe(0)
        ->and($this->ran)->toBe([])
        ->and(notPendingOutcome(fn () => $entry([new ToolApprovalResponse('apr_wait', true)])))->toBeNull()
        ->and(notPendingOutcome(fn () => $entry([new ToolApprovalResponse('apr_wait', true)])))->toBeNull()
        ->and($this->ran)->toBe(['host']);
})->with('decision entries')->with([
    'alone' => [['apr_other']],
    'before the right one' => [['apr_other', 'apr_wait']],
    'after the right one' => [['apr_wait', 'apr_other']],
]);

it('runs nothing for an approval a step asked long ago, and refuses it unless its call ran', function (Closure $entry, string $since): void {
    notPendingHostStep('apr_old');
    if ($since === 'answered') {
        $entry([new ToolApprovalResponse('apr_old', true)]);
    }
    if ($since !== 'a later step') {
        notPendingSession()->send('One.');
        notPendingSession()->send('Two.');
    }
    notPendingSession()->thread()->record([
        new AssistantMessage('', [new ToolCall('toolu_n', 'gate', ['q' => 'new'])], [], [new ToolApprovalRequest('apr_new', 'toolu_n', ToolApprovalRequest::ARGUMENTS_AS_SENT)]),
    ], null);
    $ran = $since === 'answered' ? ['host'] : [];

    $refused = null;

    expect($this->ran)->toBe($ran)
        ->and(notPendingOutcome(function () use ($entry, &$refused): void {
            try {
                $entry([new ToolApprovalResponse('apr_old', true)]);
            } catch (ApprovalNotPending $refused) {
                throw $refused;
            }
        }))->toBe($since === 'answered' ? null : 'approval_not_pending')
        // It was asked, so the reason is never that no step waits for it.
        ->and($refused?->notRecorded)->toBe($since === 'answered' ? null : ['apr_old' => 'call_answered'])
        ->and($this->ran)->toBe($ran)
        // A question nobody answered is closed when the next turn starts; an approval given after that is refused with `ApprovalNotPending`. The old approval given again started a turn.
        ->and(notPendingOutcome(fn () => $entry([new ToolApprovalResponse('apr_new', true)])))->toBe($since === 'answered' ? 'approval_not_pending' : null)
        ->and($this->ran)->toBe($since === 'answered' ? $ran : [...$ran, 'new'])
        ->and(notPendingOutcome(fn () => notPendingSession()->send('Three.')))->toBeNull()
        ->and($this->ran)->toBe($since === 'answered' ? $ran : [...$ran, 'new']);
})->with('decision entries')->with(['answered', 'two messages', 'a later step']);
