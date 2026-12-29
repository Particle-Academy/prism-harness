<?php

declare(strict_types=1);

namespace Prism\Harness\Contracts;

/**
 * A store that can read an entry as it is committed now, also inside a
 * transaction whose snapshot is older.
 *
 * Whether a person cancelled the run is asked inside the transaction that
 * stores the start of a call. On a database that gives a transaction one
 * snapshot, a plain read there would not see a cancel that landed since the
 * snapshot was taken. A store without this is read with `get()`.
 */
interface ReadsCurrentState
{
    /**
     * The entry at `$key` as the newest commit left it, locked against a
     * change until the surrounding transaction ends.
     *
     * @return array<string, mixed>|null
     */
    public function current(string $key): ?array;
}
