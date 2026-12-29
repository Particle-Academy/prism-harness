<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Enums\CompleteOutcome;
use Prism\Harness\Enums\InjectOutcome;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Sessions\SessionStoreManager;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Tools\PendingTool;
use Prism\Harness\Tools\ToolAuthorizer;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Events\Telemetry\GenerationStarted;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Tests\Fixtures\Participant;

// The mode of a session can be switched while one of its runs is going on: by
// another request while the model answers, or by an earlier call of the same
// reply. Each call then runs under the mode the session has right before it.
// The tools that ran are counted by the tools themselves.

const SWITCHED_AWAY = 'Tool call was not run because its tool is not offered';
const SWITCHED_TO_ASK = "Not run: wipe now needs a person's approval. Call the tool again if it is still needed, and the person will be asked.";

function switchedSession(): Session
{
    app()->forgetInstance(PrismHarness::class);
    $harness = app(PrismHarness::class);
    $agent = test()->agent;

    return ($agent === null ? $harness : $harness->forAgent($agent))->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.openai.api_format', 'responses');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    $mode = ['system_prompt' => 'x', 'skills' => [], 'max_steps' => 9, 'requires_approval' => ['pay', 'refund']];
    $all = ['pay', 'refund', 'wipe', 'switch', 'show'];
    $child = ['helper' => ['description' => 'Helps.', 'mode' => 'child', 'max_steps' => 2]];
    $modes = [
        'wide' => [...$mode, 'tools' => $all],
        'with helper' => [...$mode, 'tools' => $all, 'subagents' => $child],
        'also wide' => [...$mode, 'tools' => ['*']],
        'without' => [...$mode, 'tools' => ['pay', 'switch']],
        'asking' => [...$mode, 'tools' => $all, 'requires_approval' => ['pay', 'refund', 'wipe']],
        'with skills' => [...$mode, 'tools' => $all, 'skills' => ['remotion']],
        'child' => [...$mode, 'tools' => []],
    ];
    config()->set('prism-harness.agent.modes', $modes);
    config()->set('prism-harness.agent.default', 'wide');
    config()->set('prism-harness.agents.support', ['owner' => 'support', 'modes' => $modes, 'default' => 'wide', 'provider' => 'openai', 'model' => 'gpt-4o']);
    $this->agent = null;
    $this->ran = [];
    // The mode the tool "switch" and an approved payment switch to.
    $this->to = null;
    $test = $this;
    foreach (['pay', 'refund', 'wipe', 'switch', 'show'] as $name) {
        $tool = (new Tool)->as($name)->for($name);
        if ($name !== 'show') {
            $tool->using(function () use ($test, $name): string {
                $test->ran[] = $name;
                if (in_array($name, ['switch', 'pay'], true) && $test->to !== null) {
                    switchedSession()->usingMode($test->to);
                }

                return 'ok';
            });
        } else {
            $tool->clientExecuted();
        }
        app(ToolRegistry::class)->register($tool);
        app(ToolRegistry::class)->forAgent('support')->register(clone $tool, 'support');
    }
    // The tools each reply calls, none for a text reply; and what another
    // request does while the model gives that reply.
    $this->replies = [];
    $this->meanwhile = [];
    $this->sent = [];
    Http::fake(function (Request $request) use ($test) {
        $n = count($test->sent);
        $test->sent[] = $request->body();
        if (isset($test->meanwhile[$n])) {
            ($test->meanwhile[$n])();
        }
        $items = [];
        foreach ($test->replies[$n] ?? [] as $at => $name) {
            $arguments = $name === 'helper' ? '{"task":"help"}' : ($name === 'skill_read' ? '{"skill":"remotion","path":"SKILL.md"}' : '{}');
            $items[] = ['id' => "fc_{$n}_{$at}", 'type' => 'function_call', 'status' => 'completed', 'call_id' => "call_{$n}_{$at}", 'name' => $name, 'arguments' => $arguments];
        }
        $text = '{"answer":"done"}';
        $items = $items !== [] ? $items : [['id' => 'm'.$n, 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]]];
        $response = ['id' => 'resp_'.$n, 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'output' => $items,
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]];
        if ((json_decode($request->body(), true)['stream'] ?? false) !== true) {
            return Http::response($response);
        }
        $events = [['type' => 'response.created', 'response' => [...$response, 'status' => 'in_progress', 'output' => []]]];
        foreach ($items as $index => $item) {
            $events = [...$events, ...($item['type'] === 'message' ? [['type' => 'response.output_text.delta', 'item_id' => $item['id'], 'output_index' => $index, 'content_index' => 0, 'delta' => $text]] : [
                ['type' => 'response.output_item.added', 'output_index' => $index, 'item' => [...$item, 'status' => 'in_progress', 'arguments' => '']],
                ['type' => 'response.function_call_arguments.delta', 'item_id' => $item['id'], 'output_index' => $index, 'delta' => $item['arguments']],
                ['type' => 'response.function_call_arguments.done', 'item_id' => $item['id'], 'output_index' => $index, 'arguments' => $item['arguments']],
            ]), ['type' => 'response.output_item.done', 'output_index' => $index, 'item' => $item]];
        }
        $events[] = ['type' => 'response.completed', 'response' => $response];

        return Http::response(implode('', array_map(fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n", $events)), 200, ['Content-Type' => 'text/event-stream']);
    });
});

/** A tool class with a public method of its own. */
final class SwitchedOwnTool extends Tool
{
    public function ownMethod(): string
    {
        return 'its own';
    }
}

/** Puts one in the place of the tool "wipe". */
function registerSwitchedOwnTool(object $test): void
{
    $tool = (new SwitchedOwnTool)->as('wipe')->for('wipe')->using(function () use ($test): string {
        $test->ran[] = 'wipe';

        return 'ok';
    });
    app(ToolRegistry::class)->register($tool);
}

/** Takes one turn of the given form. */
function switchedTurn(string $form): void
{
    $capped = RunContext::root('capped', new RunBudget(9, 1000.0, maxOutputTokensPerCall: 100), ['openai' => ['gpt-4o' => ['inputPerMTok' => 1, 'outputPerMTok' => 1, 'toolOverheadTokens' => 300]]]);
    match ($form) {
        'send' => switchedSession()->send('go'),
        'sendStructured' => switchedSession()->sendStructured('go', new ObjectSchema('reply', 'A reply', [new StringSchema('answer', 'The answer')], ['answer'])),
        'stream' => iterator_to_array(switchedSession()->stream('go'), false),
        'streamSteps' => iterator_to_array(switchedSession()->streamSteps('go'), false),
        'send, capped' => switchedSession()->send('go', context: $capped),
        'stream, capped' => iterator_to_array(switchedSession()->stream('go', context: $capped), false),
    };
}

/** @return list<string> the approval ids the newest stored step asks about */
function switchedQuestions(): array
{
    $ids = [];
    foreach (switchedSession()->thread()->messages() as $message) {
        if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
            $ids = array_map(fn ($request): string => $request->approvalId, $message->toolApprovalRequests);
        }
    }

    return $ids;
}

/** @param list<string> $ids */
function switchedYes(string $form, array $ids): void
{
    $answers = array_map(fn (string $id): ToolApprovalResponse => new ToolApprovalResponse($id, true), $ids);
    $form === 'decide' ? switchedSession()->decide($answers) : iterator_to_array(switchedSession()->streamDecision($answers), false);
}

dataset('switched turns', ['send', 'sendStructured', 'stream', 'streamSteps', 'send, capped', 'stream, capped']);

it('does not run a call whose tool the mode switched to while the model answered does not offer', function (string $form, ?string $to, bool $runs): void {
    $this->replies = [['wipe']];
    $this->meanwhile = [fn () => $to === null ? null : switchedSession()->usingMode($to)];
    switchedTurn($form);

    expect($this->sent)->toHaveCount(2)
        ->and($this->ran)->toBe($runs ? ['wipe'] : [])
        ->and(str_contains($this->sent[1], SWITCHED_AWAY))->toBe(! $runs);
})->with('switched turns')->with([
    'no switch' => [null, true],
    'a mode without the tool' => ['without', false],
    'a mode that is not configured' => ['no such mode', false],
]);

it('runs a call whose tool the mode switched to while the model answered offers too', function (): void {
    $this->replies = [['wipe']];
    $this->meanwhile = [fn () => switchedSession()->usingMode('also wide')];
    switchedTurn('send');

    expect($this->sent)->toHaveCount(2)->and($this->ran)->toBe(['wipe']);
});

it('runs no call of a tool class with methods of its own under a mode that does not offer it', function (string $form): void {
    registerSwitchedOwnTool($this);
    $this->replies = [['wipe']];
    $this->meanwhile = [fn () => switchedSession()->usingMode('without')];
    switchedTurn($form);

    expect($this->sent)->toHaveCount(2)->and($this->ran)->toBe([])->and($this->sent[1])->toContain(SWITCHED_AWAY);
})->with('switched turns');

it('hands policies a tool of its own class, and answers its own methods in the request', function (): void {
    registerSwitchedOwnTool($this);
    config()->set('prism-harness.agent.authorize_tools', true);
    config()->set('prism.telemetry.enabled', true);
    config()->set('prism.telemetry.capture_content', true);
    app()->forgetInstance(ToolAuthorizer::class);
    app()->forgetInstance(AgentRuntime::class);
    $asked = $own = [];
    Gate::define(ToolAuthorizer::ABILITY, function ($actor, Session $session, Tool $tool) use (&$asked): bool {
        $asked[] = [$tool->name(), $tool instanceof SwitchedOwnTool];

        return true;
    });
    Gate::define(ToolAuthorizer::CALL_ABILITY, function ($actor, Session $session, Tool $tool, array $arguments) use (&$asked): bool {
        $asked[] = ['call '.$tool->name(), $tool instanceof SwitchedOwnTool];

        return true;
    });
    Event::listen(GenerationStarted::class, function (GenerationStarted $event) use (&$own): void {
        foreach ($event->request->tools() as $tool) {
            if ($tool->name() === 'wipe') {
                $own[] = $tool->ownMethod();
            }
        }
    });
    $this->replies = [['wipe']];
    switchedTurn('send');

    expect($this->ran)->toBe(['wipe'])
        ->and($asked)->toContain(['wipe', true])
        ->and($asked)->toContain(['call wipe', true])
        ->and($asked)->toContain(['pay', false])
        ->and(array_unique($own))->toBe(['its own']);
});

it('asks about a call whose tool the mode switched to while the model answered asks approval for', function (string $form): void {
    $this->replies = [['wipe']];
    $this->meanwhile = [fn () => switchedSession()->usingMode('asking')];
    try {
        switchedTurn($form);
    } catch (Throwable $failure) {
        // A structured turn that waits for a person has no document yet.
        expect($form)->toBe('sendStructured');
    }

    expect($this->ran)->toBe([])->and($this->sent)->toHaveCount(1);
    if ($form === 'sendStructured') {
        return;
    }
    expect(switchedQuestions())->toHaveCount(1);
    switchedYes('decide', switchedQuestions());

    expect($this->ran)->toBe(['wipe'])->and($this->sent)->toHaveCount(2);
})->with('switched turns');

it('runs each call of one reply under the mode an earlier call of it switched to', function (string $form, ?string $to, array $ran, ?string $text): void {
    $this->replies = [['switch', 'wipe']];
    $this->to = $to;
    switchedTurn($form);

    expect($this->sent)->toHaveCount(2)
        ->and($this->ran)->toBe($ran)
        ->and($text === null || str_contains($this->sent[1], $text))->toBeTrue();
})->with('switched turns')->with([
    'no switch' => [null, ['switch', 'wipe'], null],
    'a mode without the tool' => ['without', ['switch'], SWITCHED_AWAY],
    'a mode that asks' => ['asking', ['switch'], SWITCHED_TO_ASK],
]);

it('runs an approved call only when the mode an earlier approved call switched to offers its tool', function (string $form, ?string $to, array $ran): void {
    $this->replies = [['pay', 'refund']];
    switchedTurn('send');
    expect(switchedQuestions())->toHaveCount(2);
    $this->to = $to;
    switchedYes($form, switchedQuestions());

    expect($this->ran)->toBe($ran)->and($this->sent)->toHaveCount(2)
        ->and(str_contains($this->sent[1], SWITCHED_AWAY))->toBe($to === 'without');
})->with(['decide', 'streamDecision'])->with([
    'no switch' => [null, ['pay', 'refund']],
    'a mode that asks too' => ['asking', ['pay', 'refund']],
    'a mode without the tool' => ['without', ['pay']],
]);

it('refuses an approval given again for a call the switched mode stopped', function (): void {
    $this->replies = [['pay', 'refund']];
    switchedTurn('send');
    [$paid, $stopped] = switchedQuestions();
    $this->to = 'without';
    switchedYes('decide', [$paid, $stopped]);
    expect($this->ran)->toBe(['pay'])->and($this->sent[1])->toContain(SWITCHED_AWAY);
    $refused = null;
    try {
        switchedYes('decide', [$stopped]);
    } catch (ApprovalNotPending $late) {
        $refused = $late->notRecorded;
    }

    expect($refused)->toBe([$stopped => 'call_answered'])->and($this->ran)->toBe(['pay']);
});

/** The tool "wipe" asks by a condition of its own, whose answer is another one once an earlier call ran. */
function switchedCondition(object $test, bool $asks, bool $later): void
{
    app(ToolRegistry::class)->register((new Tool)->as('wipe')->for('wipe')->using(function () use ($test): string {
        $test->ran[] = 'wipe';

        return 'ok';
    })->requiresApproval(fn (): bool => $test->ran === [] ? $asks : $later));
}

it('runs a call nobody was asked about only as the mode it starts in says', function (string $form, bool $later, ?string $to, bool $runs): void {
    switchedCondition($this, false, $later);
    $this->replies = [['switch', 'wipe']];
    $this->to = $to;
    switchedTurn($form);

    expect($this->sent)->toHaveCount(2)
        ->and($this->ran)->toBe($runs ? ['switch', 'wipe'] : ['switch'])
        ->and(str_contains($this->sent[1], SWITCHED_TO_ASK))->toBe(! $runs);
})->with(['send', 'sendStructured', 'stream'])->with([
    'a condition that turns to yes, a mode that asks' => [true, 'asking', false],
    'a condition that stays no, a mode that asks' => [false, 'asking', false],
    'a condition that stays no, a mode that does not ask' => [false, 'also wide', true],
    'a condition that stays no, no switch' => [false, null, true],
]);

it('waits for a person when the condition of a tool asked, also when it no longer does', function (string $form, ?string $to): void {
    switchedCondition($this, true, false);
    $this->replies = [['switch', 'wipe']];
    $this->to = $to;
    try {
        switchedTurn($form);
    } catch (Throwable) {
        // A structured turn that waits for a person has no document yet.
        expect($form)->toBe('sendStructured');
    }

    expect($this->ran)->toBe(['switch'])->and($this->sent)->toHaveCount(1);
})->with(['send', 'sendStructured', 'stream'])->with(['a mode that asks' => ['asking'], 'no switch' => [null]]);

it('runs an approved call under a mode that asks, whatever the condition of its tool says since', function (string $form, bool $later, ?string $to): void {
    switchedCondition($this, true, $later);
    $this->replies = [['pay', 'wipe']];
    switchedTurn('send');
    $ids = switchedQuestions();
    expect($ids)->toHaveCount(2);
    $this->to = $to;
    if ($form === 'sendStructured') {
        switchedSession()->thread()->recordDecisions(new ToolResultMessage([], array_map(static fn (string $id): ToolApprovalResponse => new ToolApprovalResponse($id, true), $ids)));
        switchedTurn($form);
    } else {
        switchedYes($form, $ids);
    }

    expect($this->ran)->toBe(['pay', 'wipe'])
        ->and($this->sent)->toHaveCount(2)
        ->and($this->sent[1])->not->toContain(SWITCHED_TO_ASK);
})->with(['decide', 'streamDecision', 'sendStructured'])->with([
    'a condition that turns to no, a mode that asks' => [false, 'asking'],
    'a condition that stays yes, a mode that asks' => [true, 'asking'],
    'a condition that turns to no, no switch' => [false, null],
]);

it('follows a switch made during a turn that went on after an approval', function (string $form, ?string $to, array $ran): void {
    $this->replies = [['pay'], ['wipe']];
    switchedTurn('send');
    $this->meanwhile = [1 => fn () => $to === null ? null : switchedSession()->usingMode($to)];
    try {
        switchedYes($form, switchedQuestions());
    } catch (Throwable) {
        // Where the resumed turn does not offer the tool at all.
    }

    expect($this->ran)->toBe($ran);
})->with(['decide', 'streamDecision'])->with([
    'a mode without the tool' => ['without', ['pay']],
    'a mode that asks' => ['asking', ['pay']],
]);

it('starts no subagent of a mode the session left', function (string $form, bool $switches): void {
    switchedSession()->usingMode('with helper');
    $this->replies = [['helper']];
    $this->meanwhile = [fn () => $switches ? switchedSession()->usingMode('without') : null];
    switchedTurn($form);

    // The child's own request is the third.
    expect($this->sent)->toHaveCount($switches ? 2 : 3);
})->with(['send', 'stream, capped'])->with(['a switch' => [true], 'no switch' => [false]]);

it('reads no skill for a mode without skills, and hands the client no call of a tool the mode lacks', function (string $tool, ?string $to, int $requests): void {
    switchedSession()->usingMode('with skills');
    $this->replies = [[$tool]];
    $this->meanwhile = [fn () => $to === null ? null : switchedSession()->usingMode($to)];
    switchedTurn('send');

    expect($this->sent)->toHaveCount($requests)
        ->and($requests === 2 && str_contains($this->sent[1], SWITCHED_AWAY))->toBe($to !== null);
})->with([
    'the skill reader, no switch' => ['skill_read', null, 2],
    'the skill reader, a switch' => ['skill_read', 'without', 2],
    'a client tool, no switch' => ['show', null, 1],
    'a client tool, a switch' => ['show', 'without', 2],
]);

it('follows a switch of a named agent\'s own session', function (?string $to, array $ran): void {
    $this->agent = 'support';
    $this->replies = [['wipe']];
    $this->meanwhile = [fn () => $to === null ? null : switchedSession()->usingMode($to)];
    switchedTurn('send');

    expect($this->sent)->toHaveCount(2)->and($this->ran)->toBe($ran);
})->with([
    'no switch' => [null, ['wipe']],
    'a mode without the tool' => ['without', []],
]);

it('follows a switch only the lasting copy shows, for a subagent and for a named agent', function (string $who, bool $switches, int $requests, array $ran): void {
    $this->agent = $who === 'a named agent' ? 'support' : null;
    switchedSession()->usingMode($this->agent === null ? 'with helper' : 'wide');
    $this->replies = [[$this->agent === null ? 'helper' : 'wipe']];
    // A worker whose short-lived store is its own leaves only this here.
    $this->meanwhile = [static function () use ($switches): void {
        if ($switches) {
            app(SessionStoreManager::class)->durable()->put(switchedSession()->key().':mode', ['mode' => 'without']);
        }
    }];
    switchedTurn('send');

    expect($this->sent)->toHaveCount($requests)->and($this->ran)->toBe($ran);
})->with([
    'a subagent' => ['a subagent', true, 2, []],
    'a subagent, no switch' => ['a subagent', false, 3, []],
    'a named agent' => ['a named agent', true, 2, []],
    'a named agent, no switch' => ['a named agent', false, 2, ['wipe']],
]);

/** The session of the subagent "helper", as another worker opens it. */
function switchedHelper(): Session
{
    app()->forgetInstance(PrismHarness::class);

    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat::sub::helper');
}

// The runner starts the subagent in its own mode. Its task is stored when its
// turn ends, or before its next request once a person's message is delivered
// there. So the switch is made during the first reply, or during the one
// behind such a message.
it('follows a switch of a subagent\'s own session while the model of the subagent answers', function (bool $stored, bool $lastingOnly, bool $known, ?string $to): void {
    config()->set('prism-harness.agent.modes.child.tools', ['wipe', 'switch']);
    config()->set('prism-harness.agent.modes.with helper.subagents.helper.max_steps', 5);
    switchedSession()->usingMode('with helper');
    if ($known && $to !== null) {
        // The mode the session had before the runner started the subagent.
        switchedHelper()->usingMode($to);
    }
    $tasks = null;
    $said = null;
    $say = static function () use (&$said): void {
        $said = switchedHelper()->inject((string) (switchedHelper()->run()['id'] ?? ''), 'Go on.');
    };
    $switch = static function () use ($lastingOnly, $to, &$tasks): void {
        $helper = switchedHelper();
        $tasks = $helper->thread()->storedMessages()->where('type', 'user')->where('payload', 'not like', '%Go on.%')->count();
        if ($to === null) {
            return;
        }
        $lastingOnly ? app(SessionStoreManager::class)->durable()->put($helper->key().':mode', ['mode' => $to]) : $helper->usingMode($to);
    };
    // The second request is the first of the subagent.
    $this->replies = $stored ? [['helper'], ['switch'], ['wipe']] : [['helper'], ['wipe']];
    $this->meanwhile = $stored ? [1 => $say, 2 => $switch] : [1 => $switch];
    switchedTurn('send');

    $first = $stored ? ['switch'] : [];
    expect($said)->toBe($stored ? InjectOutcome::Queued : null)
        ->and($tasks)->toBe($stored ? 1 : 0)
        ->and($this->ran)->toBe($to === null ? [...$first, 'wipe'] : $first)
        // A subagent that waits for a person sends nothing more itself.
        ->and($this->sent)->toHaveCount(count($first) + ($to === 'asking' ? 3 : 4))
        ->and(switchedHelper()->thread()->pendingApprovalIds())->toHaveCount($to === 'asking' ? 1 : 0)
        ->and(switchedHelper()->mode())->toBe($to ?? 'child');
    if ($to === 'without') {
        expect($this->sent[count($first) + 2])->toContain(SWITCHED_AWAY);
    }
})->with(['before its task is stored' => [false], 'after its task is stored' => [true]])
    ->with(['both copies' => [false], 'the lasting copy only' => [true]])
    ->with(['a new mode' => [false], 'the mode from before the start' => [true]])
    ->with(['a mode without the tool' => ['without'], 'a mode that asks' => ['asking'], 'no switch' => [null]]);

it('gains no tool from a wider mode the session is switched to during a run', function (): void {
    switchedSession()->usingMode('asking');
    $this->replies = [['wipe']];
    $this->meanwhile = [fn () => switchedSession()->usingMode('also wide')];
    switchedTurn('send');

    // The run began in a mode that asks for the tool, and still asks.
    expect($this->ran)->toBe([])->and(switchedQuestions())->toHaveCount(1);
});

it('follows a switch made during the run when the short-lived state is lost since', function (string $form, string $to, string $text): void {
    $this->replies = [['wipe']];
    $lost = false;
    $this->meanwhile = [function () use ($to, &$lost): void {
        switchedSession()->usingMode($to);
        $store = app(SessionStoreManager::class)->ephemeral();
        $store->forget(switchedSession()->key().':ephemeral');
        $lost = $store->get(switchedSession()->key().':ephemeral') === null;
    }];
    switchedTurn($form);

    expect($lost)->toBeTrue()
        ->and($this->ran)->toBe([])
        ->and($to === 'asking' ? count(switchedQuestions()) : substr_count($this->sent[1], $text))->toBe(1);
})->with(['send', 'stream'])->with([
    'a mode without the tool' => ['without', SWITCHED_AWAY],
    'a mode that asks' => ['asking', ''],
]);

it('keeps its mode when its state is lost during the run and its name is that of another session followed by :mode', function (): void {
    $this->replies = [['wipe']];
    switchedSession()->usingMode('without');
    $other = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat:mode');
    $lost = false;
    $this->meanwhile = [function () use ($other, &$lost): void {
        $store = app(SessionStoreManager::class)->ephemeral();
        $store->forget($other->key().':ephemeral');
        $lost = $store->get($other->key().':ephemeral') === null;
    }];
    $other->send('go');

    expect($lost)->toBeTrue()->and($this->ran)->toBe(['wipe']);
});

/**
 * Modes that ask before they delegate to "helper", each with a declaration of
 * its own, or with none. A named agent lists its subagents as tools.
 */
function helperModes(): void
{
    $base = config('prism-harness.agent.modes.wide');
    $helper = ['description' => 'Helps.', 'mode' => 'child', 'max_steps' => 2];
    $asks = ['pay', 'refund', 'helper'];
    $modes = ['other child' => config('prism-harness.agent.modes.child')];
    foreach ([
        'asks helper' => $helper,
        'the same declaration' => $helper,
        'another child mode' => [...$helper, 'mode' => 'other child'],
        'another budget' => [...$helper, 'max_steps' => 3],
        'a cost limit' => [...$helper, 'max_cost_usd' => 5],
        'another description' => [...$helper, 'description' => 'Helps more.'],
        'another conversation' => [...$helper, 'scope' => 'elsewhere'],
    ] as $name => $declared) {
        $modes[$name] = [...$base, 'requires_approval' => $asks, 'subagents' => ['helper' => $declared]];
    }
    $modes['the same declaration, not asked for'] = [...$base, 'subagents' => ['helper' => $helper]];
    $modes['the same declaration, once more'] = $modes['the same declaration, not asked for'];
    $modes['no helper'] = $base;
    foreach ($modes as $name => $mode) {
        config()->set("prism-harness.agent.modes.{$name}", $mode);
        $lists = isset($mode['subagents']) ? ['helper'] : [];
        config()->set("prism-harness.agents.support.modes.{$name}", [...$mode, 'tools' => [...$mode['tools'], ...$lists]]);
    }
    // A named agent lists each of its tools by name.
    config()->set('prism-harness.agent.modes.every tool, no helper', [...$base, 'tools' => ['*'], 'requires_approval' => $asks]);
}

/** Registers a tool that is called "helper" too, and two modes that ask before it runs. */
function registeredHelper(object $test): void
{
    app(ToolRegistry::class)->register((new Tool)->as('helper')->for('Helps.')->withStringParameter('task', 'The task')->using(function (string $task) use ($test): string {
        $test->ran[] = 'helper';

        return 'ok';
    }));
    $base = config('prism-harness.agent.modes.wide');
    foreach (['a registered tool', 'the registered tool too'] as $name) {
        config()->set("prism-harness.agent.modes.{$name}", [...$base, 'tools' => [...$base['tools'], 'helper'], 'requires_approval' => ['pay', 'refund', 'helper']]);
    }
}

/** The question about "helper" a turn in the given mode ends with. */
function helperAsked(string $mode): string
{
    switchedSession()->usingMode($mode);
    test()->replies = [['helper']];
    switchedTurn('send');
    expect(test()->sent)->toHaveCount(1)->and(switchedQuestions())->toHaveCount(1);

    return switchedQuestions()[0];
}

/** Changes the stored step that asks. */
function helperStep(Closure $change, bool $marked = true): void
{
    $row = DB::table('harness_thread_messages')->where('type', 'assistant')->orderByDesc('position')->first();
    $payload = $change(json_decode((string) $row->payload, true));
    expect(DB::table('harness_thread_messages')->where('id', $row->id)->update([
        'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
        ...($marked ? [] : ['harness_written' => false]),
    ]))->toBe(1);
}

/** A step stored without the declaration. */
function helperStepWithoutDeclaration(): void
{
    helperStep(fn (array $payload): array => array_filter($payload, fn (string $key): bool => $key === 'harness_tool_names' || ! str_starts_with($key, 'harness_'), ARRAY_FILTER_USE_KEY), false);
}

/** Says yes, or stores the yes and lets the next turn carry it out. */
function helperYes(string $form, string $id): void
{
    if ($form !== 'a stored answer') {
        switchedYes($form, [$id]);

        return;
    }
    switchedSession()->thread()->record([new ToolResultMessage([], [new ToolApprovalResponse($id, true)])]);
    iterator_to_array(switchedSession()->stream(''), false);
}

/** The subagent makes one request of its own, and the turn that carries the yes out one more. */
function expectHelperStarts(bool $starts, string $id): void
{
    $test = test();
    $sent = $starts ? 3 : 2;
    expect($test->sent)->toHaveCount($sent)
        ->and($test->ran)->toBe([])
        ->and(str_contains($test->sent[$sent - 1], SWITCHED_AWAY))->toBe(! $starts);
    if (! $starts) {
        $late = null;
        try {
            switchedYes('decide', [$id]);
        } catch (ApprovalNotPending $refused) {
            $late = $refused->notRecorded;
        }
        expect($late)->toBe([$id => 'call_answered'])->and($test->sent)->toHaveCount($sent);
    }
    switchedTurn('send');

    expect($test->sent)->toHaveCount($sent + 1)->and($test->ran)->toBe([]);
}

// The mode can be switched between a question and the turn that carries the
// answer out. A yes was given for the subagent the question was about.
it('starts an approved subagent only when the mode of the turn declares it the same way', function (string $form, ?string $agent, string $to, bool $starts): void {
    helperModes();
    $this->agent = $agent;
    $id = helperAsked('asks helper');
    switchedSession()->usingMode($to);
    helperYes($form, $id);

    expectHelperStarts($starts, $id);
})->with(['decide', 'streamDecision', 'a stored answer'])->with(['the general agent' => [null], 'a named agent' => ['support']])->with([
    'no switch' => ['asks helper', true],
    'the same declaration' => ['the same declaration', true],
    'the same declaration, not asked for' => ['the same declaration, not asked for', true],
    'another child mode' => ['another child mode', false],
    'another budget' => ['another budget', false],
    'a cost limit' => ['a cost limit', false],
    'another description' => ['another description', false],
    'another conversation' => ['another conversation', false],
    'no subagent' => ['no helper', false],
]);

it('starts no approved subagent under a mode that offers every registered tool and does not declare it', function (string $form): void {
    helperModes();
    $id = helperAsked('asks helper');
    switchedSession()->usingMode('every tool, no helper');
    helperYes($form, $id);

    expectHelperStarts(false, $id);
})->with(['decide', 'streamDecision', 'a stored answer']);

it('does not take a subagent for a registered tool of its name, nor the tool for the subagent', function (string $form, string $from, string $to, array $ran, bool $away): void {
    helperModes();
    registeredHelper($this);
    $id = helperAsked($from);
    switchedSession()->usingMode($to);
    helperYes($form, $id);

    expect($this->sent)->toHaveCount(2)
        ->and($this->ran)->toBe($ran)
        ->and(str_contains($this->sent[1], SWITCHED_AWAY))->toBe($away);
    switchedTurn('send');

    expect($this->sent)->toHaveCount(3)->and($this->ran)->toBe($ran);
})->with(['decide', 'streamDecision', 'a stored answer'])->with([
    'asked about the subagent' => ['asks helper', 'a registered tool', [], true],
    'asked about the tool' => ['a registered tool', 'asks helper', [], true],
    'asked about the tool, which stays one' => ['a registered tool', 'the registered tool too', ['helper'], false],
]);

it('reads the declaration a step was stored with as data', function (string $to, bool $starts): void {
    helperModes();
    $id = helperAsked('asks helper');
    // Another language writes the fields in its own order and a number its own way.
    helperStep(function (array $payload): array {
        expect($payload['harness_asked_subagents'])->toHaveCount(1);
        $declared = array_reverse($payload['harness_asked_subagents'][0]['subagent']);
        $declared['max_steps'] = (float) $declared['max_steps'];
        $payload['harness_asked_subagents'] = [['subagent' => $declared, 'tool' => 'helper']];

        return $payload;
    });
    switchedSession()->usingMode($to);
    switchedYes('decide', [$id]);

    expectHelperStarts($starts, $id);
})->with(['the same declaration' => ['the same declaration', true], 'another budget' => ['another budget', false]]);

it('starts no subagent for a step whose declaration cannot be read', function (mixed $stored): void {
    helperModes();
    $id = helperAsked('asks helper');
    helperStep(fn (array $payload): array => [...$payload, 'harness_asked_subagents' => $stored]);
    switchedYes('decide', [$id]);

    expectHelperStarts(false, $id);
})->with([
    'nothing' => [null],
    'a text' => ['helper'],
    'no entry' => [[]],
    'an entry for another tool' => [[['tool' => 'wipe', 'subagent' => null]]],
    'an entry without a declaration' => [[['tool' => 'helper']]],
    'no subagent' => [[['tool' => 'helper', 'subagent' => null]]],
    'a declaration that could not be stored' => [[['tool' => 'helper', 'subagent' => false]]],
    'a part of the declaration' => [[['tool' => 'helper', 'subagent' => ['mode' => 'child']]]],
]);

it('carries out an answer to a step stored without the declaration only in the mode it was asked in', function (string $since, bool $starts): void {
    helperModes();
    $id = helperAsked('asks helper');
    helperStepWithoutDeclaration();
    match ($since) {
        'nothing' => null,
        'a switch' => switchedSession()->usingMode('the same declaration'),
        'another run' => switchedSession()->beginRun('run_between', 'asks helper', 'openai', 'gpt-4o')->completeRun('run_between', 'stop'),
        'a lost state' => app(SessionStoreManager::class)->ephemeral()->forget(switchedSession()->key().':ephemeral'),
    };
    switchedYes('decide', [$id]);

    expectHelperStarts($starts, $id);
})->with([
    'nothing since' => ['nothing', true],
    'a switch since' => ['a switch', false],
    'another run since' => ['another run', false],
    'its state lost since' => ['a lost state', false],
]);

// A call beside the question outlasts its turn: the step is stored only once
// that call has its result, and says what was asked about all the same.
it('starts an approved subagent of a step that was held only when the mode of the turn declares it the same way', function (string $form, string $to, bool $starts): void {
    helperModes();
    $capabilities = new ArrayObject;
    app(ToolRegistry::class)->register((new Tool)->as('wipe')->for('wipe')->using(static fn (): PendingTool => PendingTool::start(static function (string $capability) use ($capabilities): void {
        $capabilities[] = $capability;
    }, 900)));
    switchedSession()->usingMode('asks helper');
    $this->replies = [['helper', 'wipe']];
    switchedTurn('send');
    expect($capabilities)->toHaveCount(1)
        ->and(switchedQuestions())->toBe([])
        ->and(switchedSession()->completeTool($capabilities[0], 'WIPED'))->toBe(CompleteOutcome::Ok);
    $ids = switchedQuestions();
    $step = json_decode((string) DB::table('harness_thread_messages')->where('type', 'assistant')->value('payload'), true);
    expect($ids)->toHaveCount(1)
        ->and($this->sent)->toHaveCount(1)
        ->and($step['harness_asked_subagents'])->toHaveCount(1)
        ->and($step['harness_asked_subagents'][0]['tool'])->toBe('helper')
        ->and($step['harness_asked_subagents'][0]['subagent']['mode'])->toBe('child');

    switchedSession()->usingMode($to);
    helperYes($form, $ids[0]);

    expectHelperStarts($starts, $ids[0]);
})->with(['decide', 'streamDecision', 'a stored answer'])->with([
    'the same declaration' => ['the same declaration', true],
    'another budget' => ['another budget', false],
]);

it('carries out an answer to a step stored without the declaration about a tool no mode delegates by its name', function (string $to): void {
    helperModes();
    // Both modes ask about the tool: one that does not takes no approval of it.
    config()->set('prism-harness.agent.modes.every tool, asking', [...config('prism-harness.agent.modes.asking'), 'tools' => ['*']]);
    switchedSession()->usingMode('asking');
    $this->replies = [['wipe']];
    switchedTurn('send');
    $ids = switchedQuestions();
    helperStepWithoutDeclaration();
    switchedSession()->usingMode($to);
    switchedYes('decide', $ids);

    expect($ids)->toHaveCount(1)->and($this->ran)->toBe(['wipe'])->and($this->sent)->toHaveCount(2);
})->with(['no switch' => ['asking'], 'another mode' => ['every tool, asking']]);

it('carries out an answer to a step the application recorded under the declaration of the turn', function (): void {
    helperModes();
    switchedSession()->usingMode('asks helper');
    switchedSession()->thread()->record([new UserMessage('go'), new AssistantMessage('', [new ToolCall('fc_1', 'helper', ['task' => 'help'], 'call_1')], [], [new ToolApprovalRequest('apr_own', 'fc_1')])]);
    switchedSession()->usingMode('another budget');
    switchedYes('decide', ['apr_own']);

    // The request of the subagent, and that of the turn.
    expect($this->sent)->toHaveCount(2)->and($this->sent[1])->not->toContain(SWITCHED_AWAY);
});

/** What the last call answered in the given request reads. */
function switchedOutput(int $request): string
{
    $outputs = array_filter(json_decode(test()->sent[$request], true)['input'], fn (array $item): bool => ($item['type'] ?? null) === 'function_call_output');

    return (string) (end($outputs)['output'] ?? '');
}

// "*" in the tools of a mode stands for the registered tools. A mode offers
// the subagents, skills and plan tools it lists itself.
it('starts a subagent under the mode switched to while the model answered only when that mode declares it the same way', function (string $form, ?string $agent, string $to, bool $starts): void {
    helperModes();
    $this->agent = $agent;
    switchedSession()->usingMode('the same declaration, not asked for');
    $this->replies = [['helper']];
    $this->meanwhile = [fn () => switchedSession()->usingMode($to)];
    switchedTurn($form);

    // The subagent makes one request of its own.
    $sent = $starts ? 3 : 2;
    expect($this->sent)->toHaveCount($sent)
        ->and(switchedOutput($sent - 1) === SWITCHED_AWAY)->toBe(! $starts);
})->with(['send', 'sendStructured', 'stream', 'streamSteps'])->with(['the general agent' => [null], 'a named agent' => ['support']])->with([
    'the same declaration' => ['the same declaration, once more', true],
    'another child mode' => ['another child mode', false],
    'another budget' => ['another budget', false],
    'a cost limit' => ['a cost limit', false],
    'another description' => ['another description', false],
    'another conversation' => ['another conversation', false],
    'no subagent' => ['no helper', false],
]);

it('starts no subagent under a mode with every registered tool, and no tool in the place of a subagent of its name', function (string $form, string $from, string $to, array $ran): void {
    helperModes();
    registeredHelper($this);
    config()->set('prism-harness.agent.modes.a registered tool.requires_approval', []);
    config()->set('prism-harness.agent.modes.the registered tool too.requires_approval', []);
    switchedSession()->usingMode($from);
    $this->replies = [['helper']];
    $this->meanwhile = [fn () => switchedSession()->usingMode($to)];
    switchedTurn($form);

    expect($this->sent)->toHaveCount(2)
        ->and($this->ran)->toBe($ran)
        ->and(switchedOutput(1))->toBe($ran === [] ? SWITCHED_AWAY : 'ok');
})->with(['send', 'stream'])->with([
    'a subagent, every tool' => ['the same declaration, not asked for', 'also wide', []],
    'a subagent, a registered tool' => ['the same declaration, not asked for', 'a registered tool', []],
    'a registered tool, a subagent' => ['a registered tool', 'the same declaration, not asked for', []],
    'a registered tool, which stays one' => ['a registered tool', 'the registered tool too', ['helper']],
    'a registered tool, every tool' => ['a registered tool', 'also wide', ['helper']],
]);

it('asks before it starts a subagent the mode switched to asks about, and starts it once', function (?string $agent): void {
    helperModes();
    $this->agent = $agent;
    switchedSession()->usingMode('the same declaration, not asked for');
    $this->replies = [['helper']];
    $this->meanwhile = [fn () => switchedSession()->usingMode('the same declaration')];
    switchedTurn('send');
    expect($this->sent)->toHaveCount(1)->and(switchedQuestions())->toHaveCount(1);
    switchedYes('decide', switchedQuestions());

    expect($this->sent)->toHaveCount(3)->and(switchedOutput(2))->not->toBe(SWITCHED_AWAY);
    switchedTurn('send');

    expect($this->sent)->toHaveCount(4);
})->with(['the general agent' => [null], 'a named agent' => ['support']]);

it('starts an approved subagent only when the mode an earlier approved call switched to declares it the same way', function (string $form, ?string $agent, ?string $to, bool $starts): void {
    helperModes();
    $this->agent = $agent;
    switchedSession()->usingMode('asks helper');
    $this->replies = [['pay', 'helper']];
    switchedTurn('send');
    $ids = switchedQuestions();
    expect($ids)->toHaveCount(2);
    $this->to = $to;
    switchedYes($form, $ids);

    $sent = $starts ? 3 : 2;
    expect($this->sent)->toHaveCount($sent)
        ->and($this->ran)->toBe(['pay'])
        ->and(switchedOutput($sent - 1) === SWITCHED_AWAY)->toBe(! $starts);
})->with(['decide', 'streamDecision'])->with(['the general agent' => [null], 'a named agent' => ['support']])->with([
    'no switch' => [null, true],
    'the same declaration' => ['the same declaration', true],
    'another child mode' => ['another child mode', false],
    'another budget' => ['another budget', false],
    'no subagent' => ['no helper', false],
]);

it('reads a skill only under a mode that has it', function (string $form, ?string $agent, string $to, bool $reads): void {
    $base = config('prism-harness.agent.modes.wide');
    foreach ([
        'the skill' => ['skills' => ['remotion']],
        'the skill and another' => ['skills' => ['captions', 'remotion']],
        'another skill' => ['skills' => ['captions']],
        'no skills' => [],
        'every tool' => ['tools' => ['*']],
        'every tool, another skill' => ['tools' => ['*'], 'skills' => ['captions']],
    ] as $name => $mode) {
        config()->set("prism-harness.agent.modes.{$name}", [...$base, ...$mode]);
        if (! isset($mode['tools'])) {
            // A named agent lists the skill reader as a tool.
            config()->set("prism-harness.agents.support.modes.{$name}", [...$base, ...$mode, 'tools' => [...$base['tools'], 'skill_read']]);
        }
    }
    config()->set('prism-harness.agents.support.modes.every tool', [...$base, 'skills' => ['remotion']]);
    config()->set('prism-harness.agents.support.modes.every tool, another skill', [...$base, 'skills' => ['captions']]);
    $this->agent = $agent;
    switchedSession()->usingMode('the skill');
    $this->replies = [['skill_read']];
    $this->meanwhile = [fn () => switchedSession()->usingMode($to)];
    switchedTurn($form);

    expect($this->sent)->toHaveCount(2)
        ->and(str_contains(switchedOutput(1), 'Router for all Remotion skills'))->toBe($reads)
        ->and(switchedOutput(1) === SWITCHED_AWAY)->toBe(! $reads);
})->with(['send', 'sendStructured', 'stream', 'streamSteps'])->with(['the general agent' => [null], 'a named agent' => ['support']])->with([
    'no switch' => ['the skill', true],
    'a mode with it and another' => ['the skill and another', true],
    'a mode with another' => ['another skill', false],
    'a mode without skills' => ['no skills', false],
    // For the named agent: a mode that does not list the reader.
    'every tool, no skills' => ['every tool', false],
    'every tool, another skill' => ['every tool, another skill', false],
]);

it('calls a plan tool only under a mode with plans', function (string $form, ?string $agent, string $to, bool $calls): void {
    config()->set('prism-harness.plans.enabled', true);
    $base = config('prism-harness.agent.modes.wide');
    foreach (['plans' => true, 'plans too' => true, 'no plans' => false] as $name => $plans) {
        foreach (['agent', 'agents.support'] as $at) {
            config()->set("prism-harness.{$at}.modes.{$name}", [...$base, 'plans' => $plans]);
        }
    }
    config()->set('prism-harness.agent.modes.also wide, plans', [...$base, 'tools' => ['*'], 'plans' => true]);
    $this->agent = $agent;
    switchedSession()->usingMode('plans');
    $this->replies = [['plan_complete_step']];
    $this->meanwhile = [fn () => switchedSession()->usingMode($to)];
    switchedTurn($form);

    // The tool itself says that there is no such step.
    expect($this->sent)->toHaveCount(2)
        ->and(str_contains(switchedOutput(1), '[plan.'))->toBe($calls)
        ->and(switchedOutput(1) === SWITCHED_AWAY)->toBe(! $calls);
})->with(['send', 'stream'])->with([
    'no switch' => [null, 'plans', true],
    'a mode with plans' => [null, 'plans too', true],
    'a mode without plans' => [null, 'no plans', false],
    'every tool, with plans' => [null, 'also wide, plans', true],
    'every tool, without plans' => [null, 'also wide', false],
    'a named agent, no switch' => ['support', 'plans', true],
    'a named agent, a mode with plans' => ['support', 'plans too', true],
    'a named agent, a mode without plans' => ['support', 'no plans', false],
]);
