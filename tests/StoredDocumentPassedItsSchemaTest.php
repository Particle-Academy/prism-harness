<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Harness\Exceptions\StructuredSchemaViolation;
use Prism\Harness\Models\Thread;
use Prism\Prism\Contracts\Schema;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\Structured\Step as StructuredStep;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\Usage;

require_once __DIR__.'/Support/CallBudgetFixtures.php';

// The stored answer of a structured turn holds the parsed document only after
// the document has passed its schema. The text of a refused one is kept. Each
// case runs without a cost limit and with one: the two store a turn apart.

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.anthropic.api_key', 'synthetic-test-key');
});

/** @param  array<string, mixed>  $document */
function storedDocumentReply(array $document): StructuredResponse
{
    $text = (string) json_encode($document);
    $usage = new Usage(3, 2, cost: 0.04);
    $meta = new Meta('call-1', 'budget-model');

    return new StructuredResponse(collect([new StructuredStep(text: $text, finishReason: FinishReason::Stop, usage: $usage,
        meta: $meta, messages: [], systemPrompts: [], structured: $document)]), $text, $document, FinishReason::Stop, $usage, $meta);
}

/** @return list<array{string, array<string, mixed>}> each stored row's type and payload */
function storedDocumentRows(): array
{
    return Thread::query()->firstOrFail()->storedMessages()->orderBy('position')->get()
        ->map(fn ($row): array => [$row->type, $row->payload])->all();
}

it('stores a document that misses its schema as text only', function (bool $capped): void {
    Prism::fake([storedDocumentReply(['ok' => 'perhaps', 'role' => 'admin'])]);
    $session = callBudgetSession();

    expect(fn () => $session->sendStructured('go', callBudgetSchema(), context: $capped ? callBudgetContext() : null))
        ->toThrow(StructuredSchemaViolation::class);

    $rows = storedDocumentRows();
    expect(array_column($rows, 0))->toBe(['user', 'assistant'])
        ->and($rows[1][1]['content'])->toBe('{"ok":"perhaps","role":"admin"}')
        ->and($rows[1][1]['additional_content'] ?? [])->not->toHaveKey('structured');
})->with(['no cost limit' => false, 'a cost limit' => true]);

it('stores a document that passed its schema as text and parsed', function (bool $capped): void {
    Prism::fake([storedDocumentReply(['ok' => true])]);

    $response = callBudgetSession()->sendStructured('go', callBudgetSchema(), context: $capped ? callBudgetContext() : null);

    $rows = storedDocumentRows();
    expect($response->structured())->toBe(['ok' => true])
        ->and(array_column($rows, 0))->toBe(['user', 'assistant'])
        ->and($rows[1][1]['content'])->toBe('{"ok":true}')
        ->and($rows[1][1]['additional_content']['structured'] ?? null)->toBe(['ok' => true]);
})->with(['no cost limit' => false, 'a cost limit' => true]);

it('stores the turn without a parsed document when the check itself fails', function (bool $capped): void {
    $schema = new class implements Schema
    {
        public bool $unreadable = false;

        public function name(): string
        {
            return 'answer';
        }

        public function toArray(): array
        {
            return $this->unreadable ? throw new RuntimeException('The schema cannot be read.') : callBudgetSchema()->toArray();
        }
    };
    // Readable for the request, and no longer when the reply is checked.
    Http::fake(function () use ($schema) {
        $schema->unreadable = true;

        return Http::response(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'budget-model',
            'content' => [['type' => 'text', 'text' => '{"ok":true}']], 'stop_reason' => 'end_turn', 'stop_sequence' => null,
            'usage' => ['input_tokens' => 3, 'output_tokens' => 2]]);
    });
    $session = callBudgetSession();

    expect(fn () => $session->sendStructured('go', $schema, context: $capped ? callBudgetContext() : null))
        ->toThrow(RuntimeException::class, 'The schema cannot be read.');

    $rows = storedDocumentRows();
    expect(array_column($rows, 0))->toBe(['user', 'assistant'])
        ->and($rows[1][1]['additional_content'] ?? [])->not->toHaveKey('structured');
})->with(['no cost limit' => false, 'a cost limit' => true]);
