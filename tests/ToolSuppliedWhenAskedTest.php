<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Prism\Harness\Models\Thread;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolCall;
use Tests\Fixtures\Participant;

require_once __DIR__.'/Support/AskedPayments.php';

// The application stores a step that asks about a call of the tool `ship`. A
// yes to it runs the call only when a tool of that name could have been meant:
// one registered after the question is another tool.

beforeEach(function (): void {
    paySetUp($this);
    config()->set('prism-harness.agent.modes.chat.tools', ['pay', 'ship']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['pay', 'ship']);
    $this->names = [];
    $this->shipped = [];
});

function shipTool(): Tool
{
    $test = test();

    return (new Tool)->as('ship')->for('Ship.')->withStringParameter('to', 'Who')->using(function (string $to) use ($test): string {
        $test->shipped = [...$test->shipped, $to];

        return "SHIPPED {$to}";
    });
}

/** The application stores the step, on the thread its session hands out or on one it reached without a session. */
function shipAsk(bool $session): void
{
    $thread = $session ? paySession()->thread() : Thread::forParticipant(Participant::query()->firstOrCreate(['name' => 'Ada']), 'chat');
    $thread->record([new UserMessage('go'), new AssistantMessage('', [new ToolCall('fc_1', 'ship', ['to' => 'ALICE'], 'call_1')], [], [new ToolApprovalRequest('apr_1', 'fc_1')])]);
}

it('never runs a call no tool stood behind when its question was asked, however the yes is used', function (bool $session, string $then): void {
    shipAsk($session);
    app(ToolRegistry::class)->register(shipTool());

    if ($then === 'the yes continues the turn') {
        expect(payAnswer('decide()', [['apr_1', true]]))->toBeNull()
            ->and(payTold($this))->toBe(['call_1' => Thread::NOT_OFFERED_RESULT]);
    } else {
        payWhileHeld(fn () => payAnswer('decide()', [['apr_1', true]]));
        paySession()->send('Something else.');
    }
    expect($this->shipped)->toBe([]);

    paySession()->send('next');

    expect($this->shipped)->toBe([])
        ->and(array_keys(payTold($this)))->toBe(['call_1']);
})->with(['stored through the session' => true, 'stored on a thread reached without its session' => false])
    ->with(['the yes continues the turn', 'the yes is stored, and a new message follows']);

it('runs an approved call once when its tool was there, or could have been, as the question was asked', function (Closure $before, bool $session, Closure $after): void {
    $before();
    shipAsk($session);
    $after();

    expect(payAnswer('decide()', [['apr_1', true]]))->toBeNull()
        ->and($this->shipped)->toBe(['ALICE'])
        ->and(payTold($this))->toBe(['call_1' => 'SHIPPED ALICE']);

    paySession()->send('next');

    expect($this->shipped)->toBe(['ALICE']);
})->with([
    'stored through the session, the tool registered' => [
        fn () => app(ToolRegistry::class)->register(shipTool()), true, fn () => null,
    ],
    'stored on a thread reached without its session, the tool registered' => [
        fn () => app(ToolRegistry::class)->register(shipTool()), false, fn () => null,
    ],
    'stored on a thread reached without its session, the tool known only to a session' => [
        fn () => app(ToolRegistry::class)->registerProvider(fn (Session $session): array => [shipTool()]), false, fn () => null,
    ],
    'stored by an earlier version, which wrote nothing of its tools' => [
        fn () => null, true, function (): void {
            $row = DB::table('harness_thread_messages')->where('type', 'assistant')->sole();
            $payload = json_decode((string) $row->payload, true);
            unset($payload[Thread::UNSUPPLIED_AT_PARK]);
            DB::table('harness_thread_messages')->where('id', $row->id)->update(['payload' => json_encode($payload)]);
            app(ToolRegistry::class)->register(shipTool());
        },
    ],
]);
