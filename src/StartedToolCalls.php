<?php

declare(strict_types=1);

namespace Prism\Harness;

use Throwable;
use WeakMap;

/**
 * Which tool calls a turn had started before the error that ended it.
 *
 * Kept beside the error, never in its message: an error thrown inside a tool
 * can reach a model with its message, and an application may show it.
 */
final class StartedToolCalls
{
    private const SHOWN = 20;

    private const LONGEST = 100;

    /** @var WeakMap<Throwable, string>|null */
    private static ?WeakMap $lines = null;

    /** One sentence that names the calls, or null when none was started or the error did not end a turn. */
    public static function of(Throwable $error): ?string
    {
        return self::$lines[$error] ?? null;
    }

    /**
     * An error object that ended an earlier turn does not keep that turn's sentence.
     *
     * @internal
     */
    public static function note(Throwable $error, ?string $line): void
    {
        self::$lines ??= new WeakMap;
        if ($line === null) {
            unset(self::$lines[$error]);
        } else {
            self::$lines[$error] = $line;
        }
    }

    /**
     * @internal
     *
     * @param  list<array{name: string, id?: string|null}>  $calls  in the order they were started
     */
    public static function line(array $calls): ?string
    {
        if ($calls === []) {
            return null;
        }
        $named = array_map(static fn (array $call): string => self::shown($call['name']).' ['.(($call['id'] ?? '') === '' ? 'no id' : self::shown($call['id'])).']',
            array_slice($calls, 0, self::SHOWN));
        $more = count($calls) - self::SHOWN;

        return 'These tool calls of this turn were started before the error: '.implode(', ', $named).($more > 0 ? ", and {$more} more" : '').'.';
    }

    /** The text in printable ASCII, brackets and backslashes escaped too, cut between characters when it is long. */
    private static function shown(string $text): string
    {
        // Bytes that are no UTF-8 become U+FFFD here.
        $valid = json_decode((string) json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE));
        $parts = array_map(static fn (string $character): string => match (true) {
            preg_match('/^[ -Z^-~]$/D', $character) === 1 => $character,
            strlen($character) === 1 => sprintf('\u%04x', ord($character)),
            default => trim((string) json_encode($character), '"'),
        }, preg_split('//u', is_string($valid) ? $valid : '', -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $whole = implode('', $parts);
        if (strlen($whole) <= self::LONGEST) {
            return $whole;
        }
        $cut = '';
        foreach ($parts as $part) {
            if (strlen($cut.$part) > self::LONGEST - 3) {
                break;
            }
            $cut .= $part;
        }

        return $cut.'...';
    }
}
