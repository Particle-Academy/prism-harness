<?php

declare(strict_types=1);

use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Sessions\SessionStoreManager;
use Tests\Fixtures\OneLockStore;

require_once __DIR__.'/Support/AskedPayments.php';

// A turn takes a second lock inside the lock of its session. A store needs a
// lock for each key; with one for all keys no turn starts.

beforeEach(fn () => paySetUp($this));

it('starts no turn with a store that has one lock for all keys', function (): void {
    $store = OneLockStore::forTheApplication();

    expect(fn () => paySession()->send('go'))->toThrow(SessionLocked::class)
        ->and($store->refused)->toBe([paySession()->key().':mode'])
        ->and($this->requests)->toBe([])
        ->and($this->paid)->toBe([]);
});

it('runs a turn and its approved call with a lock for each key', function (): void {
    $store = OneLockStore::forTheApplication(separate: true);
    $this->names = ['ALICE'];
    [$alice] = payAsk();

    expect(payAnswer('decide()', [[$alice, true]]))->toBeNull()
        ->and($this->paid)->toBe(['ALICE'])
        ->and($this->requests)->toHaveCount(2)
        ->and($store->refused)->toBe([]);
});

it('keeps an approval given with such a store, and runs its call when the store has a lock for each key', function (): void {
    $this->names = ['ALICE'];
    [$alice] = payAsk();
    OneLockStore::forTheApplication();

    expect(payAnswer('decide()', [[$alice, true]]))->toBeInstanceOf(SessionLocked::class)
        ->and($this->paid)->toBe([])
        ->and($this->requests)->toHaveCount(1)
        ->and(payStored())->toBe([[$alice, true]]);

    app()->forgetInstance(SessionStoreManager::class);
    OneLockStore::forTheApplication(separate: true);
    paySession()->send('');

    expect($this->paid)->toBe(['ALICE'])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE']);

    paySession()->send('next');

    expect($this->paid)->toBe(['ALICE'])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE']);
});
