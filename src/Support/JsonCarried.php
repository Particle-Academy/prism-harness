<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use JsonSerializable;
use Prism\Prism\ValueObjects\Artifact;
use SplObjectStorage;
use stdClass;
use Throwable;
use WeakMap;

/**
 * A value JSON carries as itself, resolved ONCE into a plain copy: null, a
 * boolean, an integer, a finite float, UTF-8 text, and arrays or plain
 * objects of those, with a JsonSerializable replaced by its output, which
 * must be one of those in turn.
 *
 * json_encode() alone is not that test. It writes a closure, an enum, or an
 * object whose properties are not public, as `{}`, a partial map or a bare
 * value, and it runs a JsonSerializable again each time it is called, so a
 * value checked once could be another value by the time it is sent or
 * stored. The copy runs no code: it is what is sent, stored and read back.
 *
 * A JsonSerializable is asked once per walk, however often it appears; one
 * found again inside its own output, or a plain object inside itself, is a
 * cycle, refused at once.
 *
 * @internal
 */
final class JsonCarried
{
    /** JSON's own default depth; how deep a ROW may go is the row's check. */
    private const MAX_DEPTH = 512;

    /** @var SplObjectStorage<object, mixed> the copy of each object resolved in this walk */
    private SplObjectStorage $done;

    /** @var array<int, true> the objects being resolved, by id: met again, a cycle */
    private array $open = [];

    /** @var WeakMap<Artifact, Artifact|false>|null each artifact's resolved copy, so it is resolved once */
    private static ?WeakMap $artifacts = null;

    private function __construct()
    {
        $this->done = new SplObjectStorage;
    }

    /**
     * The value's plain copy.
     *
     * @return array{0: bool, 1: mixed} whether JSON carries it, and the copy when it does
     */
    public static function copy(mixed $value): array
    {
        $copy = null;
        $carried = (new self)->walk($value, 0, $copy);

        return [$carried, $carried ? $copy : null];
    }

    /**
     * Each artifact with its metadata resolved into its plain copy, or null
     * when one holds what JSON does not carry as itself. An artifact is
     * resolved once, so asking again returns the same copy.
     *
     * @param  array<array-key, mixed>  $artifacts
     * @return list<Artifact>|null
     */
    public static function artifacts(array $artifacts): ?array
    {
        $resolved = [];
        foreach ($artifacts as $artifact) {
            if (! $artifact instanceof Artifact) {
                return null;
            }
            $copy = self::artifact($artifact);
            if ($copy === null) {
                return null;
            }
            $resolved[] = $copy;
        }

        return $resolved;
    }

    private static function artifact(Artifact $artifact): ?Artifact
    {
        self::$artifacts ??= new WeakMap;
        if (! isset(self::$artifacts[$artifact])) {
            [$carried, $metadata] = self::copy($artifact->metadata);
            self::$artifacts[$artifact] = $carried && is_array($metadata)
                ? new Artifact($artifact->data, $artifact->mimeType, $metadata, $artifact->id)
                : false;
        }
        $copy = self::$artifacts[$artifact];

        return $copy === false ? null : $copy;
    }

    private function walk(mixed $value, int $depth, mixed &$copy): bool
    {
        if ($depth >= self::MAX_DEPTH) {
            return false;
        }
        if ($value === null || is_bool($value) || is_int($value)) {
            $copy = $value;

            return true;
        }
        if (is_float($value)) {
            $copy = $value;

            return is_finite($value);
        }
        if (is_string($value)) {
            $copy = $value;

            return mb_check_encoding($value, 'UTF-8');
        }
        if (is_array($value)) {
            return $this->entries($value, $depth, $copy);
        }
        // A plain object, as decoded JSON holds one, and a JsonSerializable:
        // nothing else, so an enum, a DateTime or an ArrayObject is refused.
        if (! is_object($value) || ! ($value::class === stdClass::class || $value instanceof JsonSerializable)) {
            return false;
        }
        if ($this->done->contains($value)) {
            $copy = $this->done[$value];

            return true;
        }
        $id = spl_object_id($value);
        if (isset($this->open[$id])) {
            return false;
        }
        $this->open[$id] = true;
        try {
            if ($value instanceof JsonSerializable) {
                try {
                    $output = $value->jsonSerialize();
                } catch (Throwable) {
                    return false;
                }
                $resolved = null;
                if (! $this->walk($output, $depth + 1, $resolved)) {
                    return false;
                }
            } else {
                $entries = null;
                if (! $this->entries(get_object_vars($value), $depth, $entries)) {
                    return false;
                }
                $resolved = (object) $entries;
            }
        } finally {
            unset($this->open[$id]);
        }
        $this->done[$value] = $resolved;
        $copy = $resolved;

        return true;
    }

    /** @param array<array-key, mixed> $entries */
    private function entries(array $entries, int $depth, mixed &$copy): bool
    {
        $out = [];
        foreach ($entries as $key => $entry) {
            if (is_string($key) && ! mb_check_encoding($key, 'UTF-8')) {
                return false;
            }
            $resolved = null;
            if (! $this->walk($entry, $depth + 1, $resolved)) {
                return false;
            }
            $out[$key] = $resolved;
        }
        $copy = $out;

        return true;
    }
}
