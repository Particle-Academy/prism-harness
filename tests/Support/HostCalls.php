<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolCall;

require_once __DIR__.'/AskedPayments.php';

const HOST_CALL_OPEN = 'Tool call has no stored result, it may have run';

/** The application records a step with one call of pay per name and a question for each. @param list<string> $names */
function hostCallStep(object $test, array $names, bool $callIds): void
{
    $test->names = [];
    $calls = $questions = [];
    foreach ($names as $i => $name) {
        $n = $i + 1;
        $calls[] = new ToolCall('fc_'.$n, 'pay', ['to' => $name], $callIds ? 'call_'.$n : null);
        $questions[] = new ToolApprovalRequest('apr_'.$n, 'fc_'.$n);
    }
    paySession()->thread()->record([new UserMessage('go'), new AssistantMessage('Payments.', $calls, [], $questions)]);
}

/** Send the next turn; the refusal's code, or null when it was answered. */
function hostCallNext(): ?string
{
    try {
        paySession()->send('next');
    } catch (HasErrorCode $failure) {
        return $failure->code();
    }

    return null;
}

/** @return list<array{0: string, 1: string}> each result of the last request with the id it is sent under, repeats too */
function hostCallRead(object $test): array
{
    $text = static fn (mixed $content): string => is_array($content) ? implode('', array_column($content, 'text')) : (string) $content;
    $read = [];
    $body = end($test->requests);
    foreach ($body['input'] ?? $body['messages'] as $item) {
        if (($item['type'] ?? null) === 'function_call_output') {
            $read[] = [$item['call_id'], $text($item['output'])];
        } elseif (($item['role'] ?? null) === 'tool') {
            $read[] = [$item['tool_call_id'], $text($item['content'])];
        } else {
            foreach (is_array($item['content'] ?? null) ? $item['content'] : [] as $block) {
                if (($block['type'] ?? null) === 'tool_result') {
                    $read[] = [$block['tool_use_id'], $text($block['content'])];
                }
            }
        }
    }

    return $read;
}

/** @return list<array{0: string, 1: mixed}> every stored result: the call's own id, result */
function hostCallStored(): array
{
    $stored = [];
    foreach (DB::table('harness_thread_messages')->orderBy('position')->pluck('payload') as $payload) {
        foreach (json_decode((string) $payload, true)['tool_results'] ?? [] as $result) {
            $stored[] = [$result['tool_call_id'], $result['result']];
        }
    }

    return $stored;
}

/** Every later request goes to a format that pairs results by the call's own id, and is answered with a text. */
function hostCallSentOn(object $test, string $format): void
{
    config()->set('prism.providers.anthropic.api_key', 'sk-test');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    if ($format === 'Anthropic') {
        config()->set('prism-harness.agent.provider', 'anthropic');
        config()->set('prism-harness.agent.model', 'claude-sonnet-5-5');
    }
    Http::swap(new HttpFactory);
    Http::preventStrayRequests();
    Http::fake(function (Request $request) use ($test, $format) {
        str_contains($request->url(), $format === 'Anthropic' ? 'anthropic' : '/chat/completions') || throw new LogicException('The request went to '.$request->url());
        $test->requests[] = json_decode((string) $request->body(), true);

        return Http::response($format === 'Anthropic'
            ? ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'content' => [['type' => 'text', 'text' => 'done']],
                'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]
            : ['id' => 'c1', 'object' => 'chat.completion', 'model' => 'gpt-4o', 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'done'], 'finish_reason' => 'stop']],
                'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]);
    });
}
