<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Enums\CompleteOutcome;
use Prism\Harness\Events\RunFinished;
use Prism\Harness\Exceptions\StructuredSchemaViolation;
use Prism\Harness\Fallback\FallbackTimer;
use Prism\Harness\Fallback\LimitWindows;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Tool;

require_once __DIR__.'/Support/PendingFixtures.php';

// Anthropic can write a document beside a tool call, as text (its native
// output format) or as the input of the document tool (tool mode). The turn
// is not over then, so the document was never checked against the schema: the
// application is not given it as the turn's result, whether the call waits
// for a person or for the application. The document here misses the schema.

const UNCHECKED_TITLE = 987654;

beforeEach(function (): void {
    Http::preventStrayRequests();
    app()->instance(FallbackWire::class, new FallbackWire);
    app()->instance(FallbackTimer::class, new FakeTimer);
    app()->instance(PendingProbe::class, new PendingProbe);
    app(LimitWindows::class)->flush();
    Carbon::setTestNow(Carbon::createFromTimestamp(1_800_000_000));
    $this->paid = [];
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function uncheckedSchema(): ObjectSchema
{
    return new ObjectSchema('doc', 'A document.', [new StringSchema('title', 'The title.')], ['title']);
}

function uncheckedText(): string
{
    return '{"title": '.UNCHECKED_TITLE.', "role": "admin"}';
}

/** A reply holding the call `$tool` and a document beside it. @param array<string, mixed> $input @return array<string, mixed> */
function uncheckedReply(string $form, string $tool, array $input): array
{
    $call = ['type' => 'tool_use', 'id' => 'toolu_call', 'name' => $tool, 'input' => $input];

    return uncheckedMessage($form === 'native output format'
        ? [['type' => 'text', 'text' => uncheckedText()], $call]
        : [$call, ['type' => 'tool_use', 'id' => 'toolu_doc', 'name' => 'output_structured_data', 'input' => ['title' => UNCHECKED_TITLE, 'role' => 'admin']]], 'tool_use');
}

/** @param list<array<string, mixed>> $content @return array<string, mixed> */
function uncheckedMessage(array $content, string $stop): array
{
    return ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'content' => $content,
        'stop_reason' => $stop, 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];
}

function uncheckedSession(string $form, string $tool): Session
{
    config()->set('prism-harness.agent.modes.chat.provider_options', $form === 'tool mode' ? ['use_tool_calling' => true] : []);
    foreach ([ModeRegistry::class, AgentRuntime::class, PrismHarness::class] as $class) {
        app()->forgetInstance($class);
    }

    return fallbackSession('anthropic', 'claude-sonnet-5-5', [], [$tool], 'pending');
}

it('gives no document of a turn whose call waits for a person', function (string $form): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['pay']);
    $session = uncheckedSession($form, 'pay');
    app(ToolRegistry::class)->register((new Tool)->as('pay')->for('Pay.')->withStringParameter('to', 'Who')->using(function (string $to): string {
        $this->paid[] = $to;

        return 'PAID '.$to;
    }));
    pwire()->reply('claude-sonnet-5-5', 200, uncheckedReply($form, 'pay', ['to' => 'ALICE']))->install();
    $finished = 0;
    Event::listen(RunFinished::class, function () use (&$finished): void {
        $finished++;
    });

    $returned = $violation = null;
    try {
        $returned = $session->sendStructured('Go', uncheckedSchema());
    } catch (StructuredSchemaViolation $thrown) {
        $violation = $thrown;
    }

    expect($returned)->toBeNull()
        ->and($violation)->toBeInstanceOf(StructuredSchemaViolation::class)
        ->and($violation?->code())->toBe('structured_unreadable')
        ->and($violation?->getMessage())->not->toContain((string) UNCHECKED_TITLE)
        ->and($violation?->problems())->toBe([])
        // Neither form leaves a text: core reads the document out of it.
        ->and($violation?->document())->toBe('')
        ->and($this->paid)->toBe([])
        ->and($finished)->toBe(0)
        ->and($session->run()['status'] ?? null)->toBe('failed')
        ->and($session->thread()->pendingApprovalIds())->toBe([]);

    // The turn is stored, and no row holds the document.
    $rows = pendingRows();
    expect(array_column($rows, 'type'))->toContain('assistant')
        ->and(json_encode($rows))->not->toContain((string) UNCHECKED_TITLE);
    foreach ($rows as $row) {
        expect($row['payload']['additional_content'] ?? [])->not->toHaveKey('structured');
    }
})->with(['native output format', 'tool mode']);

it('gives no document of a turn that waits for a long-running tool, and stores none', function (string $form): void {
    // Registers the tool whose work goes on after its step.
    pendingSession();
    $session = uncheckedSession($form, 'write_report');
    pwire()->reply('claude-sonnet-5-5', 200, uncheckedReply($form, 'write_report', ['topic' => 'q3']))
        ->reply('claude-sonnet-5-5', 200, uncheckedMessage([['type' => 'text', 'text' => 'Done.']], 'end_turn'))->install();

    $response = $session->sendStructured('Go', uncheckedSchema());

    expect($response->awaitingTool())->toHaveCount(1)
        ->and($response->outcome())->toBe('awaiting_tool')
        ->and($response->structured())->toBe([])
        ->and($response->response->structured)->toBeNull()
        ->and($response->response->steps)->not->toBeEmpty();
    foreach ($response->response->steps as $step) {
        expect($step->structured)->toBe([]);
    }

    expect($session->completeTool(probe()->capabilities[0], 'written'))->toBe(CompleteOutcome::Ok);

    // The step is stored with its real result, and no row holds a document as its answer.
    $rows = pendingRows();
    expect(json_encode($rows))->toContain('written');
    foreach ($rows as $row) {
        expect($row['payload']['additional_content'] ?? [])->not->toHaveKey('structured');
    }
})->with(['native output format', 'tool mode']);
