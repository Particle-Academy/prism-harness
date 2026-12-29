<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolApprovalResponse;

require_once __DIR__.'/Support/AgentBindingFixtures.php';

// A subagent and its parent can both ask for the same call. An approval counts
// in the conversation it was given in, for the one call it was given for.
// Every payment is counted, with the conversation that made it.

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.anthropic.api_key', 'synthetic-test-key');
    config()->set('prism-harness.agent.provider', 'anthropic');
    config()->set('prism-harness.agent.model', 'global-model');
    config()->set('prism-harness.agent.max_cost_usd', null);
    config()->set('prism-harness.agents', ['planner' => ['owner' => 'binding-test', 'model' => 'agent-model', 'modes' => [
        'plan' => bindingMode(['tools' => ['pay'], 'requires_approval' => ['pay'], 'subagents' => ['research' => ['mode' => 'research']]]),
        'research' => bindingMode(['tools' => ['pay'], 'requires_approval' => ['pay']]),
    ]]]);
    $this->paid = 0;
    $this->during = null;
    app(ToolRegistry::class)->forAgent('planner')->register((new Tool)->as('pay')->for('Pay.')->withStringParameter('to', 'Who')
        ->using(function (string $to): string {
            $this->paid++;
            [$during, $this->during] = [$this->during, null];
            if ($during !== null) {
                $during();
            }

            return "PAID {$to}";
        }), 'binding-test');
    // The parent delegates and asks to pay; the child asks for two equal payments.
    Http::fake(function (HttpRequest $request) {
        $messages = $request->data()['messages'] ?? [];
        $first = $messages[0]['content'] ?? null;
        $child = (is_string($first) ? $first : ($first[0]['text'] ?? null)) === 't';
        $pay = static fn (string $id): array => ['type' => 'tool_use', 'id' => $id, 'name' => 'pay', 'input' => ['to' => 'ALICE']];
        $content = match (true) {
            str_contains((string) json_encode($messages), '"tool_result"') => [['type' => 'text', 'text' => 'done']],
            $child => [$pay('child-pay-1'), $pay('child-pay-2')],
            default => [['type' => 'tool_use', 'id' => 'delegate', 'name' => 'research', 'input' => ['task' => 't']], $pay('parent-pay')],
        };

        return Http::response(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => $content,
            'stop_reason' => $content[0]['type'] === 'text' ? 'end_turn' : 'tool_use', 'stop_sequence' => null, 'usage' => ['input_tokens' => 3, 'output_tokens' => 2]]);
    });
});

/** Approve the first questions of the child, as many as `$count`, and carry them out. */
function equalChildCallsApprove(string $way, int $count): void
{
    $child = bindingSession('planner', 'research', 'binding::sub::research');
    $yes = array_map(static fn (string $id): ToolApprovalResponse => new ToolApprovalResponse($id, true), array_slice($child->thread()->pendingApprovalIds(), 0, $count));
    $way === 'decide()' ? $child->decide($yes) : iterator_to_array($child->streamDecision($yes), false);
}

function equalParentCallApprove(Session $parent): void
{
    $parent->decide([new ToolApprovalResponse($parent->thread()->pendingApprovalIds()[0], true)]);
}

it('pays once for each approved call of a subagent beside an equal approved call of its parent', function (string $way, int $approved, string $parentCall): void {
    bindingSession('planner', 'plan')->send('go');
    expect(bindingSession('planner', 'plan')->thread()->pendingApprovalIds())->toHaveCount(1)
        ->and(bindingSession('planner', 'research', 'binding::sub::research')->thread()->pendingApprovalIds())->toHaveCount(2)
        ->and($this->paid)->toBe(0);

    $byChild = $stopped = null;
    $child = function () use ($way, $approved, &$byChild, &$stopped): void {
        $before = $this->paid;
        try {
            equalChildCallsApprove($way, $approved);
        } catch (RunNotPermitted $stopped) {
            // The running parent holds every step its tree has left. The child
            // carries its answers out, which takes none, and stops before the
            // model is asked again.
        } finally {
            $byChild = $this->paid - $before;
        }
    };
    if ($parentCall === 'waits for its turn') {
        // Stored while another request holds the parent, and not carried out.
        $release = bindingSession('planner', 'plan')->holdFencedLock(30, 0);
        try {
            expect(fn () => equalParentCallApprove(bindingSession('planner', 'plan')))->toThrow(SessionLocked::class);
        } finally {
            $release();
        }
        $child();
        expect($this->paid)->toBe($approved);
        bindingSession('planner', 'plan')->send('');
    } else {
        $this->during = $child;
        equalParentCallApprove(bindingSession('planner', 'plan'));
    }

    expect($byChild)->toBe($approved)
        ->and($this->paid)->toBe($approved + 1)
        ->and($stopped === null)->toBe($parentCall === 'waits for its turn');

    bindingSession('planner', 'plan')->send('last');

    expect($this->paid)->toBe($approved + 1);
})->with(['decide()', 'streamDecision()'])->with(['both approved' => [2], 'one approved' => [1]])->with(['waits for its turn', 'runs']);
