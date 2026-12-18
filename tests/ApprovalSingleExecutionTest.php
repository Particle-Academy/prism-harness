<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Exceptions\CallRefused;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Tests\Fixtures\CostObserver;
use Tests\Fixtures\Participant;

// An approved call runs ONCE. A resume runs the approved call and then asks
// the provider for the next step; when that request is refused before it is
// sent, nothing reaches the provider, and no later retry, resume or new turn
// runs the call again. Entered where a host enters: Session::decide(),
// streamDecision(), send() and stream(), with the provider faked at HTTP.

beforeEach(function (): void {
    Http::preventStrayRequests();

    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['weather']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);

    $this->ran = [];
    $ran = &$this->ran;
    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran): string {
                $ran[] = $city;

                return "Sunny in {$city}";
            }),
    ]);

    $this->sent = 0;
    $sent = &$this->sent;
    $usage = ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2];
    $first = true;
    Http::fake(function (HttpRequest $request) use (&$sent, &$first, $usage) {
        $sent++;
        if (($request->data()['stream'] ?? false) === true) {
            return Http::response(openaiStream('gpt-4o', 'Done.'), 200, ['Content-Type' => 'text/event-stream']);
        }
        if ($first) {
            $first = false;

            return Http::response(['id' => 'resp_once', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'usage' => $usage,
                'output' => [['id' => 'fc_paris', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"city":"Paris"}', 'call_id' => 'call_paris', 'name' => 'weather']]]);
        }

        return Http::response(fakeOpenaiText('gpt-4o', 'Done.'));
    });
});

require_once __DIR__.'/Support/FallbackFixtures.php';

function onceSession(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Once']))->session('chat');
}

/** A capped run whose host refuses every call while `$refusing` is true. */
function onceRefusingContext(bool &$refusing): RunContext
{
    $observer = new CostObserver;
    $observer->before = static function () use (&$refusing): void {
        if ($refusing) {
            throw new CallRefused('account_exhausted');
        }
    };

    return RunContext::root('once-run', new RunBudget(20, 10.0, maxOutputTokensPerCall: 10), [
        'openai' => ['gpt-4o' => ['inputPerMTok' => 0, 'outputPerMTok' => 10000, 'toolOverheadTokens' => 286]],
    ], observer: $observer);
}

/** A capped run whose cost cap cannot fit one more call. */
function onceSpentContext(): RunContext
{
    return RunContext::root('once-spent', new RunBudget(20, 0.01, maxOutputTokensPerCall: 10), [
        'openai' => ['gpt-4o' => ['inputPerMTok' => 0, 'outputPerMTok' => 10000, 'toolOverheadTokens' => 286]],
    ]);
}

/** @return array<string, Closure(Session, string, ?RunContext): void> */
function onceResumes(): array
{
    return [
        'decide' => fn (Session $session, string $id, ?RunContext $context) => $session->decide([new ToolApprovalResponse($id, true)], $context),
        'streamDecision' => fn (Session $session, string $id, ?RunContext $context) => iterator_to_array($session->streamDecision([new ToolApprovalResponse($id, true)], $context), false),
    ];
}

/** @return array<string, Closure(Session, string, ?RunContext): void> */
function onceRetries(): array
{
    return [
        ...onceResumes(),
        'send an empty prompt' => fn (Session $session, string $id, ?RunContext $context) => $session->send('', context: $context),
        'stream an empty prompt' => fn (Session $session, string $id, ?RunContext $context) => iterator_to_array($session->stream('', context: $context), false),
        'send a new prompt' => fn (Session $session, string $id, ?RunContext $context) => $session->send('And now?', context: $context),
        'stream a new prompt' => fn (Session $session, string $id, ?RunContext $context) => iterator_to_array($session->stream('And now?', context: $context), false),
    ];
}

/** What a retry did: 'ran', or the refusal it met. */
function onceAttempt(string $retry, string $id, ?RunContext $context): string
{
    try {
        onceRetries()[$retry](onceSession(), $id, $context);
    } catch (ApprovalNotPending) {
        return 'not pending';
    } catch (RunNotPermitted) {
        return 'refused';
    }

    return 'ran';
}

function onceExpectWentOn(string $retry, string $outcome, int $sent): void
{
    if (array_key_exists($retry, onceResumes())) {
        expect($outcome)->toBe('not pending');
    } else {
        expect($outcome)->toBe('ran')->and($sent)->toBeGreaterThan(1);
    }
}

it('runs an approved call once when the request after it is refused by the host, whatever retries', function (string $resume, string $retry): void {
    $pending = onceSession()->send('Weather in Paris?')->pendingApprovals();
    expect($pending)->toHaveCount(1)->and($this->sent)->toBe(1);

    $refusing = true;
    $context = onceRefusingContext($refusing);
    $refused = false;
    try {
        onceResumes()[$resume](onceSession(), $pending[0]->approvalId, $context);
    } catch (RunNotPermitted $caught) {
        $refused = $caught->code() === 'account_exhausted';
    }

    // The call ran, and the request that would have followed it never left.
    expect($refused)->toBeTrue()
        ->and($this->ran)->toBe(['Paris'])
        ->and($this->sent)->toBe(1);

    // Every retry, refused again and then admitted: the call never runs twice.
    foreach ([true, false] as $stillRefusing) {
        $refusing = $stillRefusing;
        $outcome = onceAttempt($retry, $pending[0]->approvalId, $context);
        expect($this->ran)->toBe(['Paris']);
    }
    // The admitted retry really went on: a decision is refused as answered,
    // a turn reaches the provider.
    onceExpectWentOn($retry, $outcome, $this->sent);
    expect(onceSession()->approvalStatus($pending[0]->approvalId))->toBe('approved');
})->with(array_keys(onceResumes()))->with(array_keys(onceRetries()));

it('runs an approved call once when the request after it is over the cost cap, whatever retries', function (string $resume, string $retry): void {
    $pending = onceSession()->send('Weather in Paris?')->pendingApprovals();
    expect($pending)->toHaveCount(1);

    $context = onceSpentContext();
    $refused = false;
    try {
        onceResumes()[$resume](onceSession(), $pending[0]->approvalId, $context);
    } catch (RunNotPermitted) {
        $refused = true;
    }

    expect($refused)->toBeTrue()
        ->and($this->ran)->toBe(['Paris'])
        ->and($this->sent)->toBe(1);

    // Again under the spent cap, then with no cap at all.
    foreach ([$context, null] as $retryContext) {
        $outcome = onceAttempt($retry, $pending[0]->approvalId, $retryContext);
        expect($this->ran)->toBe(['Paris']);
    }
    onceExpectWentOn($retry, $outcome, $this->sent);
})->with(array_keys(onceResumes()))->with(array_keys(onceRetries()));

it('runs an approved call once across two resumes racing after a refused request', function (): void {
    $pending = onceSession()->send('Weather in Paris?')->pendingApprovals();
    $refusing = true;
    $context = onceRefusingContext($refusing);
    try {
        onceSession()->decide([new ToolApprovalResponse($pending[0]->approvalId, true)], $context);
    } catch (RunNotPermitted) {
    }
    $refusing = false;

    // A second decision for the same approval, through either path, is
    // refused before anything runs.
    expect(fn () => onceSession()->decide([new ToolApprovalResponse($pending[0]->approvalId, true)], $context))
        ->toThrow(ApprovalNotPending::class)
        ->and(fn () => iterator_to_array(onceSession()->streamDecision([new ToolApprovalResponse($pending[0]->approvalId, true)], $context), false))
        ->toThrow(ApprovalNotPending::class)
        ->and($this->ran)->toBe(['Paris']);
});
