<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Prism\Harness\PrismHarness;
use Prism\Harness\Tools\AuthorizedTool;
use Prism\Harness\Tools\GuardedTool;
use Prism\Harness\Tools\ToolAuthorizer;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolError;
use Tests\Fixtures\Participant;

// The call-time authorization guard decides whether a call runs, and nothing
// else: an allowed call returns, fails and reads its arguments exactly as the
// tool does unguarded, and a refused call never reaches the tool.

final class ExtraMethodTool extends Tool
{
    public function extra(): string
    {
        return 'extra';
    }
}

// Its own handle() and a public method of its own: neither guard can be put
// in front of its calls.
final class OwnHandleTool extends Tool
{
    public static int $ran = 0;

    public function extra(): string
    {
        return 'extra';
    }

    public function handle(...$args): string
    {
        self::$ran++;

        return 'ran';
    }
}

// Public methods of their own, and an override of how the handler is found or
// set: the clone guard's handler might never be asked.
final class OwnResolverTool extends Tool
{
    public static int $ran = 0;

    public function extra(): string
    {
        return 'extra';
    }

    protected function resolveHandler(): callable
    {
        return function (string $query): string {
            self::$ran++;

            return 'ran';
        };
    }
}

final class OwnUsingTool extends Tool
{
    public static int $ran = 0;

    public function extra(): string
    {
        return 'extra';
    }

    public function using(Closure|callable $fn): self
    {
        return $this;
    }
}

final class ReportedUsingTool extends Tool
{
    public function extra(): string
    {
        return 'extra';
    }

    public function using(Closure|callable $fn): self
    {
        return $this;
    }
}

// Public methods of its own and no override of a Tool method, but a clone
// keeps its handler where using() cannot reach it: the property is unset, so
// Tool's own assignment goes to __set() and its own read to __get().
final class MagicHandlerTool extends Tool
{
    public static int $ran = 0;

    /** @var callable|null */
    private $keep;

    public function __construct()
    {
        $this->using(function (string $query): string {
            self::$ran++;

            return 'ran';
        });
    }

    public function extra(): string
    {
        return 'extra';
    }

    public function __clone()
    {
        $this->keep = $this->fn;
        unset($this->fn);
    }

    public function __set(string $name, mixed $value): void {}

    public function __get(string $name): mixed
    {
        return $name === 'fn' ? $this->keep : null;
    }
}

// The same shape, but finding its handler throws.
final class ThrowingHandlerTool extends Tool
{
    public static int $ran = 0;

    public function extra(): string
    {
        return 'extra';
    }

    public function __clone()
    {
        unset($this->fn);
    }

    public function __set(string $name, mixed $value): void {}

    public function __get(string $name): mixed
    {
        throw new RuntimeException('handler lookup detail');
    }
}

final class ReportedThrowingTool extends Tool
{
    public function extra(): string
    {
        return 'extra';
    }

    public function __clone()
    {
        unset($this->fn);
    }

    public function __set(string $name, mixed $value): void {}

    public function __get(string $name): mixed
    {
        throw new RuntimeException('handler lookup detail');
    }
}

final class InvokableGuardTool extends Tool
{
    public static int $ran = 0;

    public function __construct()
    {
        $this->as('inv')->for('Invokable.')->withStringParameter('query', 'Q');
    }

    public function __invoke(string $query): string
    {
        self::$ran++;

        return 'ran';
    }
}

function guardOutcome(Tool $tool, array $args): mixed
{
    try {
        $out = $tool->handle(...$args);

        return $out instanceof ToolError ? ['ToolError', $out->message] : $out;
    } catch (Throwable $e) {
        return [$e::class, $e->getMessage()];
    }
}

function guarded(Tool $tool, bool $allow): Tool
{
    config()->set('prism-harness.agent.authorize_tools', true);
    Gate::define(ToolAuthorizer::ABILITY, fn (): bool => true);
    Gate::define(ToolAuthorizer::CALL_ABILITY, fn (): bool => $allow);
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');

    return AuthorizedTool::wrap($tool, $session, new ToolAuthorizer(app(GateContract::class), true));
}

it('returns, fails and reads its arguments as the tool does when the call is allowed', function (Closure $make, array $args): void {
    $wrapped = guarded($make(), true);

    expect($wrapped)->toBeInstanceOf(GuardedTool::class)
        ->and(guardOutcome($wrapped, $args))->toEqual(guardOutcome($make(), $args))
        ->and([$wrapped->name(), $wrapped->parametersAsArray(), $wrapped->namesParameter('input')])
        ->toBe([$make()->name(), $make()->parametersAsArray(), $make()->namesParameter('input')]);
})->with([
    'custom failure handler' => [fn () => (new Tool)->as('search')->for('S')->withStringParameter('query', 'Q')
        ->failed(fn (Throwable $e): string => 'handled '.$e->getMessage())->using(function (string $query): string {
            throw new RuntimeException('boom');
        }), ['query' => 'a']],
    'default failure handling' => [fn () => (new Tool)->as('search')->for('S')->withStringParameter('query', 'Q')->using(function (string $query): string {
        throw new RuntimeException('boom');
    }), ['query' => 'a']],
    'without error handling' => [fn () => (new Tool)->as('search')->for('S')->withStringParameter('query', 'Q')->withoutErrorHandling()->using(function (string $query): string {
        throw new LogicException('raw');
    }), ['query' => 'a']],
    'JSON string for a string-typed object parameter' => [fn () => (new Tool)->as('search')->for('S')
        ->withParameter(new ObjectSchema('filter', 'F', [new StringSchema('k', 'K')]))
        ->using(fn (string $filter): string => 'got '.$filter), ['filter' => '{"k":"v"}']],
]);

it('gives the failure of a class with a method of its own as the tool does, once', function (Closure $build, array $args, int $reports): void {
    $plain = guardOutcome($build(new ExtraMethodTool), $args);
    Exceptions::fake();
    $wrapped = guarded($build(new ExtraMethodTool), true);

    expect($wrapped)->toBeInstanceOf(ExtraMethodTool::class)
        ->and(guardOutcome($wrapped, $args))->toBe($plain);
    Exceptions::assertReportedCount($reports);
})->with([
    'its handler throws' => [fn (Tool $tool): Tool => $tool->as('search')->for('S')->withStringParameter('query', 'Q')
        ->using(fn (string $query): string => throw new RuntimeException('boom')), ['query' => 'a'], 1],
    'an argument is missing' => [fn (Tool $tool): Tool => $tool->as('search')->for('S')->withStringParameter('query', 'Q')
        ->using(fn (string $query): string => 'ran'), [], 0],
    'an argument has no such name' => [fn (Tool $tool): Tool => $tool->as('search')->for('S')->withStringParameter('query', 'Q')
        ->using(fn (string $query): string => 'ran'), ['query' => 'a', 'other' => 'b'], 0],
    'its own words for a failure' => [fn (Tool $tool): Tool => $tool->as('search')->for('S')->withStringParameter('query', 'Q')
        ->failed(fn (Throwable $e): string => 'handled '.$e->getMessage())->using(fn (string $query): string => throw new RuntimeException('boom')), ['query' => 'a'], 0],
    'its failure handler fails' => [fn (Tool $tool): Tool => $tool->as('search')->for('S')->withStringParameter('query', 'Q')
        ->failed(fn (Throwable $e): string => throw new LogicException('twice'))->using(fn (string $query): string => throw new RuntimeException('boom')), ['query' => 'a'], 0],
    'without error handling' => [fn (Tool $tool): Tool => $tool->as('search')->for('S')->withStringParameter('query', 'Q')
        ->withoutErrorHandling()->using(fn (string $query): string => throw new LogicException('raw')), ['query' => 'a'], 0],
]);

it('does not offer a tool no guard can be put in front of', function (): void {
    OwnHandleTool::$ran = 0;
    $tool = (new OwnHandleTool)->as('own')->for('Own.')->withStringParameter('query', 'Q');
    config()->set('prism-harness.agent.authorize_tools', true);
    Gate::define(ToolAuthorizer::ABILITY, fn (): bool => true);
    Gate::define(ToolAuthorizer::CALL_ABILITY, fn (): bool => false);
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    $authorizer = new ToolAuthorizer(app(GateContract::class), true);
    $plain = (new Tool)->as('plain')->for('Plain.')->using(fn (): string => 'p');

    $offered = $authorizer->allowed($session, [$tool, $plain]);

    expect(AuthorizedTool::wrap($tool, $session, $authorizer))->toBeNull()
        ->and(array_map(fn (Tool $t): string => $t->name(), $offered))->toBe(['plain'])
        ->and(OwnHandleTool::$ran)->toBe(0);
});

it('does not offer a tool whose class could keep the guard from being asked', function (Closure $make, string $class): void {
    $class::$ran = 0;
    config()->set('prism-harness.agent.authorize_tools', true);
    Gate::define(ToolAuthorizer::ABILITY, fn (): bool => true);
    Gate::define(ToolAuthorizer::CALL_ABILITY, fn (): bool => false);
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    $authorizer = new ToolAuthorizer(app(GateContract::class), true);
    $tool = $make();

    expect(AuthorizedTool::wrap($tool, $session, $authorizer))->toBeNull()
        ->and($authorizer->allowed($session, [$tool]))->toBe([])
        ->and($class::$ran)->toBe(0);
})->with([
    'overrides how the handler is found' => [fn () => (new OwnResolverTool)->as('own')->for('Own.')->withStringParameter('query', 'Q'), OwnResolverTool::class],
    'overrides using()' => [fn () => (new OwnUsingTool)->as('own')->for('Own.')->withStringParameter('query', 'Q'), OwnUsingTool::class],
    'keeps its handler out of using()\'s reach' => [fn () => (new MagicHandlerTool)->as('own')->for('Own.')->withStringParameter('query', 'Q'), MagicHandlerTool::class],
    'throws while its handler is found' => [fn () => (new ThrowingHandlerTool)->as('own')->for('Own.')->withStringParameter('query', 'Q'), ThrowingHandlerTool::class],
]);

it('reports a tool whose handler could not be checked without the exception it threw', function (): void {
    Exceptions::fake();
    config()->set('prism-harness.agent.authorize_tools', true);
    Gate::define(ToolAuthorizer::ABILITY, fn (): bool => true);
    Gate::define(ToolAuthorizer::CALL_ABILITY, fn (): bool => true);
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    $authorizer = new ToolAuthorizer(app(GateContract::class), true);

    expect($authorizer->allowed($session, [(new ReportedThrowingTool)->as('own')->for('Own.')]))->toBe([]);
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (LogicException $e): bool => ! str_contains($e->getMessage(), 'handler lookup detail')
        && $e->getPrevious() === null);
});

it('reports a tool it does not offer once, with its name quoted', function (): void {
    Exceptions::fake();
    config()->set('prism-harness.agent.authorize_tools', true);
    Gate::define(ToolAuthorizer::ABILITY, fn (): bool => true);
    Gate::define(ToolAuthorizer::CALL_ABILITY, fn (): bool => true);
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    $authorizer = new ToolAuthorizer(app(GateContract::class), true);
    $tool = (new ReportedUsingTool)->as("own\nforged line")->for('Own.');

    $authorizer->allowed($session, [$tool]);
    $authorizer->allowed($session, [$tool]);

    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (LogicException $e): bool => ! str_contains($e->getMessage(), "\n")
        && str_contains($e->getMessage(), 'own'.chr(92).'nforged line'));
});

it('does not reach the raw handler of a guarded tool through __invoke', function (): void {
    InvokableGuardTool::$ran = 0;
    $wrapped = guarded(new InvokableGuardTool, false);

    expect($wrapped)->toBeInstanceOf(GuardedTool::class)
        ->and(fn () => $wrapped->__invoke('a'))->toThrow(Error::class, 'undefined method')
        ->and(json_decode((string) $wrapped->handle(query: 'a'), true)['allowed'])->toBeFalse()
        ->and(InvokableGuardTool::$ran)->toBe(0);
});

it('never lets a refused call reach the tool', function (Closure $make): void {
    $ran = 0;
    $tool = $make()->using(function (string $query) use (&$ran): string {
        $ran++;

        return 'ran';
    });
    $wrapped = guarded($tool, false);

    expect(json_decode((string) $wrapped->handle(query: 'a'), true)['allowed'])->toBeFalse()
        ->and($ran)->toBe(0);
})->with([
    'a plain tool' => [fn () => (new Tool)->as('search')->for('S')->withStringParameter('query', 'Q')],
    'a tool the guard cannot stand in for' => [fn () => (new ExtraMethodTool)->as('search')->for('S')->withStringParameter('query', 'Q')],
]);
