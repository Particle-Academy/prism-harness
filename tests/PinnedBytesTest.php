<?php

declare(strict_types=1);

use Prism\Harness\Support\StoredItemKinds;

// Files whose bytes are pinned or compared across languages are stored and
// checked out byte for byte, whatever the platform's line endings: git never
// converts them (`-text`), the committed blob is the pinned bytes, and the
// harness refuses a classification whose bytes are not the pinned ones
// rather than reading a converted copy.

const PINNED_STORED_ITEM_KINDS = 'b9257808cf35d97fe549d9ba82c58bd8df22cea0d2baa98ced9a7aa11b52ea1c';

/** The vendored copies of shared corpus and contract files. */
const PINNED_COPIES = [
    'resources/stored-item-kinds.json',
    'tests/Fixtures/harness-agent-addresses.json',
    'tests/Fixtures/harness-session-key.json',
    'tests/Fixtures/harness-thread-rows.json',
    'tests/Fixtures/harness-turn-attachments.json',
    'tests/Fixtures/started-calls.json',
];

function pinnedGit(string ...$args): string
{
    $root = dirname(__DIR__);
    $command = 'git -C '.escapeshellarg($root).' '.implode(' ', array_map('escapeshellarg', $args));
    $out = shell_exec($command);

    return is_string($out) ? $out : '';
}

it('stores every vendored corpus and contract copy without line-ending conversion', function (string $path): void {
    expect(trim(pinnedGit('check-attr', 'text', '--', $path)))->toBe($path.': text: unset');
})->with(PINNED_COPIES);

it('commits the classification with its pinned bytes, read through git', function (): void {
    expect(hash('sha256', pinnedGit('cat-file', 'blob', 'HEAD:resources/stored-item-kinds.json')))->toBe(PINNED_STORED_ITEM_KINDS)
        ->and(hash_file('sha256', StoredItemKinds::path()))->toBe(PINNED_STORED_ITEM_KINDS)
        ->and(StoredItemKinds::SHA256)->toBe(PINNED_STORED_ITEM_KINDS);
});

it('reads a classification only when its bytes are the pinned bytes', function (): void {
    $bytes = (string) file_get_contents(StoredItemKinds::path());
    $crlf = str_replace("\n", "\r\n", $bytes);
    $reindented = json_encode(json_decode($bytes, true, 512, JSON_THROW_ON_ERROR), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";

    $refused = function (string $copy): ?string {
        try {
            StoredItemKinds::decode($copy);
        } catch (LogicException $failure) {
            return $failure->getMessage();
        }

        return null;
    };

    expect(StoredItemKinds::decode($bytes)['providers'] ?? null)->toBeArray()
        ->and($crlf)->not->toBe($bytes)
        ->and($refused($crlf))->toBe('The stored item classification does not have its pinned bytes.')
        ->and($reindented)->not->toBe($bytes)
        ->and($refused($reindented))->toBe('The stored item classification does not have its pinned bytes.')
        ->and($refused(''))->toBe('The stored item classification does not have its pinned bytes.');
});
