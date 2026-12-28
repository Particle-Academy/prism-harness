<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Harness\Exceptions\ApprovalPending;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Fixtures\Participant;

// The application has done the work of calls that still wait, in a step in
// which two questions share an approval id. The README says that the model can
// miss the reason of a denial there, that `record()` refuses a result while the
// call waits, and that a message sent with `send()` tells the model.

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

    Http::fake(['*' => Http::response(['id' => 'resp_reason', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
        'output' => [['id' => 'msg_reason', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant',
            'content' => [['type' => 'output_text', 'text' => 'Done.', 'annotations' => []]]]],
        'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]])]);
});

function repeatedReasonSession(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/** What the last request sent of the conversation. */
function repeatedReasonLastInput(): string
{
    return (string) json_encode(Http::recorded()->last()[0]->data()['input'] ?? null);
}

it('tells the model of work already done by a message, in a step whose questions share an approval id', function (bool $denyFirst): void {
    expect(repeatedReasonSession()->send('Hello.')->text())->toBe('Done.');
    repeatedReasonSession()->thread()->record([new AssistantMessage('', [
        new ToolCall('o1', 'weather', ['city' => 'Oslo'], 'o1'),
        new ToolCall('l1', 'weather', ['city' => 'Lima'], 'l1'),
    ], [], [
        new ToolApprovalRequest('apr_same', 'o1', ToolApprovalRequest::ARGUMENTS_AS_SENT),
        new ToolApprovalRequest('apr_same', 'l1', ToolApprovalRequest::ARGUMENTS_AS_SENT),
    ])], null, ['weather']);

    // "`record()` refuses a result there while the call waits."
    expect(fn () => repeatedReasonSession()->thread()->record([
        new ToolResultMessage([new ToolResult('o1', 'weather', ['city' => 'Oslo'], 'Rain', 'o1')]),
    ]))->toThrow(ApprovalPending::class);

    if ($denyFirst) {
        // "the model can miss the reason": with this provider the step is no
        // longer sent, so the model reads neither the call nor the reason.
        expect(repeatedReasonSession()->deny('apr_same', 'The application has already done this.')->text())->toBe('Done.')
            ->and($this->ran)->toBe([])
            ->and(repeatedReasonLastInput())->toContain('Hello.')
            ->and(repeatedReasonLastInput())->not->toContain('already done this')
            ->and(repeatedReasonLastInput())->not->toContain('Oslo')
            ->and(repeatedReasonLastInput())->not->toContain('Lima');
    }

    // "call `send()` with a message that says what your application has done.
    // The tool does not run, and the model reads that message."
    expect(repeatedReasonSession()->send('Both cities are looked up: rain in each.')->text())->toBe('Done.')
        ->and($this->ran)->toBe([])
        ->and(repeatedReasonLastInput())->toContain('Both cities are looked up: rain in each.')
        // The step is no longer sent.
        ->and(repeatedReasonLastInput())->not->toContain('Oslo')
        ->and(repeatedReasonLastInput())->not->toContain('Lima');
})->with([
    'by a message alone' => [false],
    'by a message after a denial' => [true],
]);
