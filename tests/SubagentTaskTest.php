<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Harness\PrismHarness;
use Tests\Fixtures\Participant;

// A subagent sees nothing of the conversation: its task is all it is told.
// Without one it does not start, and the model that called it reads why.

/** @return array{0: int, 1: string} the requests the subagent sent, and what the model that called it reads */
function taskGiven(string $arguments): array
{
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.openai.api_format', 'responses');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.helping', ['system_prompt' => 'You are the helper.', 'tools' => [], 'skills' => [], 'max_steps' => 2]);
    config()->set('prism-harness.agent.modes.chat.tools', []);
    config()->set('prism-harness.agent.modes.chat.subagents', ['helper' => ['description' => 'Helps.', 'mode' => 'helping', 'max_steps' => 2]]);
    $asked = false;
    $started = 0;
    $told = '';
    Http::fake(function (Request $request) use ($arguments, &$asked, &$started, &$told) {
        $body = (string) $request->body();
        $helper = str_contains($body, 'You are the helper.');
        $started += $helper ? 1 : 0;
        $item = ['id' => 'm1', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $helper ? 'Helped.' : 'done', 'annotations' => []]]];
        if (! $helper && ! $asked) {
            $asked = true;
            $item = ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'call_id' => 'call_1', 'name' => 'helper', 'arguments' => $arguments];
        } elseif (! $helper) {
            $told = (string) (array_column(array_filter(json_decode($body, true)['input'], static fn (array $sent): bool => ($sent['type'] ?? null) === 'function_call_output'), 'output', 'call_id')['call_1'] ?? '');
        }

        return Http::response(['id' => 'resp_1', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'output' => [$item],
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]]);
    });
    app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat')->send('go');

    return [$started, $told];
}

it('does not start a subagent whose task is empty', function (string $task): void {
    [$started, $told] = taskGiven(json_encode(['task' => $task], JSON_THROW_ON_ERROR));

    expect($started)->toBe(0)
        ->and($told)->toBe('The [helper] subagent did not start: its task has to be text.');
})->with(['no character' => [''], 'only spaces' => ['   ']]);

it('does not start a subagent called without a task', function (): void {
    [$started, $told] = taskGiven('{}');

    expect($started)->toBe(0)
        ->and($told)->toContain('Missing required parameters')
        ->and($told)->toContain('task');
});

it('starts a subagent that has a task', function (): void {
    [$started, $told] = taskGiven('{"task":"Look it up."}');

    expect($started)->toBe(1)
        ->and($told)->toContain('Helped.');
});
