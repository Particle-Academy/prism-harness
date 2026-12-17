<?php

declare(strict_types=1);

namespace Prism\Harness\Models\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\JsonEncodingException;
use Illuminate\Database\Eloquent\Model;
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
        $json = json_encode($value);
        if ($json === false) {
            throw JsonEncodingException::forAttribute($model, $key, json_last_error_msg());
        }

        return $json;
    }
}
