<?php

declare(strict_types=1);

namespace Prism\Harness;

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Support\ServiceProvider;
use Prism\Harness\Console\HarnessDoctorCommand;
use Prism\Harness\Console\PlansReapCommand;
use Prism\Harness\Console\RunsReapCommand;
use Prism\Harness\Console\WorkersBeatCommand;
use Prism\Harness\Context\DiscardEvicted;
use Prism\Harness\Context\KeepRecentTurns;
use Prism\Harness\Context\MemoryHooks;
use Prism\Harness\Context\NoCompaction;
use Prism\Harness\Context\SummarisingCompaction;
use Prism\Harness\Context\ToolPairGuard;
use Prism\Harness\Contracts\CallCostObserver;
use Prism\Harness\Contracts\CompactionStrategy;
use Prism\Harness\Contracts\ContextRecall;
use Prism\Harness\Contracts\EvictionSink;
use Prism\Harness\Contracts\SummaryBudget;
use Prism\Harness\Contracts\WorkflowLedgerStore;
use Prism\Harness\Fallback\FallbackTimer;
use Prism\Harness\Fallback\LimitWindows;
use Prism\Harness\Fallback\SleepingTimer;
use Prism\Harness\Flow\WorkflowBudgets;
use Prism\Harness\Math\DoMathManager;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\Participants\ParticipantAdapters;
use Prism\Harness\Plans\PlanContextProvider;
use Prism\Harness\Plans\Plans;
use Prism\Harness\Runs\Clock;
use Prism\Harness\Runs\ProcessIdentity;
use Prism\Harness\Runs\ProcRunProbe;
use Prism\Harness\Runs\RunOwners;
use Prism\Harness\Runs\RunProbe;
use Prism\Harness\Runs\RunReaper;
use Prism\Harness\Runs\StoreWorkerRegistry;
use Prism\Harness\Runs\SystemClock;
use Prism\Harness\Runs\WorkerRegistry;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Sessions\SessionStoreManager;
use Prism\Harness\Skills\SkillRegistry;
use Prism\Harness\Stores\DatabaseWorkflowLedgerStore;
use Prism\Harness\Stores\MemoryWorkflowLedgerStore;
use Prism\Harness\Subagents\RunTrees;
use Prism\Harness\Subagents\SubagentRunner;
use Prism\Harness\Tools\ContextRecallTool;
use Prism\Harness\Tools\DoMathTool;
use Prism\Harness\Tools\PendingTools;
use Prism\Harness\Tools\ToolAuthorizer;
use Prism\Harness\Tools\ToolPolicySlot;
use Prism\Harness\Tools\ToolRegistry;
use RuntimeException;

class PrismHarnessServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // The config key matches the package name, as every other Prism
        // satellite's does. This CHANGED in the release that added subagents:
        // `config/harness.php` and the `harness.*` key are gone, not aliased.
        // An alias would have let an application keep a stale published config
        // that silently stopped being read — the failure this package refuses
        // everywhere else. Gate ABILITY names are unchanged: `harness.tool` is
        // an identifier in a different namespace, and moving it would break
        // policies already written against it.
        $this->mergeConfigFrom(__DIR__.'/../config/prism-harness.php', 'prism-harness');

        // Compaction, and the two halves of it that must be chosen together.
        //
        // Both default to doing nothing, so installing this version changes no
        // behaviour: the harness replays the whole conversation exactly as it
        // always has until an application says otherwise. A package that began
        // silently dropping turns on upgrade would be changing what the model
        // answers with no line in anyone's diff.
        //
        // `singleton` rather than `bind` because a strategy holds config, not
        // per-request state, and rebuilding it for every thread on a long
        // conversation is work for nothing.
        $this->app->singleton(CompactionStrategy::class, function ($app): CompactionStrategy {
            $context = config('prism-harness.context', []);
            $keep = is_array($context) ? ($context['keep_recent'] ?? null) : null;

            // A MODEL NAME turns summarising on, and it wins over `keep_recent`
            // because naming a model is the more specific request. Both are
            // absent by default, which is `NoCompaction`.
            //
            // A value turns each on. There is no separate `enabled` flag,
            // because two settings that can disagree are two settings somebody
            // will set inconsistently and then debug.
            $model = is_array($context) ? ($context['summarise_with'] ?? null) : null;

            if (is_string($model) && $model !== '') {
                return new SummarisingCompaction(
                    model: $model,
                    keep: is_numeric($keep) && (int) $keep > 0 ? (int) $keep : 20,
                    summaryWords: (int) (config('prism-harness.context.summary_words') ?? 200),
                    // RESOLVED ONLY IF THE APPLICATION BOUND ONE, so that binding
                    // a SummaryBudget is how you change enforcement and nothing
                    // else has to be touched. Left unbound, the strategy picks
                    // its own default -- asking the container for one
                    // unconditionally would build a RetryOnce here and make the
                    // constructor default unreachable, which is the kind of
                    // duplicated default that drifts.
                    budget: $app->bound(SummaryBudget::class) ? $app->make(SummaryBudget::class) : null,
                );
            }

            return is_numeric($keep) && (int) $keep > 0
                ? new KeepRecentTurns((int) $keep)
                : new NoCompaction;
        });

        $this->app->singleton(EvictionSink::class, fn ($app): EvictionSink => new DiscardEvicted);

        // Empty by default: no context is added and no turn is observed until an
        // application registers a provider or observer (long-term memory, say).
        //
        // One exception, which adds nothing either until it is turned on: the
        // agent plan context (G-360). It is registered always and checks
        // `plans.enabled` and the mode's flag on every call, so config set
        // after boot is read correctly; off, it returns ''.
        $this->app->singleton(MemoryHooks::class, fn ($app): MemoryHooks => (new MemoryHooks)
            ->provide(new PlanContextProvider($app->make(Plans::class))));
        $this->app->singleton(Plans::class, fn ($app): Plans => new Plans);
        $this->app->singleton(RunTrees::class, fn (): RunTrees => new RunTrees);
        // G-391.6: what this process has read about provider limit windows,
        // and the one place a failed step waits before its next attempt.
        $this->app->singleton(LimitWindows::class, fn (): LimitWindows => new LimitWindows);
        // SCOPED: a new request or job starts with no run attached and no
        // marks (G-391.6 review), whatever an earlier unit of work left.
        $this->app->scoped(PendingTools::class, fn (): PendingTools => new PendingTools);
        $this->app->singletonIf(FallbackTimer::class, fn (): FallbackTimer => new SleepingTimer);
        // The run reaper (G-391.5). Every part is injectable: a host binds its
        // own Clock, RunProbe or WorkerRegistry (a supervisor that knows its
        // workers, say) and the reaper uses it.
        $this->app->singleton(Clock::class, fn (): Clock => new SystemClock);
        $this->app->singleton(RunProbe::class, fn (): RunProbe => new ProcRunProbe);
        $this->app->singleton(WorkerRegistry::class, fn ($app): WorkerRegistry => new StoreWorkerRegistry(
            $app->make(SessionStoreManager::class)->durable(), self::reaperInt($app, 'host_beat_ttl', 90)));
        $this->app->singleton(RunOwners::class, fn ($app): RunOwners => new RunOwners(
            $app->make(Clock::class), self::reaperString($app, 'installation_id'), self::reaperString($app, 'worker_id')));
        $this->app->bind(RunReaper::class, fn ($app): RunReaper => new RunReaper(
            $app->make(SessionStoreManager::class)->ephemeral(),
            $app->make(SessionStoreManager::class)->durable(),
            $app->make(Clock::class), $app->make(RunProbe::class), $app->make(WorkerRegistry::class),
            self::reaperString($app, 'installation_id'), ProcessIdentity::hostName(),
            self::reaperInt($app, 'skew_margin', 30),
            is_int($app['config']->get('prism-harness.ephemeral_ttl')) ? $app['config']->get('prism-harness.ephemeral_ttl') : null,
        ));

        $this->app->singleton(ToolPairGuard::class, fn ($app): ToolPairGuard => new ToolPairGuard);

        $this->app->singleton(DoMathManager::class, function ($app): DoMathManager {
            return new DoMathManager($app['config']->get('prism-harness', []),
                $app->bound(DoMathManager::ENGINE_FACTORY) ? $app->make(DoMathManager::ENGINE_FACTORY) : null);
        });

        $this->app->singleton(SessionStoreManager::class, fn ($app): SessionStoreManager => new SessionStoreManager(
            container: $app,
            config: $app['config']->get('prism-harness', []),
        ));

        $this->app->singleton(SkillRegistry::class, fn ($app): SkillRegistry => new SkillRegistry(
            __DIR__.'/../resources/skills',
        ));
        $this->app->singleton(ToolRegistry::class, function ($app): ToolRegistry {
            $tools = new ToolRegistry(refuseDuplicates: (bool) $app['config']->get('prism-harness.registry.refuse_duplicates', false));
            $tools->register($app->make(SkillRegistry::class)->readerTool());
            foreach ($app->make(DoMathManager::class)->configuredAgents() as $agent) {
                $tools->forAgent($agent)->registerFactory('doMath',
                    fn (Session $session) => (new DoMathTool($app->make(DoMathManager::class)->forAgent($agent)))->tool(),
                    owner: 'harness');
            }

            return $tools;
        });
        $this->app->singleton(ModeRegistry::class, fn ($app): ModeRegistry => new ModeRegistry(
            [...$app['config']->get('prism-harness.agent', []), 'agents' => $app['config']->get('prism-harness.agents', [])],
            refuseDuplicates: (bool) $app['config']->get('prism-harness.registry.refuse_duplicates', false),
        ));
        $this->app->singleton(ToolAuthorizer::class, fn ($app): ToolAuthorizer => new ToolAuthorizer(
            $app->make(Gate::class),
            (bool) $app['config']->get('prism-harness.agent.authorize_tools', false),
            $app['config']->get('prism-harness.agents', []),
        ));
        // SCOPED, not a singleton: Laravel empties it when Octane starts a new
        // request and when a queue worker starts a new job, so a tool policy a
        // host sets for one request never applies to the next (G-326).
        $this->app->scoped(ToolPolicySlot::class, fn (): ToolPolicySlot => new ToolPolicySlot);
        $this->app->singleton(AgentRuntime::class, fn ($app): AgentRuntime => new AgentRuntime(
            $app->make(ModeRegistry::class),
            $app->make(ToolRegistry::class),
            $app->make(ToolAuthorizer::class),
            $app->make(SkillRegistry::class),
            $app['config']->get('prism-harness.agent', []),
            // Deferred: SubagentRunner needs PrismHarness, which needs this
            // runtime. Resolved at call time, by which point both exist.
            fn (): SubagentRunner => $app->make(SubagentRunner::class),
            $app['config']->get('prism-harness.pricing', []),
            function () use ($app): ?CallCostObserver {
                $class = $app['config']->get('prism-harness.cost_observer');
                if ($class === null) {
                    return null;
                }
                if (! is_string($class) || $class === '') {
                    throw new \InvalidArgumentException('cost_observer must name a CallCostObserver class.');
                }
                $observer = $app->make($class);
                if (! $observer instanceof CallCostObserver) {
                    throw new \InvalidArgumentException('cost_observer must implement CallCostObserver.');
                }

                return $observer;
            },
            agents: $app['config']->get('prism-harness.agents', []),
        ));

        // G-348: one budget per workflow run. The memory store lives as long
        // as the process; the database store is shared by every worker.
        $this->app->singleton(MemoryWorkflowLedgerStore::class);
        $this->app->bind(WorkflowLedgerStore::class, function ($app): WorkflowLedgerStore {
            $store = $app['config']->get('prism-harness.workflow.store', 'database');

            return match ($store) {
                'database' => new DatabaseWorkflowLedgerStore($app['db']->connection()),
                'memory' => $app->make(MemoryWorkflowLedgerStore::class),
                default => throw new RuntimeException('prism-harness.workflow.store must be "database" or "memory".'),
            };
        });
        $this->app->bind(WorkflowBudgets::class, fn ($app): WorkflowBudgets => new WorkflowBudgets(
            $app->make(WorkflowLedgerStore::class),
            (array) $app['config']->get('prism-harness.workflow', []),
            (array) $app['config']->get('prism-harness.agent', []),
        ));

        $this->app->singleton(SubagentRunner::class, fn ($app): SubagentRunner => new SubagentRunner(
            $app->make(PrismHarness::class),
            $app->make(AgentRuntime::class),
        ));

        // The harness is a singleton; the sessions it hands out are not. Each
        // call rebuilds one from the store, because a session held across
        // requests goes stale the moment another worker touches it.
        $this->app->singleton(ParticipantAdapters::class, fn (): ParticipantAdapters => new ParticipantAdapters);
        $this->app->singleton(PrismHarness::class, fn ($app): PrismHarness => new PrismHarness(
            stores: $app->make(SessionStoreManager::class),
            runtime: $app->make(AgentRuntime::class),
            config: $app['config']->get('prism-harness', []),
            participants: $app->make(ParticipantAdapters::class),
        ));
    }

    public function boot(): void
    {
        // Opted-in host policies fail at boot (including SDK hard ceilings),
        // before an agent can invoke a tool with a broken engine configuration.
        $math = $this->app->make(DoMathManager::class);
        foreach ($math->configuredAgents() as $agent) {
            $math->forAgent($agent);
        }

        // Offered ONLY when something can answer it — decided PER SESSION,
        // not once at boot.
        //
        // A provider rather than a factory guarded by `bound()` at boot time.
        // The guarded version looked equivalent and was not: it evaluated the
        // binding while the framework was still booting, so an application (or
        // a probe) that binds a ContextRecall later got no tool and no
        // explanation. A provider closure runs when tools are resolved for a
        // session, which is the moment the answer is actually knowable, and it
        // can legitimately yield nothing.
        //
        // The condition itself is not tidiness. A recall tool with nothing
        // behind it answers everything with "nothing found", and an agent reads
        // that as THE DETAIL DOES NOT EXIST rather than as I CANNOT CHECK -- a
        // stronger and more wrong conclusion than not having the tool. An
        // absent capability is honest; one that silently always fails is not.
        $this->app->make(ToolRegistry::class)->registerProvider(
            function (Session $session): iterable {
                if (! $this->app->bound(ContextRecall::class)) {
                    return;
                }

                yield (new ContextRecallTool(
                    $this->app->make(ContextRecall::class),
                    (int) (config('prism-harness.context.recall_budget') ?? 1000),
                ))->forSession($session);
            },
            names: [ContextRecallTool::NAME],
        );

        // A config published under the OLD name is refused rather than ignored.
        //
        // This is the whole reason the rename is safe to make. Without it, an
        // application that had published `config/harness.php` would keep that
        // file, keep editing it, and quietly run on package defaults — every
        // mode, every approval gate and every budget it had configured silently
        // not applied, with nothing anywhere reporting a problem. That is worse
        // than a break, because a break is visible.
        if (file_exists(config_path('harness.php')) && ! file_exists(config_path('prism-harness.php'))) {
            throw new RuntimeException(
                'Found a published [config/harness.php], which this version no longer reads. The config key '
                .'now matches the package name, as every other Prism satellite does. Rename the file to '
                ."[config/prism-harness.php] — its contents are unchanged — or delete it to fall back to the \n"
                .'package defaults. Gate ability names (`harness.tool`, `harness.tool.call`) are NOT affected '
                .'and should stay as they are.'
            );
        }

        // Loaded rather than only publishable, so threads work on install with
        // no setup step. Publish them when you need to change the schema.
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->commands([HarnessDoctorCommand::class, PlansReapCommand::class, RunsReapCommand::class, WorkersBeatCommand::class]);

            $this->publishes([
                __DIR__.'/../config/prism-harness.php' => config_path('prism-harness.php'),
            ], 'prism-harness-config');

            $this->publishes([
                __DIR__.'/../database/migrations' => database_path('migrations'),
            ], 'prism-harness-migrations');
        }
    }

    /** A configured reaper string (G-391.5): null when unset or blank. */
    private static function reaperString(mixed $app, string $key): ?string
    {
        $value = $app['config']->get('prism-harness.runs.'.$key);

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    private static function reaperInt(mixed $app, string $key, int $default): int
    {
        $value = $app['config']->get('prism-harness.runs.'.$key);

        return is_int($value) && $value >= 0 ? $value : $default;
    }
}
