<?php

declare(strict_types=1);

use Prism\Harness\Tools\CurrentModeTool;
use Tests\Fixtures\SwitchingStore;

require_once __DIR__.'/Support/AskedPayments.php';

// The short-lived state of a session is gone, and its mode is read from the
// lasting copy. "chat", the default, pays without asking, "strict" asks before
// each payment, "none" has no tool.

const KEPT_UNREADABLE = 'The stored mode of the session cannot be read.';
const KEPT_NOT_OFFERED = 'Tool call was not run because its tool is not offered';

beforeEach(function (): void {
    paySetUp($this);
    $chat = config('prism-harness.agent.modes.chat');
    config()->set('prism-harness.agent.modes', ['chat' => [...$chat, 'requires_approval' => []], 'strict' => $chat, 'free' => [...$chat, 'requires_approval' => []], 'none' => [...$chat, 'tools' => [], 'requires_approval' => []]]);
    $this->names = [];
});

/** The short-lived state is gone, or is there again without a mode. */
function keptLose(SwitchingStore $store, string $state = 'gone'): void
{
    $key = paySession()->key();
    $held = $store->get($key.':ephemeral');
    if (! is_array($held)) {
        throw new LogicException('There is no state to lose.');
    }
    if ($state === 'gone') {
        $store->forget($key.':ephemeral');

        return;
    }
    unset($held['mode']);
    $store->put($key.':ephemeral', $held);
}

/** The state of a switched session is gone, and its lasting copy holds `$text`. */
function keptDamage(SwitchingStore $store, string $text): void
{
    $store->damage(paySession()->key().':mode', $text);
    keptLose($store);
}

dataset('kept stores', ['database', 'redis']);
dataset('kept texts', ['cut off' => ['{"mode":"str'], 'null' => ['null'], 'a number' => ['7'], 'empty' => ['']]);

it('starts no turn when the lasting copy of the mode cannot be read', function (string $way, string $text, string $driver): void {
    $store = SwitchingStore::forTheApplication($driver);
    paySession()->usingMode('strict');
    paySession()->send('hello');
    keptDamage($store, $text);
    $this->names = ['ALICE'];

    expect(fn () => $way === 'send' ? paySession()->send('go') : iterator_to_array(paySession()->stream('go'), false))
        ->toThrow(RuntimeException::class, KEPT_UNREADABLE)
        ->and($this->paid)->toBe([])
        ->and($this->requests)->toHaveCount(1);
})->with(['send', 'stream'])->with('kept texts')->with('kept stores');

it('runs no approved call when the lasting copy of the mode cannot be read', function (string $way, string $text, string $driver): void {
    $store = SwitchingStore::forTheApplication($driver);
    paySession()->usingMode('strict');
    $this->names = ['ALICE'];
    [$alice] = payAsk();
    keptDamage($store, $text);
    $told = payAnswer($way, [[$alice, true]]);

    expect($told)->toBeInstanceOf(RuntimeException::class)
        ->and($told?->getMessage())->toBe(KEPT_UNREADABLE)
        ->and($this->paid)->toBe([])
        ->and($this->requests)->toHaveCount(1);
})->with(['decide()', 'streamDecision()'])->with('kept texts')->with('kept stores');

it('runs no further call of a reply when the lasting copy of the mode can no longer be read', function (string $way, string $text, string $driver): void {
    $store = SwitchingStore::forTheApplication($driver);
    $this->names = ['ALICE', 'BOB'];
    $this->during = static function () use ($store, $text): void {
        paySession()->usingMode('strict');
        keptDamage($store, $text);
    };
    if ($way === 'free') {
        paySession()->send('go');
    } else {
        paySession()->usingMode('strict');
        [$alice, $bob] = payAsk();
        expect(payAnswer($way, [[$alice, true], [$bob, true]]))->toBeNull();
    }

    expect($this->paid)->toBe(['ALICE'])
        ->and($this->requests)->toHaveCount(2)
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE', 'call_2' => KEPT_NOT_OFFERED]);
})->with(['free', 'decide()', 'streamDecision()'])->with('kept texts')->with('kept stores');

it('takes a new mode when the lasting copy of the old one cannot be read', function (string $text, string $driver): void {
    $store = SwitchingStore::forTheApplication($driver);
    paySession()->usingMode('strict');
    keptDamage($store, $text);
    paySession()->usingMode('strict');
    keptLose($store);
    $this->names = ['ALICE'];

    expect(paySession()->mode())->toBe('strict')
        ->and(payAsk())->toHaveCount(1)
        ->and($this->paid)->toBe([]);
})->with('kept texts')->with('kept stores');

it('takes the default mode when there is no lasting copy at all', function (string $driver): void {
    $store = SwitchingStore::forTheApplication($driver);
    paySession()->send('hello');
    keptLose($store);
    $this->names = ['ALICE'];
    paySession()->send('go');

    expect(paySession()->mode())->toBeNull()
        ->and($this->paid)->toBe(['ALICE']);
})->with('kept stores');

it('follows a switch made during the run when the short-lived state no longer holds it', function (string $call, ?string $to, string $told, string $state, string $driver): void {
    $store = SwitchingStore::forTheApplication($driver);
    $began = $call === 'free' ? 'free' : 'strict';
    paySession()->usingMode($began);
    $this->names = ['ALICE', 'BOB'];
    $this->during = static function () use ($store, $to, $state): void {
        if ($to !== null) {
            paySession()->usingMode($to);
        }
        keptLose($store, $state);
    };
    if ($call === 'free') {
        paySession()->send('go');
    } else {
        [$alice, $bob] = payAsk();
        expect(payAnswer($call, [[$alice, true], [$bob, true]]))->toBeNull();
    }

    expect($this->paid)->toBe($to === null ? ['ALICE', 'BOB'] : ['ALICE'])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE', 'call_2' => $told])
        ->and(paySession()->mode())->toBe($to ?? $began);
})->with([
    'a free call the new mode asks about' => ['free', 'strict', sprintf(CurrentModeTool::ASKS_NOW, 'pay')],
    'a free call the new mode does not offer' => ['free', 'none', KEPT_NOT_OFFERED],
    'an approved call the new mode does not offer' => ['decide()', 'none', KEPT_NOT_OFFERED],
    'an approved call the new mode does not offer, streamed' => ['streamDecision()', 'none', KEPT_NOT_OFFERED],
    'a free call, no switch' => ['free', null, 'PAID BOB'],
    'an approved call, no switch' => ['decide()', null, 'PAID BOB'],
])->with(['gone', 'without a mode'])->with('kept stores');
