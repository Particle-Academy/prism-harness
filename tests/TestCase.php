<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;
use Prism\Harness\PrismHarnessServiceProvider;
use Prism\Prism\PrismServiceProvider;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    /** Where every proxy variable points in a test: a closed local port. */
    public const BLOCKED_PROXY = 'http://127.0.0.1:1';

    /**
     * NO TEST REACHES THE NETWORK. Every request through Laravel's HTTP
     * client must match a fake (the provider handlers all use it), and any
     * client that bypasses it, a raw Guzzle client or curl, is sent to a
     * closed local proxy and fails to connect. A test file that forgets its
     * own guard fails instead of calling a real provider.
     */
    protected function setUp(): void
    {
        self::blockRealTransfers();

        parent::setUp();

        Http::preventStrayRequests();
    }

    /** This test's own temp directory, created on first use; null until then. */
    private static ?string $tempDir = null;

    /**
     * NO TEMP FILE SURVIVES A TEST. Every temp file a test makes comes from
     * {@see self::tempPath()}, which puts it in a directory owned by that one
     * test. When the test ends, anything still in it is deleted and the test
     * fails, naming what was left. A test that cleans up only when it passes
     * fails here the first time it fails anywhere else.
     */
    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            self::assertNoTempFileLeft();
        }
    }

    /**
     * Fail when this test left a temp file, naming it; delete the directory
     * either way. Counts no assertion when nothing was left, so a test that
     * asserts nothing is still reported as risky.
     */
    public static function assertNoTempFileLeft(): void
    {
        $left = self::sweepTempDir();
        if ($left !== []) {
            self::fail('A temp file survived the test that made it: '.implode(', ', $left).'.');
        }
    }

    /**
     * Delete this test's temp directory and everything in it, and return the
     * names of the files that were still there.
     *
     * @return list<string>
     */
    public static function sweepTempDir(): array
    {
        $dir = self::$tempDir;
        self::$tempDir = null;

        if ($dir === null) {
            return [];
        }

        $left = array_values(array_diff(scandir($dir) ?: [], ['.', '..']));

        foreach ($left as $name) {
            @unlink($dir.DIRECTORY_SEPARATOR.$name);
        }
        @rmdir($dir);

        return $left;
    }

    /**
     * A new, empty file in this test's temp directory. A suffix is added by
     * renaming the file tempnam() made, so no file without it is left behind.
     */
    public static function tempPath(string $prefix, string $suffix = ''): string
    {
        if (self::$tempDir === null) {
            $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'prism-harness-test-'.getmypid().'-'.bin2hex(random_bytes(6));

            if (! mkdir($dir, 0700)) {
                throw new \RuntimeException("Could not create the test temp directory {$dir}.");
            }
            self::$tempDir = $dir;
        }

        $path = tempnam(self::$tempDir, $prefix);

        if ($path === false) {
            throw new \RuntimeException('tempnam() could not create a file in '.self::$tempDir.'.');
        }

        if ($suffix === '') {
            return $path;
        }

        if (! rename($path, $path.$suffix)) {
            @unlink($path);

            throw new \RuntimeException("Could not rename {$path} to add {$suffix}.");
        }

        return $path.$suffix;
    }

    /** Point every proxy variable at {@see self::BLOCKED_PROXY}, with no exemptions. */
    public static function blockRealTransfers(): void
    {
        foreach (['HTTP_PROXY', 'HTTPS_PROXY', 'ALL_PROXY', 'http_proxy', 'https_proxy', 'all_proxy'] as $name) {
            putenv($name.'='.self::BLOCKED_PROXY);
            $_SERVER[$name] = $_ENV[$name] = self::BLOCKED_PROXY;
        }
        foreach (['NO_PROXY', 'no_proxy'] as $name) {
            putenv($name.'=');
            unset($_SERVER[$name], $_ENV[$name]);
        }
    }

    /**
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            PrismServiceProvider::class,
            PrismHarnessServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            // SQLite ignores foreign keys unless asked. Laravel's own sqlite
            // config turns them on, so leaving them off here would test a
            // database no real app runs — and would quietly pass a schema
            // whose cascade never fires.
            'foreign_key_constraints' => true,
        ]);

        // Both slots on the database driver: there is no Redis in CI, and the
        // database store is the one that must work everywhere anyway. Tests
        // that care about Redis specifically construct that store directly.
        $app['config']->set('prism-harness.stores', [
            'ephemeral' => 'database',
            'durable' => 'database',
        ]);
    }

    /**
     * A stand-in for the host application's User model — the harness must work
     * against whatever the app calls its participant, not a type it ships.
     */
    protected function defineDatabaseMigrations(): void
    {
        Schema::create('participants', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
        });

        // Two stand-ins for a CONSUMER'S OWN task table. The package ships no
        // task model, no schema and no migration, so these live here rather
        // than in database/migrations — and they are deliberately different
        // shapes: `chores` uses the conventional column names, `errands` uses
        // none of them and relies on the trait's per-method overrides.
        Schema::create('chores', function (Blueprint $table): void {
            $table->id();
            $table->string('instruction');
            $table->string('state')->default('todo');
            $table->string('claimed_by')->nullable();
            $table->timestamp('claimed_until')->nullable();
            $table->timestamps();
        });

        Schema::create('errands', function (Blueprint $table): void {
            $table->string('ref')->primary();
            $table->string('body');
            $table->string('status')->default('todo');
            $table->string('holder')->nullable();
            // An integer column rather than a timestamp, because both shapes
            // turn up in real applications and the trait has to read both.
            $table->integer('lease_ends_at')->nullable();
            $table->timestamps();
        });
    }
}
