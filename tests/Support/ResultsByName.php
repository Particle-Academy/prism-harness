<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolResult;

require_once __DIR__.'/AskedPayments.php';

/** A tool `pay` that needs approval, on a provider whose results carry the tool's name and no id. Its first reply calls it for ALICE when `$test->asks` is set. */
function byNameSetUp(object $test, string $provider): void
{
    Http::preventStrayRequests();
    config()->set('prism.providers.gemini.api_key', 'sk-test');
    config()->set('prism.providers.vertex', ['project_id' => 'p', 'region' => 'us-central1', 'access_token' => 'sk-test']);
    config()->set('prism.providers.ollama.url', 'http://ollama.test');
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $provider === 'ollama' ? 'm' : 'gemini-3-pro');
    config()->set('prism-harness.agent.modes.chat.tools', ['pay', 'look']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['pay']);
    $test->paid = [];
    $test->requests = [];
    $test->asks = false;
    app(ToolRegistry::class)->register((new Tool)->as('look')->for('Look.')->using(static fn (): string => 'LOOKED'));
    app(ToolRegistry::class)->register((new Tool)->as('pay')->for('Pay.')->withStringParameter('to', 'Who')->using(function (string $to) use ($test): string {
        $test->paid = [...$test->paid, $to];

        return "PAID {$to}";
    }));
    Http::fake(function (Request $request) use ($test, $provider) {
        $test->requests = [...$test->requests, json_decode((string) $request->body(), true)];
        [$asks, $test->asks] = [$test->asks, false];

        $reply = $provider === 'ollama'
            ? ['model' => 'm', 'message' => ['role' => 'assistant', 'content' => $asks ? '' : 'done', ...($asks ? ['tool_calls' => [['function' => ['name' => 'pay', 'arguments' => ['to' => 'ALICE']]]]] : [])], 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 1, 'eval_count' => 1]
            : ['candidates' => [['content' => ['role' => 'model', 'parts' => [$asks ? ['functionCall' => ['name' => 'pay', 'args' => ['to' => 'ALICE']]] : ['text' => 'done']]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1]];

        // Ollama streams the same line; Gemini and Vertex send it as an event.
        return str_contains($request->url(), ':streamGenerateContent')
            ? Http::response('data: '.json_encode($reply)."\n\n", 200, ['Content-Type' => 'text/event-stream'])
            : Http::response($reply);
    });
}

/** The application records results of pay, each as [call id, text]; the refusal's code, or null when they are stored. */
function byNameRecord(array ...$results): ?string
{
    try {
        paySession()->thread()->record([new ToolResultMessage(array_map(static fn (array $result): ToolResult => new ToolResult($result[0], 'pay', ['to' => 'ALICE'], $result[1]), $results))]);
    } catch (Throwable $failure) {
        return $failure instanceof HasErrorCode ? $failure->code() : $failure::class;
    }

    return null;
}

/** A yes given while another request holds the session: decide() stores it and throws SessionLocked, so no run acts on it yet. */
function byNameApprove(string $approval): void
{
    expect(payWhileHeld(static fn (): ?Throwable => payAnswer('decide()', [[$approval, true]])))->toBeInstanceOf(SessionLocked::class);
}

/** @return array{0: string, 1: string} the id of the stored call and that of its question */
function byNameAsked(): array
{
    $step = json_decode((string) DB::table('harness_thread_messages')->where('type', 'assistant')->value('payload'), true);

    return [$step['tool_calls'][0]['id'], $step['tool_approval_requests'][0]['approval_id']];
}
