<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\AssertionFailedError;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| No temp file survives a test
|--------------------------------------------------------------------------
|
| TestCase gives each test its own temp directory and fails the test if
| anything is still in it at the end. That only covers files made through
| TestCase::tempPath(), so the last test here fails if any test file makes a
| temp file some other way.
|
*/

it('adds a suffix without leaving the tempnam file behind', function (): void {
    $path = TestCase::tempPath('probe', '.wav');

    try {
        expect($path)->toEndWith('.wav')
            ->and(is_file($path))->toBeTrue()
            ->and(scandir(dirname($path)))->toBe(['.', '..', basename($path)]);
    } finally {
        @unlink($path);
    }
});

it('reports and deletes a file a test left behind', function (): void {
    $path = TestCase::tempPath('left');
    $dir = dirname($path);

    expect(TestCase::sweepTempDir())->toBe([basename($path)])
        ->and(file_exists($path))->toBeFalse()
        ->and(is_dir($dir))->toBeFalse();
});

it('makes every temp file in tests through TestCase::tempPath()', function (): void {
    $calls = ['sys_get_temp_dir', 'tempnam', 'tmpfile'];
    $exempt = [realpath(__DIR__.'/TestCase.php'), realpath(__FILE__)];
    $found = [];

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__, FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        if ($file->getExtension() !== 'php' || in_array($file->getRealPath(), $exempt, true)) {
            continue;
        }

        foreach (file($file->getPathname()) ?: [] as $index => $line) {
            foreach ($calls as $call) {
                if (preg_match('/\b'.$call.'\s*\(/', $line) === 1) {
                    $found[] = str_replace('\\', '/', substr($file->getPathname(), strlen(__DIR__) + 1)).':'.($index + 1).' '.$call.'()';
                }
            }
        }
    }

    expect($found)->toBe([]);
});

it('counts no assertion when nothing is left, so a test that asserts nothing is still reported', function (): void {
    $before = Assert::getCount();
    TestCase::assertNoTempFileLeft();
    $after = Assert::getCount();

    expect($after)->toBe($before);
});

it('fails, naming the file, when a temp file is left', function (): void {
    $path = TestCase::tempPath('left');

    expect(fn () => TestCase::assertNoTempFileLeft())
        ->toThrow(AssertionFailedError::class, basename($path))
        ->and(file_exists($path))->toBeFalse();
});
