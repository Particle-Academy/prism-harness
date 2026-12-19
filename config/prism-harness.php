<?php

declare(strict_types=1);

use Prism\Harness\Contracts\AgentTaskSource;

return [

    // Named/explicit-reference addresses only. Null leaves growth unlimited.
    // Legacy null/model state keeps its original path; backfill is explicit.
    'addresses' => [
        'max_addresses_per_participant' => null,
        'immutable_legacy_threads' => false,
    ],
    'registry' => ['refuse_duplicates' => false],

    // Named authority collections are configured independently; they are never
    // inherited from the legacy namespace. Unset scalar settings fall back.
    'agents' => [],
    // Optional per-agent tool. Configure the same key under agents.<id>.tools
    // for named agents; authority is never inherited from this legacy scope.
    // Register documents through DoMathManager at host boot/save time.
    'tools' => ['do_math' => null],
    'default_task_list' => 'default',

    // Dispatch a RunStepped event for every run step (G-282). Off by default: a step carries tool arguments, tool
    // results and model text, which any app recording or broadcasting all events would otherwise capture.
    // streamSteps() and streamDecision() yield steps whether or not this is on.
    'step_events' => (bool) env('HARNESS_STEP_EVENTS', false),

    /*
    |--------------------------------------------------------------------------
    | Default thread scope
    |--------------------------------------------------------------------------
    |
    | A session and its thread are addressed by participant AND scope, so that
    | one participant can hold several unrelated conversations without them
    | merging. This is the scope used when a caller does not name one.
    |
    */

    'default_scope' => env('HARNESS_DEFAULT_SCOPE', 'default'),

    /*
    |--------------------------------------------------------------------------
    | Ephemeral state lifetime
    |--------------------------------------------------------------------------
    |
    | How long the ephemeral half of a session lives without being touched.
    | Null keeps it until explicitly forgotten. Expiring it is safe by
    | definition: the ephemeral half is the state whose loss degrades to a
    | default rather than losing work.
    |
    */

    'ephemeral_ttl' => env('HARNESS_EPHEMERAL_TTL', 60 * 60 * 24),

    /*
    |--------------------------------------------------------------------------
    | State slots
    |--------------------------------------------------------------------------
    |
    | Session state is split in two, because the halves have genuinely
    | different requirements:
    |
    |   ephemeral — active mode, selected model, run bookkeeping. Losing it
    |               degrades to a default. Redis is the right home.
    |
    |   durable   — threads and pending tool approvals. Losing these is a
    |               correctness failure: a pending approval is a half-executed
    |               action waiting on a human, not a cached value.
    |
    | A driver that reports itself volatile is REFUSED for the durable slot,
    | loudly, at resolve time. That check exists because the opposite mistake —
    | quietly accepting a cache for state that must survive a deploy — is how
    | you lose work with nothing in the logs to show for it.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Context window
    |--------------------------------------------------------------------------
    |
    | How a conversation is shortened before it is replayed to the model.
    |
    | OFF by default: the harness replays the whole thread, which is what it has
    | always done and the only behaviour that cannot lose something the agent
    | needed. Setting `keep_recent` turns on the shipped strategy, which keeps
    | that many of the most recent MESSAGES and evicts the rest.
    |
    | Messages rather than turns, because a turn is not a countable unit once
    | tools are involved -- one exchange can be an assistant message plus six
    | tool results.
    |
    | COMPACTION SHORTENS THE VIEW, NOT THE STORAGE. Every row stays; what
    | changes is which of them the model sees. Change the setting and the next
    | turn sees a different window over the same unaltered history.
    |
    | WHATEVER YOU SET HERE, CHOOSE A SINK IN THE SAME BREATH. Evicted messages
    | go to the `EvictionSink` binding, which defaults to discarding them -- and
    | compaction without recovery is the configuration with the worst properties
    | available. The window gets cheap, the agent can no longer see what it did,
    | and nothing reports an error when it answers from the gap. Bind an
    | EvictionSink that writes into `prism-memory` (or a log, or a table) so the
    | detail leaves the window and stays reachable.
    |
    | Your own rule goes in a class implementing `CompactionStrategy` and bound
    | in a service provider. The harness enforces one invariant on every
    | strategy including yours: a tool call and its result are kept or dropped
    | together, because splitting them makes the provider reject the request.
    |
    */

    'context' => [
        'keep_recent' => env('HARNESS_KEEP_RECENT'),

        // The ceiling on what `recall_context` hands back, in estimated tokens.
        // Bounded because compaction is the reason recall exists: returning
        // everything relevant would re-expand the window that was just
        // compacted. The tool is only offered at all when a `ContextRecall` is
        // bound -- see the contract for why an unanswerable recall tool is
        // worse than none.
        'recall_budget' => (int) env('HARNESS_RECALL_BUDGET', 1000),

        // Tell the model when compaction cut its history: one fixed system
        // prompt after the run's own, pointing at `recall_context` when that
        // tool is offered. Never stored, and never a message in the thread.
        // Off only for a value that reads as false (false, 0, "off", "no").
        'cut_notice' => env('HARNESS_CUT_NOTICE', true),

        /*
        | A SUMMARISING strategy, off unless you name a model.
        |
        | `SummarisingCompaction` replaces the older half of the conversation
        | with a summary a model writes, and REWRITES that summary each time
        | rather than appending -- an append-only precis grows without bound
        | while looking like it compacts.
        |
        | IT IS THE STRATEGY MOST LIKELY TO LOSE SOMETHING THAT MATTERS, and
        | that is measured: "Governance Decay" (arXiv 2606.22528) puts
        | summarisation-based compaction above 40% safety violations, against
        | 25-30% for truncation and 15-20% for semantic compression, because
        | constraints stated early are progressively lost with nothing
        | reporting it.
        |
        | So `keep_recent` above is the cheaper thing to try first: it costs
        | nothing, cannot rewrite anything, and is entirely predictable. Reach
        | for this when a bounded window genuinely is not enough, and BIND AN
        | EvictionSink alongside it -- a summary is a lossy view, and this only
        | becomes safe when something else still holds the original.
        |
        | It bills a model call on every turn that fires. Every other strategy
        | here is free.
        |
        | `summary_words` is HOW BIG. How that is enforced is a separate choice,
        | because a budget only ever reaches the model as "in at most N words"
        | inside a prompt and a model need not grant a request -- measured live
        | with nothing checking, a stated 15 came back at 92 and at 346, and the
        | default 60 came back at 205.
        |
        | Bind a `SummaryBudget` to decide what happens then. `RetryOnce` is the
        | default and asks once more when over (so those turns cost a second
        | call); `AskOnly` accepts whatever came back; `TruncateTo` guarantees
        | the bound by cutting. See the contract -- each trades cost against
        | certainty differently, and only your application knows which way.
        |
        */
        'summarise_with' => env('HARNESS_SUMMARISE_WITH'),
        'summary_words' => (int) env('HARNESS_SUMMARY_WORDS', 200),
    ],

    'stores' => [
        // Defaults to the database because that is what every Laravel app
        // already has. Redis is the better home for ephemeral state and is
        // fully supported — but defaulting to it means a fresh install throws
        // a connection error the first time a session writes anything, on a
        // machine that never claimed to have Redis. Opt in when you have one.
        'ephemeral' => env('HARNESS_EPHEMERAL_STORE', 'database'),
        'durable' => env('HARNESS_DURABLE_STORE', 'database'),
    ],

    'drivers' => [

        'redis' => [
            'driver' => 'redis',
            'connection' => env('HARNESS_REDIS_CONNECTION', 'default'),
            'prefix' => env('HARNESS_REDIS_PREFIX', 'harness:'),

            /*
             * Whether THIS Redis survives a deploy.
             *
             * Redis can absolutely be durable — with AOF or RDB it is — but the
             * `redis` connection in a typical Laravel app is a cache that
             * something is entitled to flush. The package cannot tell from the
             * inside, so this is an assertion about your infrastructure and it
             * is off by default. Turn it on only if you are certain, because
             * what it unlocks is storing pending tool approvals here.
             */
            'durable' => env('HARNESS_REDIS_DURABLE', false),
        ],

        'database' => [
            'driver' => 'database',
            'connection' => env('HARNESS_DB_CONNECTION'),
            'table' => 'harness_session_state',
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Agent task lists
    |--------------------------------------------------------------------------
    |
    | A task list is DURABLE STATE and always lives in the durable slot above,
    | which is why there is no store setting here: a half-finished list that
    | vanishes on a deploy is indistinguishable from a finished one, and the
    | run that resolves the same session afterwards reports success having
    | dropped its remaining work.
    |
    | The lease is how a dead worker is recovered. Five minutes is long enough
    | for a model call plus tool work and short enough that a crashed worker
    | does not wedge the list for an hour; the exact number matters far less
    | than it being the same one in every language, so it is defined once on
    | the contract and read from there rather than written out again.
    |
    | There is deliberately NO timeout here for how long a worker may keep
    | renewing its lease. That bound is the run's own `RunBudget` — see
    | `StoreTaskSource::extendLease()`. A second limit for one idea is how a
    | limit ends up configured in the place that is not enforced.
    |
    */

    'tasks' => [
        /*
         * NOT cast to an int here, deliberately.
         *
         * `(int) '90.4'` is 90, and the cast would do that silently before
         * anything had a chance to object — so the guard against a fractional
         * lease would be defeated by the config file that declares it. The raw
         * value is passed through and refused where it is read, which is the
         * only place that can tell 300 from '300' from '90.4'.
         */
        'lease_seconds' => env('HARNESS_TASK_LEASE_SECONDS', AgentTaskSource::DEFAULT_LEASE_SECONDS),

        // Cast, because this one is tolerant by decision — see
        // PrismHarness::taskLockWait().
        'lock_wait' => (int) env('HARNESS_TASK_LOCK_WAIT', 5),
    ],

    // Trusted per-provider/model prices in USD per million tokens. No model
    // price is guessed. See README for tiers, cache rates and image/tool bounds.
    // OpenRouter requires complete reported billing; its prices must also bound router fees.
    'pricing' => [],

    // A container-resolved CallCostObserver class; a RunContext observer takes precedence.
    // Requires a hard cost cap. The host owns durable reservation expiry after worker death.
    'cost_observer' => null,

    /*
     * A person's message injected into a running run (G-391.4), with
     * Session::inject(). Delivered at the run's next step boundary, after the
     * step's tool results; content only, never control.
     *
     * `max_pending`: undelivered messages a session's inbox holds (hard
     * maximum 20). `max_bytes`: one message's size in UTF-8 bytes (hard
     * maximum 65536). `on_turn_end`: what happens to a message the turn ends
     * before delivering: `next_turn` (the next turn opens with it) or
     * `continue` (the run takes one more step for it, through every budget
     * gate, once per run).
     */
    'injection' => [
        'max_pending' => 5,
        'max_bytes' => 16384,
        'on_turn_end' => 'next_turn',
    ],

    /*
     * One budget for a whole fancy-flow workflow run (G-348). ON BY DEFAULT.
     *
     * Counted across every node, `for_each` item, subflow level, retry,
     * resume and parallel worker of one run: model calls (`max_steps`), tool
     * handlers the workflow runs (`max_tool_calls`), cost and wall-clock
     * time. These are the ceiling; a host's per-run limits and a graph's
     * `harness_budget` can only lower them. Null removes a limit and should be
     * a deliberate choice. `max_cost_usd` null falls back to
     * `agent.max_cost_usd`; `pricing` and `agent.max_output_tokens_per_call`
     * apply as they do to turns.
     *
     * `store`: `database` (shared by every worker; needs the migrations) or
     * `memory` (one process only, so a retry elsewhere starts at zero).
     */
    'workflow' => [
        'max_steps' => (int) env('HARNESS_WORKFLOW_MAX_STEPS', 100),
        'max_tool_calls' => (int) env('HARNESS_WORKFLOW_MAX_TOOL_CALLS', 100),
        'max_cost_usd' => null,
        'max_seconds' => null,
        'store' => env('HARNESS_WORKFLOW_BUDGET_STORE', 'database'),
    ],

    'agent' => [
        'max_output_tokens_per_call' => null,
        'provider' => env('HARNESS_PROVIDER', 'anthropic'),
        'model' => env('HARNESS_MODEL', 'claude-sonnet-5-5'),
        'lock_ttl' => (int) env('HARNESS_RUN_LOCK_TTL', 300),
        'lock_wait' => (int) env('HARNESS_RUN_LOCK_WAIT', 0),
        'authorize_tools' => env('HARNESS_AUTHORIZE_TOOLS', false),

        /*
         * Approval-gated tools that run without asking a person (G-326).
         * Unset: every gated tool asks. The shape, with exact names only:
         *
         *   'tool_policy' => [
         *       'revision' => 'r1',
         *       'allow' => [['tool' => 'search'], ['server' => 'files', 'tool' => 'read']],
         *       'honor' => true,
         *   ],
         *
         * Confirmation and approval tools, the plan tools and tools that
         * declare `tier: destructive` are refused. AgentRuntime::setToolPolicy()
         * replaces this for the current request or queued job only. See the
         * README, "Tools that run without asking".
         */

        /*
         * The hard ceiling on a per-session step override.
         *
         * A mode's `max_steps` is a default, and a caller that holds a frozen,
         * approved budget may ask for a different one via
         * `Session::usingMaxSteps()`. This is the operator's word about how far
         * that may go, and it outranks the caller — without it a caller could
         * lift its own limit, which is a limit in name only. Null removes the
         * ceiling entirely and should be a deliberate choice.
         */
        'max_steps_ceiling' => (int) env('HARNESS_MAX_STEPS_CEILING', 40),

        /*
         * Sequential provider fallback (G-391.6). A step's retries and
         * fallbacks share this one cap (default 2, so at most three calls per
         * step), and every attempt counts against the run's step and cost
         * budgets. `fallback_backoff_ms` is waited between attempts through
         * the bound FallbackTimer, capped at 5000 ms because it is taken
         * holding the session lock. A mode falls back only to bindings its
         * `fallback` list names; see the README.
         */
        'step_retries' => (int) env('HARNESS_STEP_RETRIES', 2),
        'fallback_backoff_ms' => (int) env('HARNESS_FALLBACK_BACKOFF_MS', 0),

        /*
         * The longest one model step may take, in seconds (G-430): one
         * provider request, from sending it to the last byte of its body.
         * A mode's `step_deadline` outranks it, and $session->withStepDeadline()
         * outranks both. A number (or the env) works on its own; neither needs
         * the other. From 0.001 to 86400; zero and anything malformed are refused.
         *
         * Never longer than the run's remaining `max_seconds`: a step cut to it
         * that runs out ends the run on its time budget, as between steps.
         * Null, with no `max_seconds`, leaves core's PRISM_STREAM_DEADLINE
         * (300 s) and PRISM_REQUEST_TIMEOUT in charge, as before.
         */
        'step_deadline' => env('HARNESS_STEP_DEADLINE'),

        'default' => 'chat',
        'modes' => [
            'chat' => [
                'system_prompt' => 'You are a durable application agent. Use only the capabilities offered for this session.',
                'tools' => [],
                'skills' => [],
                'max_steps' => 8,

                // Passed to Prism's withProviderOptions() on every run in this
                // mode, unchanged: for example
                // ['thinking' => ['type' => 'adaptive'], 'effort' => 'medium']
                // for Anthropic adaptive thinking. Must be a map of option names.
                'provider_options' => [],

                // Bindings a run may fall back to, in order, when the
                // provider is unavailable (429/529/5xx/connection). Empty:
                // no fallback. Every binding must be priced.
                // [['provider' => 'openai', 'model' => 'gpt-5.5', 'account' => 'team-b']]
                'fallback' => [],

                // Agent plans (G-360) are off unless this is true AND
                // plans.enabled below is true.
                // 'plans' => true,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Agent plans (G-360)
    |--------------------------------------------------------------------------
    |
    | Optional. A plan is an ordered list of steps an agent proposes, a person
    | approves, and a driver ($session->plan()->advance()) works through one
    | step per turn. It grants nothing: every tool call still goes through the
    | mode's tools, approvals, the tool policy and the run budget.
    |
    | Off unless `enabled` is true here AND the session's mode sets `plans`.
    |
    | `require_approval`: a person approves every plan before any step runs.
    | On by default. Only this config can turn it off; never a per-call option,
    | never anything the model sends. A plan change and an approval pause are
    | always approved by a person, whatever this says.
    |
    | Bounds (Fancy contract g282.3): at most 40 steps, 160-character step
    | titles, 200-character notes, and a first update under 8 KB. A plan over
    | a bound is refused when drafted, never truncated.
    |
    | `events.run_steps`: mix `plan_updated` steps (contract g282.3) into
    | streamSteps(). Off by default; turn it on only once your consumer knows
    | g282.3. Every other step stays g282.1.
    |
    | With a queue, schedule `harness:plans:reap`; `harness:doctor` fails
    | when it has not run recently.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Run reaper (G-391.5)
    |--------------------------------------------------------------------------
    |
    | A worker killed mid-run (a SIGKILL, an OOM, a lost host) leaves its run
    | `running`. `harness:runs:reap` ends such runs, but only ones this
    | installation started, whose lease has expired by more than
    | `skew_margin` seconds, AND whose worker is provably dead: on the same
    | host, the {pid, process start} pair the run recorded is gone; on another
    | host, that host's heartbeat (`harness:workers:beat`) lapsed more than
    | `host_beat_ttl` seconds ago. Anything else is reported `suspect`, never
    | ended. It settles records only and never signals a process.
    |
    | Off until `installation_id` is set: a stable id for THIS deployment,
    | different from any other deployment sharing the store. A run started
    | with no installation id is never reaped by anyone.
    |
    */

    'runs' => [
        'installation_id' => env('HARNESS_INSTALLATION_ID'),
        'worker_id' => env('HARNESS_WORKER_ID'),
        'skew_margin' => (int) env('HARNESS_REAPER_SKEW_MARGIN', 30),
        'host_beat_ttl' => (int) env('HARNESS_HOST_BEAT_TTL', 90),
    ],

    'plans' => [
        'enabled' => (bool) env('HARNESS_PLANS', false),
        'require_approval' => true,
        'max_steps' => 20,
        'max_attempts' => 3,
        'max_pauses_per_step' => 1,
        'max_changes' => 5,
        'max_advances' => 60,
        'context' => ['max_chars' => 2000, 'window' => 8],
        'events' => ['run_steps' => false, 'max_bytes' => 8192],
        'reaper' => ['stale_after' => 300],

        /*
         * How a plan's steps are budgeted (G-366). The app's choice, here or
         * per plan in host code ($session->plan()->useBudget([...])); never
         * the model's, never a per-call option.
         *
         * `mode`:
         *   'per_step' (default) - each step's turn gets the per-turn budget
         *                          (the mode's max_steps, agent.max_cost_usd),
         *                          as before this setting existed.
         *   'shared'             - every turn that serves the plan also spends
         *                          from ONE ledger: `max_steps` model steps in
         *                          total (required) and, optionally,
         *                          `max_cost_usd`. Per-turn limits still apply
         *                          to each turn. Kept in the plan store, so it
         *                          survives approval pauses, restarts and
         *                          other workers. When it is spent the plan is
         *                          blocked with `plan_budget_exhausted`, and
         *                          PlanBudgetExhausted is dispatched once.
         *   'none'               - no plan-level budget. Per-turn limits, the
         *                          plan limits above, workflow budgets and
         *                          agent spend ceilings still apply.
         *
         * Limits set here are also the ceiling for a budget chosen per plan.
         * An invalid mode or limit throws when plans are used, before
         * anything runs.
         */
        'budget' => [
            'mode' => 'per_step',
            'max_steps' => null,
            'max_cost_usd' => null,
        ],
    ],

];
