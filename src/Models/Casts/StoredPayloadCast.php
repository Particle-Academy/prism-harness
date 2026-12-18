<?php

declare(strict_types=1);

namespace Prism\Harness\Models\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Prism\Harness\Exceptions\UnmappableContent;
use Prism\Harness\Support\StoredPayload;

/**
 * A thread row's payload: written as Eloquent's `array` cast writes it, read
 * through {@see StoredPayload}, so what is replayed keeps its JSON container
 * types.
 *
 * @implements CastsAttributes<array<array-key, mixed>, mixed>
 */
final class StoredPayloadCast implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     * @return array<array-key, mixed>|null
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        if ($value === null) {
            return null;
        }
        $type = $attributes['type'] ?? null;

        return StoredPayload::decode(is_string($type) ? $type : '', $value);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }
        // The one boundary every row is written through: whatever in it JSON
        // cannot carry, wherever it sits, is the same coded refusal, thrown
        // inside the write's transaction, so nothing of the turn is stored.
        // So is a row the reader could not read back: written, it would make
        // the thread unreadable from that row on.
        $json = json_encode($value);
        if ($json === false || ! StoredPayload::readable($json)) {
            throw UnmappableContent::unserialisableValue();
        }

        return $json;
    }
}
