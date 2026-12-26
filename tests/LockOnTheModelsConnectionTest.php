<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Prism\Harness\Models\Thread;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;

require_once __DIR__.'/Support/AskedPayments.php';

// The row of a conversation is locked while its rows are read and written.
// The lock lasts as long as the transaction around it, so both must be on the
// connection the conversation is stored on. SQLite takes no row lock; what is
// checked is where the transaction is open when the row is asked for.

beforeEach(function (): void {
    paySetUp($this);
    $this->names = ['ALICE'];
    payAsk();
    config()->set('database.connections.second', config('database.connections.testing'));
    $this->artisan('migrate', ['--database' => 'second'])->run();
    foreach (['harness_threads', 'harness_thread_messages'] as $table) {
        DB::connection('second')->table($table)->insert(DB::table($table)->get()->map(static fn (object $row): array => (array) $row)->all());
    }
});

it('locks the conversation inside a transaction on the connection it is stored on', function (string $model, string $write): void {
    $id = paySession()->thread()->getKey();
    $thread = match ($model) {
        'the default connection' => Thread::query()->findOrFail($id),
        'a model read on another connection' => Thread::on('second')->findOrFail($id),
        'a class with a connection of its own' => (new class extends Thread
        {
            protected $connection = 'second';
        })->newQuery()->findOrFail($id),
    };
    $on = $model === 'the default connection' ? 'testing' : 'second';
    $before = DB::connection($on)->transactionLevel();
    $began = null;
    $locks = [];
    Event::listen(TransactionBeginning::class, function (TransactionBeginning $event) use (&$began): void {
        $began = $event->connectionName;
    });
    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$began, &$locks): void {
        if ($began !== null && str_contains($query->sql, 'from "harness_threads"')) {
            $locks[] = ['transaction' => $began, 'row' => $query->connectionName, 'open' => $query->connection->transactionLevel()];
        }
        $began = null;
    });
    $rows = DB::connection($on)->table('harness_thread_messages')->count();

    $written = payWhileHeld(fn (): mixed => match ($write) {
        'a message' => $thread->record([new UserMessage('next')]) instanceof Thread,
        'the start of a call' => $thread->recordStarted('run_2', $thread->pausedStepPosition(), new ToolCall('fc_1', 'pay', ['to' => 'ALICE'], 'call_1')),
        'a decision' => $thread->deciding(static fn (): bool => true),
    });

    expect($written)->toBeTrue()
        ->and($locks)->not->toBe([])
        ->and(array_unique($locks, SORT_REGULAR))->toBe([['transaction' => $on, 'row' => $on, 'open' => $before + 1]])
        ->and(DB::connection($on)->table('harness_thread_messages')->count() > $rows)->toBe($write !== 'a decision');
})->with(['the default connection', 'a model read on another connection', 'a class with a connection of its own'])
    ->with(['a message', 'the start of a call', 'a decision']);
