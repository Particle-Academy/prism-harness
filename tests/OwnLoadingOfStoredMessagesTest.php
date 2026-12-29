<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Casts\Json;
use Illuminate\Support\Facades\Event;
use Prism\Harness\Models\ThreadMessage;

require_once __DIR__.'/Support/AskedPayments.php';

// An application can change a stored message as it is loaded: with a listener
// of the model's `retrieved` event, or with a JSON decoder of its own.

beforeEach(function (): void {
    paySetUp($this);
    $this->names = [];
    payStore('user', ['content' => 'SEALED', 'additional_content' => [], 'additional_attributes' => []]);
    payStore('assistant', ['content' => 'Fine.', 'tool_calls' => [], 'additional_content' => [], 'tool_approval_requests' => []]);
});

function openSealed(ThreadMessage $message): void
{
    if (($message->payload['content'] ?? null) === 'SEALED') {
        $message->payload = [...$message->payload, 'content' => 'OPENED'];
    }
}

it('sends a stored message as the application loads it', function (Closure $open, string $sent, string $not): void {
    $open();
    try {
        paySession()->send('next');
    } finally {
        Json::decodeUsing(null);
    }

    $body = json_encode($this->requests, JSON_THROW_ON_ERROR);
    expect($this->requests)->toHaveCount(1)
        ->and($body)->toContain($sent)
        ->and($body)->not->toContain($not);
})->with([
    'a listener of the model' => [fn () => ThreadMessage::retrieved(openSealed(...)), 'OPENED', 'SEALED'],
    'a listener of every model' => [fn () => Event::listen('eloquent.retrieved: *', static fn (string $event, array $models) => array_map(static fn (object $model) => $model instanceof ThreadMessage && openSealed($model), $models)), 'OPENED', 'SEALED'],
    'a decoder' => [fn () => Json::decodeUsing(static fn (mixed $value, ?bool $associative = true): mixed => json_decode(str_replace('SEALED', 'OPENED', (string) $value), $associative)), 'OPENED', 'SEALED'],
    'nothing of its own' => [fn () => null, 'SEALED', 'OPENED'],
]);
