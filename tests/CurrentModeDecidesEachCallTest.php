<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Models\ThreadMessage;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Tests\Fixtures\Participant;

// The mode a session has at the moment a call runs decides it, whoever set
// that mode and whenever: a resume runs what the current mode offers. The tools that ran are
// counted by the tools themselves.

function modeSwitchSession(): Session
{
    app()->forgetInstance(PrismHarness::class);

    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/** @return array<string, mixed> */
function modeSwitchReply(?string $id, string $name): array
{
    return ['id' => 'c1', 'object' => 'chat.completion', 'model' => 'gpt-4o', 'choices' => [['index' => 0,
        'message' => $id === null ? ['role' => 'assistant', 'content' => 'done']
            : ['role' => 'assistant', 'content' => null, 'tool_calls' => [['id' => $id, 'type' => 'function', 'function' => ['name' => $name, 'arguments' => '{}']]]],
        'finish_reason' => $id === null ? 'stop' : 'tool_calls']], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]];
}

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    $mode = ['system_prompt' => 'x', 'skills' => [], 'max_steps' => 9];
    config()->set('prism-harness.agent.modes', [
        'wide' => [...$mode, 'tools' => ['pay', 'wipe'], 'requires_approval' => ['pay']],
        'without wipe' => [...$mode, 'tools' => ['pay'], 'requires_approval' => ['pay']],
        'without pay' => [...$mode, 'tools' => ['wipe'], 'requires_approval' => ['pay']],
        'asks for wipe' => [...$mode, 'tools' => ['pay', 'wipe'], 'requires_approval' => ['pay', 'wipe']],
    ]);
    config()->set('prism-harness.agent.default', 'wide');
    $this->ran = [];
    $test = $this;
    foreach (['pay', 'wipe'] as $name) {
        app(ToolRegistry::class)->register((new Tool)->as($name)->for($name)->using(function () use ($test, $name): string {
            $test->ran[] = $name;

            return 'ok';
        }));
    }
    $this->replies = [['c1', 'pay'], ['c2', 'wipe']];
    $replies = &$this->replies;
    Http::fake(function (Request $request) use (&$replies) {
        return Http::response(modeSwitchReply(...(array_shift($replies) ?? [null, ''])));
    });
});

it('runs what the current mode offers at the moment each call runs, also on a resume', function (string $mode, array $ran, bool $waits, bool $during): void {
    $parked = modeSwitchSession()->usingMode('wide');
    $request = $parked->send('go')->pendingApprovals()[0];
    $resume = modeSwitchSession();
    // Read before the switch, as a worker that waits for the session has.
    expect($resume->mode())->toBe('wide');
    $switched = 0;
    if ($during) {
        // The decision is stored, and the resume has not begun.
        ThreadMessage::created(function (ThreadMessage $row) use (&$switched, $mode): void {
            if ($switched === 0 && ($row->payload['tool_approval_responses'] ?? []) !== []) {
                $switched++;
                modeSwitchSession()->usingMode($mode);
            }
        });
    } else {
        $switched++;
        modeSwitchSession()->usingMode($mode);
    }
    $waiting = [];
    try {
        $waiting = $resume->decide([new ToolApprovalResponse($request->approvalId, true)])->pendingApprovals();
    } catch (Throwable) {
        // A reply naming a tool the mode does not offer is refused.
    }

    expect($switched)->toBe(1)
        ->and($this->ran)->toBe($ran)
        ->and(count($waiting) === 1)->toBe($waits);
})->with([
    'the tool that needs no approval is gone' => ['without wipe', ['pay'], false],
    'the approved tool is gone' => ['without pay', ['wipe'], false],
    'the tool that needed no approval needs one' => ['asks for wipe', ['pay'], true],
])->with(['before' => [false], 'during' => [true]]);
