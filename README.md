# Prism Harness

Durable agent sessions for Laravel — threads, modes, tool permissions and subagents on top of
[Prism](https://github.com/Particle-Academy/prism).

> **Working on this package?** Read **[`AGENTS.md`](AGENTS.md)** first — the boundary
> this package has to hold, the gates that must be green, and the traps that have
> already caught someone.
> `@link AGENTS.md`

## Optional doMath

The optional [doMath tool and plain service](docs/do-math.md) evaluate host-owned
formula documents through `particle-academy/fancy-formula`. Installing Harness
enables no tool and installs no engine. On PHP 8.4+, use
`composer require particle-academy/fancy-formula` from Packagist:
**Real results from 0.1.0; 0.0.1 is a stub.** Harness automatically constructs
a compatible SPEC 1 Engine (verified with 0.1.0) from host policy, with no external
providers. A host
factory overrides autodetection. Stub results identify themselves and
contain `#N/A`, never calculated numbers. Without an engine, the configured tool
returns `FORMULA_ENGINE_UNAVAILABLE` and registered documents remain UNCHECKED.

## Sessions

```php
$session = PrismHarness::for($user)->session('support');

$session->usingMode('plan')->usingModel('claude-sonnet-5-5');

$session->lock(function (Session $session) {
    // whatever must not happen twice
});
```

**Resolved, never held.** A Laravel request boots, serves and dies, so a session cannot be an
object kept in memory the way Mastra's is. Every call rebuilds one from a store, which is what
makes a fresh worker see the same mode and conversation as the request that set them. The chosen
model and provider are kept with the short-lived state: see the table below.

### Named agents

Before using a named agent or ParticipantRef, run the package's additive
0001_01_01_000006_add_agent_addresses migration. It adds address-index tables and
nullable thread-address columns; existing history is not migrated into a named
agent. Applications using only legacy model participants continue to work on
the 0.18.1 schema without this migration. New address features refuse with the
migration's name when it is missing.

Choose a stable agent id in trusted application code. An id uses
[a-z][a-z0-9_-]{0,63}; a display/persona name is independent of that id. Omitting
it keeps the existing addresses. Named agents have separate session state,
threads, capabilities and default task lists.

Register tools and modes in the same namespace, with an owner:

```php
$tools = app(\Prism\Harness\Tools\ToolRegistry::class)->forAgent('support');
$tools->register((new \Prism\Prism\Tool)->as('lookup')->for('Look up an item')
    ->using(fn (): string => 'found'), 'app.support');
app(\Prism\Harness\Modes\ModeRegistry::class)->forAgent('support')
    ->register('reply', ['tools' => ['lookup']], 'app.support')->setDefault('reply');
$support = app(\Prism\Harness\PrismHarness::class)->forAgent('support');
$descriptors = $support->effectiveTools('reply', $user, 'case:42');
$session = $support->for($user)->session('case:42');
```

effectiveTools returns name/owner/source descriptors from the model offer path.
Inspection creates no session, thread or index entry, executes no handler and
makes no model/provider request or logical state change. Reads may physically
purge expired entries, exactly as an ordinary store read does. Factories and
tool-discovery providers run during resolution; explicit state writes refuse.
A mode's tool list is its authority ceiling; a caller can narrow it. A named
agent inherits no legacy tools/providers or modes. Builtins must be explicit.
Even a same-owner duplicate in a named namespace is refused. In every registry a tool whose name has
no visible character is refused with `InvalidToolName`. Intentional tool replacement uses
$tools->replace($replacement, 'app.support', 'app.support.v2'); mode replacement
also names its predecessor owner.

Legacy registries retain their published overwrite and resolution precedence
by default: providers override static tools, and factories override both.
Set prism-harness.registry.refuse_duplicates to true to opt into duplicate
refusal in the legacy namespace. Directly constructed tool/mode registries
accept the refuseDuplicates constructor option. Prefer this stricter option
when providers from several components share a registry: silent name shadowing
can change which implementation is offered. Named registries always refuse.

Named and ParticipantRef thread addresses are immutable. Legacy thread addresses
remain editable by default; set prism-harness.addresses.immutable_legacy_threads
to true to opt into the same immutability guard for those rows.

Configure scalar overrides under agents.support (using your agent's id):
provider, model, max_steps_ceiling,
max_output_tokens_per_call, lock_ttl, lock_wait, default_scope, default_task_list
and ephemeral_ttl. Unset values fall back globally; a nullable field's explicit
null clears its default. Step/output caps narrow the existing parent ledger and
budget. Authorization uses authorize_tools, tool_ability and tool_call_ability;
offer filtering and invocation checks both apply. A defined offer or call policy
with authorization disabled is refused.

Eloquent participants keep their existing ownership behavior; asActor binds a
separate host-selected actor. Non-model ParticipantRef(type, id) values require
a registered ParticipantAdapters actor resolver and never resolve class names
through morph relations. A child retains its parent's bound actor. Named writes
are indexed; legacy history is not implicitly migrated or backfilled.

### The two halves

State is split into named slots, because the halves have genuinely different requirements:

| Slot | Holds | Losing it means |
|---|---|---|
| `ephemeral` | selected model and provider, run bookkeeping | falls back to a default |
| `durable` | threads, pending tool approvals, the active mode | work is gone |

The mode lasts until you switch it with `usingMode()` or call `forget()`, also when the ephemeral
state has expired. The chosen model, provider and step limit do not: the next run then uses the configured
defaults. When the stored mode is no longer configured, or cannot be read, the turn fails before
anything runs. It never goes on in the default mode, which could allow more. `forget()` leaves one
entry in the durable store, so that every worker knows the mode was forgotten. The entry holds the
session's key as the store writes it, and nothing of the conversation. Without a named agent, that
key contains the participant's id and the scope in readable form.

When your application changes a mode under the same name while a run goes on, the change counts from
the next run. A tool that now needs approval still runs without it until then. To have it count for
the calls that have not started, switch the session to a mode with another name that has the change,
or cancel the run: call `$context->ledger->cancel()` on the `RunContext` you gave it, in the process
the run is in. Switching back to the first name during the same run brings back the rules the run
began with. Cancelling does not reach a call that was handed to another process. A switch does not
reach the calls of a running subagent, which has a session of its own. A worker that keeps running
has a changed configuration only after a restart.

A named agent keeps its own copy of its modes, made when the agent is first used. A later change to
the configuration or to the application's other modes does not reach it. A tool that now needs
approval keeps running without it there. Change such a mode with `replace()` on `forAgent('<name>')`;
that change counts from the next run.

`usingMode()` throws when a store cannot write the change. The new mode can already be in use then:
set the mode you want again before the next run.

Configure them independently — Redis for the first, database for the second is the intended
shape:

Both default to `database`, so the package works on install with nothing to set up. Point the
ephemeral half at Redis when you have one — it is the better home for live session state, and
opting in beats a default that throws a connection error on a machine that never claimed to
run Redis:

```php
'stores' => [
    'ephemeral' => 'redis',      // recommended in production
    'durable'   => 'database',
],
```

### Why the durable slot is guarded

**A store that reports itself volatile is refused for durable state, loudly, at resolve time.**

Redis is the natural home for live session state, but the `redis` connection in a typical
Laravel app is a *cache* — something is entitled to flush it. The package cannot tell from the
inside whether yours is persistent, so `redis` reports Volatile by default and pointing the
durable slot at it throws `UnsafeStateConfiguration` with both ways out named.

This is not defensive theatre. A sibling project in this workspace kept XP de-duplication in a
cache a deploy could clear; a single `cache:clear` between two backfills would have silently
re-awarded every contribution, with nothing in the logs. The same mistake here loses a pending
tool approval — a half-executed action a human was asked to authorise — which does not degrade
to a default.

If your Redis really is durable (AOF or RDB), say so and it is allowed:

```php
'drivers' => [
    'redis' => [
        // An assertion about your infrastructure, not a preference.
        'durable' => true,
    ],
],
```

### Concurrency

Two workers can hold the same session at once — a queued job finishing a run while the user
sends another message is ordinary. `lock()` takes an exclusive lock and **throws
`SessionLocked` rather than running anyway** on timeout, since running anyway would defeat the
only thing it is for. Locks carry an expiry, so a worker that dies mid-run does not hold the
session shut forever.

The start and the end of a run, `usingMode()`, `usingModel()`, `usingProvider()`, `usingMaxSteps()`
and `forget()` take a short lock of their own, so that a change of the mode made at the same moment
is kept. `usingCapability()` and `forgetCapability()` take one too. If it cannot be had within five
seconds, they throw `SessionLocked`. At the start of a run nothing has been sent then. At its end the
messages and tool results are stored already, so do not send the same message again. When
the run ended with an error, that error is thrown instead.

A capability taken away during a run does not take away the tools that run already has: a tool built
from it when the run started keeps what it read then until that run ends or stops for an approval.
To stop its calls too, turn on `authorize_tools` and check the capability in the `harness.tool` or
`harness.tool.call` policy.

## Threads

The first piece, and the one everything else needs. Prism 0.113 added a `Thread` contract —
a stored conversation it can read history from — and this package provides the Eloquent
implementation.

```php
use Prism\Harness\Models\Thread;

$thread = Thread::forParticipant($user, 'support');

$response = Prism::text()
    ->using(Provider::Anthropic, 'claude-sonnet-5-5')
    ->withThread($thread)              // everything said so far
    ->withPrompt('And after that?')    // the turn being taken now
    ->asText();

$thread->record($response->messages);  // the full exchange, tool steps included
```

`$response->messages` carries every step of a tool loop, so recording a turn is one call. It is made
after the response arrived: when the process stops or the request fails before that, the thread has
nothing of the turn. The start of an approved call is stored only when a session runs the turn.

When two steps have a call with the same id and tool, a result your application stores directly after
the later one counts for the later call. With providers other than Gemini, Vertex and Ollama, the
later step is not sent, and neither is that result. Behind one more step with tool calls, a result is
sent with one of the two only when its arguments fit that call alone. On Gemini, Vertex and Ollama
that has to be the later call, with all other providers the earlier one. A result that is sent with
neither call stays in the thread. On Gemini, Vertex and Ollama, when the later call was approved
before your application stored that result and has not started, it does not run, and no error says so.
When only the id is the same and the tools differ, the result is sent with
the earlier call on Gemini, Vertex and Ollama, and the later call still runs once it is approved. With
other providers the later step is not sent, its call does not run, and the result is not sent either.
Record each result directly after its step, and give every call you record its own id.
On Gemini, Vertex and Ollama, when a later step uses the id of an earlier step's call again, its call
with that id already has a result, and a result of the earlier call is stored behind that step too,
another approved call of the later step can be refused with `duplicate_tool_call_id` on every turn.
Deny that call, or store its result under its own id, and the conversation goes on.
On OpenAI's Responses format, a result recorded together with the decision about a later call that has
the same id ends every turn with `unreplayable_stored_content`, until you recover the thread with
`PrismHarness::recoverRepeatedIdSteps()` (see [Steps that cannot be replayed](docs/recovering-threads.md)):
the conversation then goes on without the later step, and its call does not run.

`record()` refuses a tool result, and stores nothing of that call to `record()`, when its call waits
for an approval or for a denial to be carried out (`approval_pending`), or when its call already has
a result (`duplicate_tool_call_id`). It also refuses a result that belongs to no call of the
conversation when that result is alone in its message (`unresolved_tool_result`). Record each result
in a message of its own. Store it with the ids the call has: its `id`, its `resultId` as
`toolCallResultId` when it has one, and the tool's name. A result stored as one that may have run counts as
none: record the real one. On Gemini, Vertex and Ollama, record it before a later step holds a call
with the same id. The result of an approved call is taken, and the harness then does not run that
call. A step whose call takes the id of an earlier step's call is refused with
`duplicate_tool_call_id`, except on Gemini, Vertex and Ollama. The codes are those of the exception's
`code()`.

When your application has done the work of a call that still waits, deny the call and say so in the
reason: `$session->deny($pending, 'The application has already done this.')`. The tool does not run,
and the model reads the reason.
In a step in which two calls share an id or two questions share an approval id, the model can miss
the reason; so it can, except on Gemini, Vertex and Ollama, in one in which a call uses the id of an
earlier step's call again. `record()` refuses a result there while the call waits. Do not deny such
a call: call `send()` with a message that says what your application has done. The tool does not run,
and the model reads that message.

Whoever can write an assistant message with tool calls and approval requests decides what a
later approval runs. Never build such a message from client input or from an imported transcript.

**Addressed by participant *and* scope.** One user holds several unrelated conversations at
once — a support chat and a coding session are not the same thread — so the scope is part of
the address, not a label hung off it. `Thread::forParticipant($user, 'coding')` resolves a
different conversation from `'support'`, and a fresh worker asking for the same address lands
on the same thread rather than starting a new one.

**One live conversation per address is enforced by the database.** The nullable
`live_key` key is derived by the model and uniquely indexed. A competing first-use
insert is rejected, and resolution returns the winning row. `retire()` clears the key
in the same write that stamps retirement, keeping the old conversation readable by id
and freeing the address for a new one. Use the model to write thread rows; raw inserts
and bulk updates bypass its derived-key handling.

When upgrading, pause thread writers while running the new migration and deploying the
updated model. The migration backfills live rows and leaves retired history alone. If
duplicate live addresses already exist, it refuses before changing the schema: review
their histories and explicitly retire the unwanted rows, then rerun. Address keys use
exact strings, including scope case; applications that relied on case-insensitive
database aliases should canonicalize scopes consistently before upgrading.

`Thread::shared('admin-review')` resolves a participant-less conversation by scope
alone, with the same uniqueness and retirement behavior. It makes no claim about who
may read it: an admin-only conversation still needs the host's authorization check.
An agency-wide conversation already has a participant—the agency—so use
`Thread::forParticipant($agency, 'teachers-aid')` for that address. Separate shared
audiences can use separate scopes.

A shared conversation has no session. When your application stores a step there, and later a user
message, an assistant message or another step with tool calls, the model reads that each call of
the first step that asked for an approval and has no result may have run.

**The storage format is ours, not Prism's.** Prism's `toArray()` exists to feed telemetry and
debug output and is free to change for presentational reasons; persistence cannot be, so it
does not ride on it. Two consequences worth knowing:

- Content parts are stored with their concrete class. Prism's `Media::toArray()` records
  where a file lives but not what it *is* — an Image and a Document serialise identically —
  so without that, every attachment would come back as whatever type we guessed.
- Anything that cannot be stored or rebuilt faithfully throws `UnmappableContent` rather than
  being dropped. A thread is replayed to the model as context, so a silent omission does not
  surface as an error; it surfaces much later as a model that has forgotten something.

### Who can write your thread rows

Prism's contract warns that stored history is replayed to the model, so it is only as
trustworthy as the store it came from. Threads make that concrete: rebuilding an attachment
resolves whatever locator was recorded, so a row carrying a `local_path` or `url` becomes a
file read or an outbound fetch at replay time. Rehydration is restricted to Prism `Media`
subclasses, but the locator itself is data.

None of this is reachable without write access to your database — at which point the thread
table is not your first problem. It matters because it sets where the boundary is: treat
`harness_thread_messages` as trusted storage, and never let request input write directly to
it.

### Steps that cannot be replayed

A step whose tool calls repeat an id, or whose stored provider content does not match its
calls, is refused when it is received, and the run ends. So is a step with a call
that takes the id of an earlier step's call, or that reaches the harness with an empty id or
without a name. Read the exception's `code()` for the reason.

When a run ends with an error after one of its tools was started, the turn is stored: what the
tools returned, and for each call that was not started, that it did not run. A call that was
started and has no result is stored as one that may have run. The text the model wrote with its
last calls can be missing, and provider content that cannot be sent back is left out.

A thread an earlier release
stored with such a step is recovered with `PrismHarness::recoverRepeatedIdSteps()`. See
[Steps that cannot be replayed](docs/recovering-threads.md).

## Context window

A long conversation eventually costs more to replay than it is worth. The harness replays the
whole thread by default — that has not changed and will not change on an upgrade — and gives you
the structure to shorten it when you decide to.

**The rule is yours.** There is no correct answer to hand you: a support chat can drop old turns
freely, an audit cannot drop the tool results its final count depends on, a coding agent wants
neither. So the harness owns *when* compaction runs, *what happens to what it removes*, and the
invariants no strategy may break. You own the rule.

```php
// config/prism-harness.php — the shipped strategy, deterministic and no model call
'context' => ['keep_recent' => 200],
```

```php
// or your own
class KeepWhatMatters implements Prism\Harness\Contracts\CompactionStrategy
{
    public function compact(array $messages): CompactionOutcome
    {
        return new CompactionOutcome(kept: /* ... */, evicted: /* ... */);
    }
}

$this->app->singleton(CompactionStrategy::class, KeepWhatMatters::class);
```

### A summary, when a bounded window is not enough

`SummarisingCompaction` replaces the older half with a summary a model writes,
and **rewrites that summary** each time rather than appending — an append-only
précis grows without bound while looking like it compacts.

```php
'context' => ['summarise_with' => 'claude-haiku-5-5', 'keep_recent' => 20],
```

**Try `keep_recent` alone first.** It costs nothing, cannot rewrite anything, and
is entirely predictable. This one bills a model call on every turn that fires —
and a second one on turns where the summary comes back over its word budget.

**The budget is a request, and what to do about that is yours.** `summary_words`
reaches the model as "in at most N words" inside the prompt, and a model does not
have to grant a request. Measured live with nothing checking: a stated 15 words
came back at 92 and at 346, and the default 60 came back at 205 — the 346 having
re-stated every exchange one by one, which is the unbounded growth rewriting is
supposed to prevent.

So there are **two dials, deliberately separate**: how big (`summary_words`) and
how that is enforced (`SummaryBudget`).

| budget | what it does | costs |
|---|---|---|
| `RetryOnce` *(default)* | counts, and asks once more when over — took a 60-word budget from 205 words to 61 | a second call on turns that overshoot |
| `AskOnly` | nothing; the behaviour before v0.6.0 | one call, and the summary may be 4x what you asked |
| `TruncateTo` | guarantees the bound by cutting | free, and **can hand the model a fragment that reads whole** |

```php
$this->app->bind(SummaryBudget::class, fn () => new TruncateTo);
```

`RetryOnce` is allowed to miss, and does — in the same measured runs, arms
finished at 118 and 84 words against a budget of 60, meaning both calls came back
over. It cannot make things worse: a failed or longer second answer leaves the
first standing, because a summary over budget is a cost problem and no summary at
all is a lost conversation. Write your own if you would rather count tokens, or
try harder, or give up sooner — the one rule is **never return an empty string**,
and the strategy treats a budget that does exactly like a failed model call
rather than trusting it.

**And it is the strategy most likely to lose something that matters.**
["Governance Decay"](https://arxiv.org/pdf/2606.22528) puts summarisation-based
compaction above 40% safety violations, against 25–30% for truncation and 15–20%
for semantic compression, because constraints stated early are progressively lost
with nothing reporting it. **Bind an `EvictionSink` alongside it** — a summary is
a lossy view, and this only becomes safe when something else still holds the
original.

If the summary call fails, or comes back empty, the whole conversation is kept
rather than the older half being dropped with nothing standing in for it.

**Compaction shortens the view, never the storage.** Every row stays; what changes is which of
them the model sees. Change the strategy and the next turn sees a different window over the same
unaltered history.

### Choose a sink in the same breath

A strategy returns what it evicted, and the harness hands it to an `EvictionSink`. **This is what
separates compaction from loss**, and the default sink discards — so compaction with no sink is
context clearing without recovery, which is the configuration with the worst properties available:
the window is cheap, the agent cannot see what it did, and nothing reports an error when it
answers from the gap.

That is measured, not cautionary. On a real audit workload with results cleared and nothing able to
hand them back, the agent asserted a total from evidence it no longer held, and was right only by
coincidence.

**One thing that workload is NOT evidence for, because we published the wrong cause once already.**
The same agent later abandoned the task, and its own explanation was that its counts would be
"recollection" — a story about lost data. That story was wrong. Re-run with the agent's *rules*
exempted from clearing, it cleared **six times more data** (77,328 tokens across six firings) and
completed the whole sweep. The data was survivable; the rules were not. **An agent's account of why
it failed is evidence about the behaviour, not about the cause.**

Bind a sink that writes into `prism-memory`, a table, or a log. Then bind a `ContextRecall` and the
agent gets a `recall_context` tool, so the detail is *reachable* rather than either resident or
gone. **The tool is only offered when a `ContextRecall` is bound**: one that always returns nothing
is worse than none, because the agent reads "nothing found" as *the detail does not exist* rather
than *I cannot check*.

### What the harness guarantees whatever you write

**A tool call and its result are kept or dropped together.** Splitting them makes the provider
reject the whole request, intermittently, several messages after the compaction that caused it —
so it is enforced centrally on every strategy's output rather than documented as a rule to
remember.

**It does not protect your safety constraints, and you should know why.** Compaction erases them:
["Governance Decay"](https://arxiv.org/pdf/2606.22528) measures summarisation-based compaction
producing safety violations above 40%, token truncation 25–30%, semantic compression 15–20%,
because constraints stated early are progressively lost with no failure signal. In this harness the
system prompt is applied per run and is *not* part of the thread, so it cannot be compacted away —
which removes the largest instance of that.

**Whatever your agent must not forget cannot live in a clearable turn**, and the footgun is
sharper than it sounds: if your agent loads its operating rules through a TOOL, those rules arrive
as a tool *result* and compaction eats them like any other. That is not hypothetical — it is what
made one consumer's agent abandon a task it completed fine once the rules were exempted. "Behind a
tool" is only safe if that tool's results are excluded from clearing. Put the rules in the system
prompt, or exempt the tool explicitly.

## Tool permissions

Two abilities, because they answer different questions:

```php
// May this tool be OFFERED to this run at all?
Gate::define('harness.tool', fn ($user, Session $s, Tool $t) => $user->can('use', $t->name()));

// May THIS call proceed, with THESE arguments?
Gate::define('harness.tool.call', fn ($user, Session $s, Tool $t, array $args) =>
    str_starts_with($args['path'] ?? '', '/tmp/'));
```

Offer-time filtering alone cannot bound how a tool is used, only whether it is present: when
the toolset is assembled the arguments do not exist yet, so `harness.tool` can express *"may
use `delete_file`"* and never *"only under `/tmp`"*. Once offered, a tool may otherwise be
called any number of times with anything the model chooses.

`harness.tool` is asked when a run puts its tools together, and again right before every call,
whether or not a person approved it. `harness.tool.call` is asked right after it. So a permission
you withdraw while a run is going on stops its next call: the call does not run, and the model
reads that its tool is not offered. Both checks see the session as it is at the call, its mode
included. When a check throws, the call does not run and the run ends with your error. For a tool
that runs in another process, the error you get is a new one with the same class and message, or a
`RuntimeException` with that message when the class cannot be made from it. If a person had approved
the call, the approval stays: a later run asks the check again. To end a call whose check never
answers, deny it. Keep both checks cheap, and count nothing in `harness.tool`. The harness does not
reload the user it passes: read a permission that can change during a run from where it is stored.

A guarded tool that a tool of yours calls inside its own `handle()` asks both checks, but not the
session's mode. An error a check throws there does not end the run: your tool gets it, or the call
reads that the tool is not offered.

Both are **off by default** (`harness.agent.authorize_tools`). But a `harness.tool` ability
defined while the flag is off is **refused at resolve time** rather than ignored — a policy
that is never consulted still reads as a control to the next person who finds it, and nothing
at runtime would have said otherwise.

## Streaming

```php
foreach ($session->stream('Refactor the billing job') as $event) {
    // Prism's stream events, untouched — render them as you already do
}
// the turn is recorded and the run closed out when the stream ends
```

**A streamed turn and a sent turn record the same transcript**, because the same code writes
both. Prism's `StreamCollector` yields every event through untouched and hands back the
message objects the non-streaming path builds, so there is no choice to make between
incremental delivery and a faithful record.

That was not free, and it is worth saying why it mattered. An earlier draft accumulated the
deltas here and rebuilt the messages, which meant a streamed transcript could differ from a
sent one in ways nothing would report: a thread is replayed to a model as context, so a
message assembled slightly wrong never surfaces as an error — only, much later, as a model
that remembers the conversation differently than it happened.

The lock and the run are held for the whole iteration, which is the awkward part of streaming
through a durable session. A consumer that walks away — a disconnected browser, an exception
upstream — would otherwise leave the run open until the lock TTL expired. PHP runs a
generator's `finally` when it is destroyed, so the run is closed on that path too and the
partial turn is **recorded rather than discarded**: a conversation missing the half the user
already watched stream past is the worse outcome.

### Run steps for a UI

`streamSteps()` takes the same arguments as `stream()` and yields `Prism\Harness\Steps\RunStep`
values instead: the run's thinking, text, tool calls and results, approval requests, errors and
step boundaries, each tagged for a client to render.

```php
foreach ($session->streamSteps('Refactor the billing job', context: RunContext::metadata(turnId: $turn, actor: $userId)) as $step) {
    $step->toArray(); // contractVersion "g282.1", runId, parentRunId, rootRunId, turnId, seq, at, type, ...
}
```

- `seq` counts from 1 per run with no gaps; render in that order.
- A tool call carries `startedAt`. Its result carries `ok`, `result` or `error {code, message}`,
  `refused`, `durationMs` and `durationExact`.
  - `refused` is true for an expected refusal: a denied approval, the mode's allowlist, tool
    authorization, or a gate. A tool that threw is `ok: false, refused: false`.
    So is an approved call that a message held back right before its start: its code is
    `tool_failed` too, and its `message` says that it was not run.
    A call that may already have run is `ok: false, refused: false` with the code
    `tool_outcome_unknown`, also when a person denied it later. Check whether the work was
    done before you repeat it.
  - `durationExact` is false when the step made several tool calls (core runs a step's tools
    before yielding any result) or the tool ran while resuming an approval. The duration is
    then an upper bound.
- An `error` step's message is a fixed generic text. The provider's own message can contain URLs
  or keys and is not passed on.
- `RunContext::metadata()` sets `turnId` and `actor` without changing how the run executes.

`stream()` is unchanged. To also receive every step as a `RunStepped` Laravel event, set
`prism-harness.step_events` (`HARNESS_STEP_EVENTS`) to true. It is off by default because steps
carry tool arguments, results and model text, and any app that records or broadcasts all events
would otherwise capture them.

### Streaming an approval

`streamDecision($decisions, $context)` records every decision in the thread when the stream
starts, inside the session lock. It then resumes the run and streams it. `approve()`, `deny()`
and `decide()` record at the call, before they wait for the session. A stream nobody iterates
records nothing, a denial included. When another request holds the session, the denials are
recorded before `SessionLocked` is thrown, and the running request can read them. No approval
is recorded. The exception's `denied` lists the approval ids of the denials. Send the same
list again once the session is free.

A decision can come too late: its call has started or has a result, or the conversation went
on without it. `ApprovalNotPending` is then thrown, whichever session method took the decision;
`record()` stores a denial of an earlier question without an error. No
approval of that list is recorded, and every denial given in time is. `notRecorded` holds the
reason for each decision that was not recorded, `denied` the approval ids of the denials that
are. A denial already recorded, and an approval sent again after its call ran, are not refused.
An approval that was recorded earlier and is sent again beside a refused decision is in neither
list: it still stands, and its call can still run.

An approval for a step in which two calls share an id or two questions share an approval id, or,
except on Gemini, Vertex and Ollama, in which a call uses the id of an earlier step's call again, is
refused with `ApprovalNotPending` too. Call `send('')` to go on.

Text you send with the next turn does not stop an approved call, and neither does a system message
your application records. A user message or an assistant message your application records does. When
such a message is stored after a step before its approved call could run, the call does not run. An
approval that an earlier version stored, for a step that an earlier version or your application
stored, and one your application stored with `record()` for a step it also stored with `record()`,
does not run its call either, unless it is given again before
the next turn starts. First check that the tool has not already run. The turn that starts closes the
call, and the model reads that it may have
run. A turn that is refused at its start, because it is cancelled, out of time or out of steps,
leaves such an approval open. Several such approvals are given again as any others are answered, in
one call (see [Approvals](#approvals)). When a run is going on while the message is stored, and when
an approval was not given again, the harness dispatches `ApprovalNotCarriedOut` for each call it does
not run; the event can also name a call that then runs (see [Known limits](#known-limits)). Once the
call is closed, a decision is refused with `ApprovalNotPending`; to run it, let the
model ask for it again.

A message recorded after a call has started does not stop that call. To stop a call that has
not started, deny its approval. The denial is stored at once, also while another request holds
the session. `deny()` then still throws `SessionLocked` when it cannot continue the run.
`record()` with a message throws `SessionLocked` there too, but stores nothing. A denial that
comes after its call has started throws `ApprovalNotPending`.

The first step for each decision is
`decision_recorded` (`approvalId`, `verdict`, `reason`, `actor`); then the run's steps follow,
continuing its `seq`. Because decisions are saved before any tool runs, a stream dropped after
it started neither loses nor repeats one. On resume the harness runs the approved calls that have no
stored result and no stored start (see [Known limits](#known-limits)). The resumed run dispatches
`RunResumed`, not a second `RunStarted`.
`actor` comes from your `RunContext`, never from the model.

## Structured turns

When the answer is a document rather than prose, hand the turn a schema:

```php
use Prism\Prism\Schema\{ArraySchema, ObjectSchema, StringSchema};

$schema = new ObjectSchema('plan', 'A proposed plan', [
    new StringSchema('title', 'What the plan is called'),
    new ArraySchema('steps', 'What to do', new StringSchema('step', 'One step')),
], requiredFields: ['title', 'steps']);

$response = $session->sendStructured('Plan the release', $schema);

$response->structured();   // ['title' => 'Ship it', 'steps' => ['write', 'test']]
$response->text();         // the document as the model wrote it
```

It is the same run as `send()` — the mode's system prompt, its tools, the step
budget, the lock, the events — asking the provider for structured output.

**The thread keeps the text, with the parsed object beside it.** The assistant
message is the raw document, and `structured` rides along in the message's
metadata. A later turn replays the conversation as messages and reads the text,
so a thread that contains a structured answer reads like any other — the same
argument `stream()` makes about a transcript that differs by request shape.

**A document that misses the schema is refused, not repaired.**

```php
use Prism\Harness\Exceptions\StructuredSchemaViolation;

try {
    $plan = $session->sendStructured($brief, $schema)->structured();
} catch (StructuredSchemaViolation $violation) {
    $violation->code();       // structured_schema_violation, or structured_unreadable
    $violation->problems();   // every way it missed, not the first
    $violation->document();   // what the model actually said
}
```

Nothing is coerced, nothing is trimmed to the fields that fit, and the result is
never an empty document. An empty plan settles a batch as `done`, which reads
exactly like a considered answer of "nothing to propose" — the failure this
refusal exists to prevent. The exchange is still recorded, and the run is marked
failed: a thread that omits the answer it did not like cannot explain the retry
sitting next to it.

A structured turn cannot wait. When one of its tool calls waits for an approval or for your
application, `sendStructured()` ends with `StructuredSchemaViolation` and the code
`structured_unreadable`, also when the reply holds a document. `problems()` is then empty, also when
the document misses your schema. Give such a turn a mode whose tools need no approval.

In a step that harness 0.26.12 or later stored, an approval your application stored with `record()` is
used by the next `send('')` or `stream('')`. A `sendStructured('')` without a time limit, a cost limit
and subagents can leave such an approval unused on Azure, DeepSeek, Groq, Ollama, OpenAI's chat
completions, Qwen, xAI and Z: the turn then answers and the call does not run, not in a later turn
either. The call can still run there, for example when a system message stands behind its step. Use
`send('')` to run it. When the call did not run, the model reads
`Tool call was not run because a message followed its approval`. To run the call, let the model
ask for it again.

The check reads the schema's own JSON Schema, so a `RawSchema` is held to the
same terms. It checks declared types, required keys, enum members, array items,
and — where a schema closes itself — keys nobody declared. It does not read
`$ref`, `allOf`, `oneOf` or the numeric and string facets; what it cannot read,
it passes, rather than reporting a constraint it did not actually check.

## Failed model steps

An `Error` or `Unknown` finish marks the run failed. In a cost-capped stream,
an error event or missing final usage also ends the run: no further model call
is made, and unanswered tools are recorded as refused. Pending approvals from
that failed step cannot execute on a later `approve()`.

A run whose provider step failed now ends with `FinishReason::Error` or
`FinishReason::Unknown` instead of `Stop`; pending approvals from that step are
refused. Raw provider stream events and existing cost settlement remain available.

## Attachments

A turn can carry media alongside its prompt, on `send()` and `stream()` alike:

```php
use Prism\Prism\ValueObjects\Media\Image;

$session->send('What is wrong with this layout?', null, [
    Image::fromBase64($request->string('screenshot'), 'image/png'),
]);
```

Attachments are stored in the thread with the turn and replayed on later turns. Each one
must be an `Image`, `Document`, `Audio` or `Video` that carries something to send: its bytes
(`fromBase64()`, `fromRawContent()`, `Document::fromText()`), a provider file id, or document
chunks.

**Refused, with an `UnacceptableAttachment` that names the problem:**

| Code | When |
|---|---|
| `attachment_by_reference` | built from a URL, or from a local or storage path |
| `attachment_not_media` | anything other than those four media types |
| `attachment_empty` | no bytes, no file id and no chunks |
| `attachment_without_prompt` | attachments with an empty prompt |

**A URL or a path is refused even when you trust it.** A URL taken from request input is
somebody else's choice of address, and a path's contents would go to a third-party model.
`fromLocalPath()` and `fromStoragePath()` read the file when they're called, so refusing here
cannot undo that read. What the refusal stops is those contents being sent onwards. For a
file your application stored itself, read it and attach the bytes.

The refusal happens before a run starts, so a refused attachment leaves no run, no events and
nothing in the thread.

Whether a *provider* accepts a given attachment is still the provider's rule. OpenAI, for
example, does not take document chunks.

## Provider options per mode

A mode can pass options to the provider on every run, through Prism's `withProviderOptions()`:

```php
'modes' => [
    'overseer' => [
        'system_prompt' => '...',
        'provider_options' => [
            'thinking' => ['type' => 'adaptive'],
            'effort' => 'medium',
        ],
    ],
],
```

That is Anthropic's adaptive thinking, which current Claude models require. They refuse
`['thinking' => ['enabled' => true, 'budgetTokens' => 4000]]` with a 400; that shape is for
older models only.

The keys mean whatever the provider says they mean. The harness passes them through
unchanged. A value that is not a map of option names is refused when the mode is resolved,
rather than running without the option you believe is on.

Extended thinking survives a stored thread: the signature Anthropic needs on a later tool-use
turn is recorded with the assistant message and replayed with it.

## Voice

Press-to-talk: one utterance in, one answer out, against an ordinary session.

```php
$reply = (new VoiceExchange)->exchange($session, Audio::fromBase64($base64, 'audio/webm'));

$reply->heard;   // the transcript — what the model was actually asked
$reply->text;    // the answer
$reply->audio;   // the answer spoken, or null when the turn produced no prose
$reply->empty;   // true when nothing was heard, and no turn was spent
```

**The thread stores the TRANSCRIPT, not the audio.** A transcript is what
replays to a model, what a human reads back, and what compaction operates on;
minutes of PCM in the message table would be unreplayable by anything but the
original provider. Keep the recording yourself if you need it — the harness
cannot decide for you whether it is evidence or a liability.

**An empty transcript is not a turn.** Silence, a mis-fired button and a dead
microphone all produce `""`, and sending that would bill a turn answering
nothing and leave an empty user message in the thread for ever. You get
`empty: true` instead, so you can say "I didn't catch that" rather than leaving
the user to wonder why the agent replied strangely.

### Audio the harness would have to fetch is refused

`Audio` can be built from inline bytes, from a path on disk, or from a URL, and
those are one method name apart:

```php
$voice->transcribe(Audio::fromBase64($request->string('audio'), 'audio/webm'));  // fine
$voice->transcribe(Audio::fromLocalPath($request->string('path')));              // file read
$voice->transcribe(Audio::fromUrl($request->string('url')));                     // SSRF
```

A browser microphone produces the first. **So the other two are refused**, with
`UnsafeAudioSource` (code `unsafe_audio_source`).

What that buys is not the same in both cases, and the difference is worth
knowing before you rely on it:

- **A URL is stopped outright.** `fromUrl()` is lazy — nothing is fetched until
  the request is built — so the refusal means the request is never made.
- **A path is stopped one step late.** `fromLocalPath()` and
  `fromStoragePath()` read the file *inside the constructor*, in your code,
  before the harness is called. That read cannot be prevented from here. What
  the refusal stops is what turns a read into a breach: the bytes being
  uploaded to a transcription provider, and the file coming back to the caller
  as text.

Transcribing a recording your own application wrote is legitimate, so it stays
available behind a flag that says so:

```php
new VoiceExchange(allowReferencedAudio: true);
```

That flag is an assertion about where the audio came from. It is off by default
because only the caller can make it.

### One thing this package cannot fix for you

When a provider call fails, the exception's trace holds `VoiceExchange`'s own
frames, whose argument is the `Audio` — by then holding the decoded bytes. With
`zend.exception_ignore_args=0`, PHP records frame arguments, and an error
reporter that walks them (Flare and Sentry both do, by reflection) can put **a
voice recording in an application log**.

It cannot be closed here: a method taking an `Audio` has the `Audio` in its
arguments, and rethrowing something tidier only builds the replacement inside
the same frame. That was measured, not assumed — Prism's own frames are clean,
and a test pins both halves so a future version that starts carrying the
payload deeper fails the suite. Two things do fix it, and both are yours:

- **`zend.exception_ignore_args=1`** strips frame arguments entirely. This is
  what `php.ini-production` ships — but a PHP with no ini file at all has it
  OFF, so "we never changed it" is not the safe answer.
- **Scrub `Prism\Prism\ValueObjects\Media\Audio` in your error reporter**,
  which also reaches the protected `rawContent`, not just the public `base64`.

`SummarisingCompaction` has the same shape with a conversation transcript in
scope rather than a recording, and the same two remedies apply.

Not a live duplex stream, and deliberately not pretending to be one. Continuous
bidirectional audio with barge-in is built on a provider's realtime socket and
is a different product; a caller would otherwise discover the difference from
latency rather than from the type.

## Approvals

A tool that must stop and wait for a human is declared **per mode**, because the same tool is
not equally consequential everywhere — `execute_op` against a scratch project is routine and
against production is not, and the tool cannot tell which it is in:

```php
'benchmark' => [
    'tools' => ['workspace_read', 'workspace_write', 'workspace_delete'],
    'requires_approval' => ['workspace_delete'],   // '*' gates everything
],
```

```php
$response = $session->send('Clean up the failed run');

if ($response->awaitingApproval()) {
    $session->decide(array_map(
        fn (ToolApprovalRequest $pending) => new ToolApprovalResponse($pending->approvalId, approved: true),
        $response->pendingApprovals(),
    ));
}
```

A single pending call can be answered with `$session->approve($pending)` or
`$session->deny($pending, 'not on production')`. Answer several in one `decide()` or
`streamDecision()`: a decision on one of several open questions starts a run, and that run closes
the rest. The model then reads for each of them that no answer was given, and a later decision on
it is refused with `ApprovalNotPending`.
When your application stored the step itself, the model reads instead that an unanswered call may have
run, if the session's mode offers its tool without an approval.

`approve()` takes only `true`, `1` or `"1"` as a yes. Any other value, the text `"true"` included, is
stored as a no. Check the value of a form or a request yourself before you hand it over.

**The decision is a row, not a promise.** It is recorded in the thread, so the approval a
person grants this morning is readable by whichever worker resumes tonight — a different
process, possibly after a deploy. That is the whole reason the durable slot is guarded.

Prism **denies by default** when it finds no response for a pending request, so a lost or
unanswered approval fails closed rather than executing. And `awaitingApproval()` is **not a
failure**: a caller that treats it as one will retry, and retrying discards the half-executed
action somebody was asked to authorise.

When the process stops while a tool that needs no approval is running, nothing says that the call
was started. The next turn can run it again. Let such a tool check for itself whether its work is
already done, or have it ask for approval: the start of an approved call is stored before it runs.

Do not call the session inside a database transaction of your own: if it is rolled back, the stored
start of an approved call is lost, and the call can run again. Call it after the commit.

## Events

`RunStarted`, `RunFinished` and `RunFailed` are ordinary Laravel events — broadcast them over
Reverb, queue them, or ignore them.

They are deliberately **not telemetry**. Telemetry is observability: sampled, droppable, read
by whoever is debugging. These are interface — an application builds UI on them, so they carry
a stability guarantee telemetry never will. `RunFinished` states `awaitingApproval` outright
rather than leaving a listener to infer it from a finish reason, and `RunFailed` carries only
the **class** of the exception, because a provider message can contain a request URL with a key in it
and an event may end up on a screen.

When a turn ends with an error, `Prism\Harness\StartedToolCalls::of($error)` gives one sentence
that names the tool calls the turn had started, or `null` when it had started none. `RunFailed`
carries the same sentence as `startedToolCalls`. The error's own message does not hold it. The
names and ids in it are the model's: show them to a person as plain text.

Recovering a thread dispatches `StepMarkedUnreplayable` for each step it marks, and
`RecoveryRowIgnored` reports a recovery-shaped row the harness does not honour (see
[Steps that cannot be replayed](docs/recovering-threads.md)). When a call that ends this way was
approved and had no result, `ApprovalNotCarriedOut` names its approval: the approval no longer
runs the call, and `result` says whether the call may already have run. The event can also name a call
that then runs (see [Known limits](#known-limits)). An approved call can also end
without a run and without this event, for example when its tool is no longer offered or no longer asks
for approval, when a permission check refuses it, or when your application stores a user message, an
assistant message or a step with `record()` while no run is going on. What became of such a call is
stored as its result in the thread, and the model reads it there.

Every event carries `run_id`, `parent_run_id` and `root_run_id` — the same identifiers on the
stored rows — so an existing live stream can be joined to this record without adopting it.

## Checking your configuration

```
php artisan harness:doctor
```

Resolves **every** mode, not the default one. Each check here mirrors a refusal that already
happens at runtime, and the refusals are correct but late: a mode nobody has entered yet keeps
its broken subagent reference until someone switches to it, and the first person to find out
is a user mid-conversation. It also reports what a mode can actually reach — a `['*']` mode is
printed as *all registered tools*, because "1 tool" is a true number and a false report.

## Subagents

A nested run, reached through a tool, with authority it was **given** rather than authority
it inherited. Declared per mode — a mode that names no subagents cannot spawn one:

```php
'modes' => [
    'designer' => [
        'system_prompt' => 'You author and revise Compass Ops.',
        'tools' => ['read_op', 'write_op'],
        'max_steps' => 12,
        'subagents' => [
            'run_op' => [
                'description' => 'Test-run an Op and report what happened.',
                'mode' => 'op_runner',   // the child's authority, not the parent's
                'max_steps' => 4,
                'max_cost_usd' => 0.25,
                'max_output_tokens_per_call' => 2048,
            ],
        ],
    ],
    'op_runner' => [
        'system_prompt' => 'You run one Op and report the outcome.',
        'tools' => ['execute_op'],       // deliberately NOT the designer's tools
        'max_steps' => 4,
    ],
],
```

The parent then calls `run_op` like any other tool. A subagent whose task is empty does not start,
and the parent's model reads that. Four things are true of that call, and
each is there because the obvious implementation gets it wrong:

**The child gets its own session and thread.** A run holds its session lock for its whole
duration, and neither store's lock is reentrant — a child resolving the *parent's* address
would be refused instantly, since `lock_wait` defaults to `0`. So the child resolves
`{parent scope}::sub::{name}` instead. The lock is not made reentrant on purpose: a
reentrant lock would let a child mutate parent state mid-run, which is the one thing the
lock exists to prevent. The child's thread is linked back by `parent_thread_id`, and every
message carries the `run_id` that wrote it.

A subagent works for the same participant, actor and agent as its parent, in the mode its
declaration names. It does not take over the provider and model the parent session set with
`usingProvider()` and `usingModel()`: it uses those set on its own session, otherwise the
configured ones. To choose them, set both on the subagent's session,
`{parent scope}::sub::{name}`; they are lost with that session's short-lived state.

**Budgets nest; they do not reset.** This was the open question, and it has one defensible
answer. A parent bounded at 8 steps that may spawn children each entitled to a fresh 8 has
no bound at all — it has a bound per node in a tree whose width it also controls. A child
receives the *smaller* of what it declares and what the tree has left, and its spend lands
in the parent's account.

A limit that is not a usable number stops the run with `InvalidArgumentException` before anything is
sent. This holds for `max_cost_usd`, `max_seconds`, `max_steps_ceiling` and
`max_output_tokens_per_call` under `prism-harness.agent`, for the limits of a subagent, and for a
`RunBudget` your code builds. Negative numbers and a part of a step are refused too. Null and an empty
text set no limit; a subagent then gets 8 steps. A number given as text is read as that number, and a
part of a second is cut off.

`send()`, `sendStructured()` and `stream()` charge a shared tree's step before
the provider call, so a tool that starts a child sees the parent's current step
already spent. A child admitted after four of six tree steps can make at most
two calls. Cancellation or expiry prevents the next call; a failed or abandoned
request still consumes its admitted step.

For explicit `RunContext` calls and modes declaring subagents, uncapped runs use
one core generation per provider call to enforce that boundary. Core telemetry
therefore has one generation span per call in these trees. Ordinary uncapped
sessions without a context or subagents retain their existing wire sequence and
generation grouping. Cost-capped calls retain their existing reservation and
observer accounting. A run with `max_seconds` also uses one core generation per provider
call, `stream()` included, because the time is checked before each of them and before each
approved call: core telemetry has one generation span per model call there.

**A child's output is data, never instructions.** An ordinary tool returns a value its
author chose; a subagent returns free text a model wrote, possibly after reading untrusted
input, and it arrives where the parent has been reading its own instructions. So it comes
back as a JSON envelope: the model-authored text confined to `content`, attributed to the
child run, behind an explicit note that it is material and not a directive. That is not a
guarantee — it removes the free win of splicing model output into an instruction stream
unmarked.

**The result names its outcome.** `completed` / `exhausted` / `cancelled` / `denied` /
`failed`, with `retryable` stated. A parent that could only see
"worked or didn't" would retry what was refused on purpose and abandon what merely broke.

When a subagent stops to wait for a person's yes, its outcome is `completed` and the parent's model
is not told that a call waits. That call has not run. Calling the subagent again closes that question
without an answer, unless the yes was already stored.

Cancellation is cooperative: PHP cannot interrupt a tool already executing, so the in-flight
call finishes. Pretending otherwise would discard a half-executed action — the exact loss the
durable slot exists to prevent. No further call of the same reply starts, and the next step is
refused. The same holds when `max_seconds` is over. The model reads which calls did not run. An
approval of a call that was not started stays.

### Hard per-call cost budgets

An active `maxCostUsd` makes the harness drive one model call at a time on `send`,
`sendStructured` and `stream`. Before each call it reserves the worst-case model cost:
the input token upper bound at the highest applicable input/cache-write/cache-read price,
plus `maxOutputTokensPerCall` at the output price. Settled cost and all open reservations
count against admission, so a subagent cannot spend its parent's in-flight allowance.
The next call is refused if it would cross the cap; completed calls remain in the ledger
and transcript, and the run fails with reason `budget`.

Approved pending tools are resolved through core before estimating the resumed input.
Their results are stored before admission, so a result that makes the next call too
expensive remains durable, and a retry reads it. Streaming preserves the
resolution events in order, yielding them after that write and before model events.
Pass the same owner-held context to approval resumes: `approve($approval, context: $page)`,
`deny($approval, context: $page)` or `decide($decisions, context: $page)`. As with `send`,
omitting a per-run context uses the configured root budget.

**Existing cost-capped configurations now require prices and an output-token ceiling.**
Uncapped runs retain the existing core tool loop and need no price. An explicit output
ceiling is also forwarded on uncapped runs; leaving it unset preserves default requests.

Configure trusted prices under `prism-harness.pricing`, keyed by provider and exact model
identifier. The package supplies no default model prices. A `RunContext` can override a
model's whole price entry; child contexts inherit those overrides.

```php
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;

// Your configured provider/model, not values selected by the model or browser.
$prices = [$provider => [$model => [
    'inputPerMTok' => 2.0,        // USD per million ordinary input tokens
    'outputPerMTok' => 10.0,
    'cacheWritePerMTok' => 2.5,   // optional; otherwise ordinary input price
    'cacheReadPerMTok' => 0.1,    // optional; otherwise ordinary input price
    'toolOverheadTokens' => 286, // configured provider-added tool system prompt
    'imageTokenBound' => 8000,   // your conservative bound per image, if images are allowed
]]];

$build = RunContext::root('build-'.$buildId, new RunBudget(
    maxSteps: 100,
    maxCostUsd: 10.0,
    maxOutputTokensPerCall: 4096,
), pricing: $prices);

// Create one child allowance per page, sharing the build's cumulative ledger.
$page = new RunContext(
    ledger: $build->ledger,
    budget: (new RunBudget(12, maxCostUsd: 1.0, maxOutputTokensPerCall: 2048))
        ->nestedWithin($build->budget, $build->ledger),
    pricing: $build->pricing,
    observer: $build->observer,
);
$session->send('Build this page', context: $page);
$session->sendStructured('Describe this page', $schema, context: $page);
foreach ($session->stream('Revise this page', context: $page) as $event) {
    // Consume the entire generator: each model call yields its original events.
}
```

Use a `$0.25` child allowance for a cheaper page lane by setting `maxCostUsd: 0.25`.
Keep the same root ledger across pages: creating another root starts a new account.
The ledger is the existing in-memory run-tree account, not a durable billing database;
the host owns account persistence and coordination across workers. Child output-token
ceilings can narrow, never raise, the parent's ceiling. Config-based budgets use
`max_output_tokens_per_call` (under `prism-harness.agent` or a subagent declaration).

Harness requires Prism core `^0.156.3`.
The input bound counts UTF-8 **bytes** of the configured provider's projected JSON
request, plus 64 tokens per message/tool for framing. Anthropic and OpenAI projections
include the actual message mapping, tools, provider options and structured instructions.
Stored replay shadows and tool-result arguments that are absent from the payload do
not count again. Thinking, signatures and other content on the wire remain counted.
This is a conservative byte bound, not a tokenizer estimate; no token-counting network
request is made.

When a provider has no projection, or core reports that approval resolution makes
projection unavailable, the original stored-message bound applies. Capped harness
calls resolve and persist approvals before computing the bound. Unexpected projection
or JSON encoding failures refuse the call before transport.

Images add the configured `imageTokenBound`. On Anthropic and OpenAI projections,
inline image base64 matched once, in order, to an image part is excluded from the
text byte count. JSON framing and data-URI prefixes remain counted, as does identical
base64 appearing as text. URL/file-id images, unmatched inline data and unknown
projectors retain their complete byte count plus the image charge.
Documents, audio and video are refused
under a cap. Tools require `toolOverheadTokens` because their hidden provider system
prompt is absent from the request text. Provider toolsets require
`serverToolOverheadTokens` keyed by their exact type; hosted MCP input is refused.
These are trusted upper-bound assertions; prices and bounds must cover the selected
provider/model configuration.

A price entry may also have `multiplier` (default `1.0`) and an ascending `tiers` list.
Each tier contains `aboveInputTokens`, `inputPerMTok`, `outputPerMTok`, and optional
cache prices. Admission selects rates using the input upper bound; actual accounting
uses reported ordinary input plus cache reads and writes. A tier begins strictly above
its threshold. The multiplier applies to every token-priced category. For example:

```php
'multiplier' => 1.1,
'tiers' => [[
    'aboveInputTokens' => 100000,
    'inputPerMTok' => 0.50, 'outputPerMTok' => 2.50,
    'cacheWritePerMTok' => 0.625, 'cacheReadPerMTok' => 0.05,
]],
```

OpenRouter pricing uses `'billing' => 'reported-complete'` by default; set that flag
explicitly when configuring its models. A finite nonnegative reported cost is trusted
only when `additionalContent['openrouter_billing']['complete'] === true`. Incomplete
evidence or a missing total charges the reserved maximum, with no token-price fallback.
An explicitly complete zero total remains free. This requires Prism core 0.135.0 or later,
which includes the router charge and reported BYOK upstream estimate in the call total.
Configure conservative rates, bounds and any multiplier to cover router fees as well as
inference; the harness does not discover or guess those prices. Other providers may opt
into the same evidence policy with the flag. Unknown modes and an attempt to disable it
for OpenRouter are refused as `budget_unpriced`.

For streaming calls this policy requires exactly one complete `StepFinishEvent` PHP
object and a final `StreamEndEvent` with valid total usage, because each capped request
uses `maxSteps(1)`. The facts are read before serialization and are absent from SSE.
Missing or duplicate finishes retain the full reservation. A normally completed call
with incomplete accounting still has `outcome: completed` and `usageKnown: false`.

For other pricing policies, the provider-reported `usage->cost` is authoritative when supplied;
otherwise the ledger charges ordinary input, cache reads/writes and output at that
call's configured tier and multiplier. Reasoning tokens are already included in
completion tokens. On failure or stream abandonment, the reservation is released and
known usage charged. If usage is unavailable, the ledger charges the reserved worst
case and subsequent calls may use the remaining allowance. Usage counts as unavailable
when a provider reports no input tokens and no cost (a placeholder, not a free call), and
for a stream that emitted an error, never ended, or ended with `Error` or `Unknown`:
output generated before such a stream stopped may not be in its reported usage. Legacy whole-run accounting
without a reservation still records unknown spend separately and prevents further
capped spending. Consume a stream in full to persist its completed messages; abandoning it
keeps completed earlier calls and the user's prompt, as with the existing collector.

`RunNotPermitted::code()` distinguishes these refusals:

| code | cause |
|---|---|
| `call_budget_exceeded` | the next call's worst case cannot fit |
| `budget_unpriced` | missing or invalid provider/model pricing |
| `budget_unbounded_output` | no positive per-call output ceiling |
| `budget_input_unbounded` | unsupported media or missing image/tool overhead bound |
| `budget_compaction_unmetered` | model-based summarising compaction is configured |
| `budget_observer_uncapped` | a cost observer was supplied without a hard cap |
| `call_refused_by_host` | an observer's admission callback threw without a valid host refusal code |

`SummarisingCompaction` can bill before admission, so a capped run refuses it before
reading the history. Free compaction remains supported; uncapped compaction is unchanged.
Application-supplied compaction and tool callbacks are trusted extensions. Their own
model calls or external billing outside the harness are not metered by this ledger.

### Projected image formats and diagnostics

With Prism core 0.144, decorators can forward
`Prism\Prism\Contracts\DescribesProjectedPayload::projectedPayloadFormat()` alongside
`projectPayload()`. Recognised formats are `anthropic-messages`, `openai-responses`
and `openai-chat-completions`. The format only identifies where image blocks can
appear: every discounted value must still exactly match a charged inline image,
including its MIME type, semantic user position and ordering. Other bytes remain
in the conservative bound.

A declared `null` or unknown format keeps the complete projected byte bound.
Providers without the interface use the existing native Anthropic/OpenAI class
checks, including on core 0.143. A declaration without a projection has no effect.

`CallBudget::estimate($request, $provider, $mode)` returns an immutable
`CallBudgetEstimate` containing `inputTokenBound`, `worstCaseUsd` and `diagnostics`
from one projection. Existing `inputTokenBound()` and `worstCase()` signatures and
return types are unchanged. A projected request carrying inline images with no
recognised format receives
`CallBudgetDiagnostic::ProjectedImageFormatUnknown`
(`projected_image_format_unknown`). This diagnostic retains the full bound; it
does not itself refuse a call. Normal pricing and budget limits still apply.
URL/file-id images and requests without a projection do not produce this reason.
Diagnostics contain fixed enum cases, never provider-supplied format strings or
request content.

### Host cost reservations across workers

For a durable account shared across workers, implement `Prism\Harness\Contracts\CallCostObserver`:

```php
use Prism\Harness\Contracts\CallCostObserver;
use Prism\Harness\Exceptions\CallRefused;
use Prism\Harness\Subagents\{CallReservation, CallSettlement, RunContext};

final class AccountCosts implements CallCostObserver
{
    public function reserving(CallReservation $call, RunContext $run): void
    {
        // Atomically reserve $call->worstCaseUsd in your account, keyed by $call->callId.
        // Throw new CallRefused('account_exhausted') if your account cannot admit it.
    }

    public function settled(CallSettlement $call, RunContext $run): void
    {
        // Replace that reservation with $call->chargedUsd, using the same callId.
    }
}

$run = RunContext::root('build-'.$buildId, $budget, pricing: $prices,
    observer: app(AccountCosts::class));
$session->send('Build this page', context: $run);
```

The harness first admits and reserves in memory, then calls `reserving`, then makes the
provider request. This applies to every capped text, structured and streaming call, including
`approve`, `deny` and `decide` continuations. Approved tool results are resolved and stored
before admission. A reservation carries a fresh 128-bit random hex `callId`, `provider`, `model`,
`worstCaseUsd`, `kind` (`text`, `structured`, `stream`) and `diagnostics` (a list of
`CallBudgetDiagnostic` cases, empty by default); it contains no prompt or tool content.

Any throwable from `reserving` refuses the call with zero provider requests, releases the
in-memory reservation without charging it, and does not invoke `settled`. `CallRefused` accepts
only lowercase codes matching `[a-z][a-z0-9_]{0,63}`; the resulting `RunNotPermitted::code()`
returns that host code. Other throwables become `call_refused_by_host`, preserving the original
exception as the previous cause. If the host partially reserved funds before throwing, it must
roll back its own transaction.

After each admitted call the ledger settles first and `settled` fires exactly once, with
`outcome` (`completed`, `failed`, `abandoned`), optional original `usage`, and `usageKnown`.
`completed` is a call that ended normally. `failed` is a provider exception, or a stream that
was read to its end but did not end normally: an error event, a truncated stream (reported by
Prism core 0.134.0 and later as `incomplete_stream`), or an `Error`/`Unknown` finish.
`abandoned` is a stream the consumer stopped reading before its end. Either way the charge is
the reserved maximum, but only `failed` says the provider failed: if your code throws as soon
as it sees an `ErrorEvent`, keep reading the stream to its end first, then throw.
`chargedUsd` is exactly this call's ledger charge: valid reported cost, token-derived cost,
or the reserved maximum when usage cannot establish cost. `usageKnown` indicates that a usable
cost was derived from usage. A throwing `settled` callback propagates; the ledger charge and
completed transcript remain. Hosts should make durable settlement idempotent by `callId`.

`RunContext::forChild` inherits the observer. It is also retained by the shared ledger, so a
directly constructed child cannot drop or replace the tree's selected observer. The optional
`prism-harness.cost_observer` config names a container-resolved observer class for contexts
without one; an explicit per-run observer takes precedence. The shipped default is `null`.
An observer on an uncapped run is refused as `budget_observer_uncapped` before any provider
request. Use a hard cap even if its limit is large.

Observers are trusted host code; their own model calls and billing are not metered. A killed
worker cannot run `settled`, so hosts must expire or reconcile stale durable reservations.
The observer does not turn the in-memory ledger into a distributed account by itself.

## Task lists

An agent given a goal has to keep working across many requests until the goal is met. It
needs a list of what remains, and that list has to survive the request, the worker, a crash
and a deploy.

```php
$tasks = $session->tasks();

$tasks->add('Draft the summary', 't-1');
$tasks->add('Check the figures', 't-2');

while ($tasks->pending() > 0) {
    $task = $tasks->claim($workerId);   // one atomic call

    if ($task === null) {
        break;                          // someone else holds what is left
    }

    $result = $session->send($task->instruction());

    $tasks->release($task, $workerId, TaskOutcome::Done);   // the APPLICATION decides
}
```

`release()` takes the **worker**, not just the task. Without it, any caller
holding a source can close any task in the list — including one another worker
is halfway through, which happens with no adversary involved: a worker whose
lease lapsed mid-task finishes, releases, and overwrites the claim of whoever
legitimately reclaimed it. The check lives on the source rather than in any one
caller, so a queued job and an HTTP route get the same guarantee the completion
tool does.

**No task model, no schema, no migration.** What a task *is* differs for every consumer and
is not this package's to decide. Two contracts — `AgentTask` and `AgentTaskSource` — and two
adapters: the store-backed list above, and `Concerns\IsAgentTask`, which makes a consumer's
own Eloquent model an `AgentTask` with conventional column names and a one-method override
per column.

**Four states, and no others:** `todo` → `claimed` → `done` / `failed`, plus `claimed` →
`todo` when a lease expires. Each edge is a pinned decision:

| | |
|---|---|
| `claim()` is **one** call | Read-then-mark as two calls is the race the design exists to prevent — both workers see the row free, both write their name, both succeed. |
| A claim carries an owner **and** an expiry | Five minutes by default. This is what makes a dead worker recoverable. |
| `claimed` is written **before** the work begins | So "started and died" is distinguishable from "never started". |
| An expired claim returns to `todo`, **never** `failed` | A worker dying is not the task failing; conflating them burns a retry that never ran. |
| `done` and `failed` are terminal | Re-releasing one is an error, not a silent no-op. |
| Order is **insertion order** | Nothing errors when ordering changes — the agent just does the work in a different sequence. |

### The agent cannot mark its own task complete

If the model can set its own task to `done`, "run until the goal is met" quietly becomes
"run until it decides it is met" — and a run that has stalled ends by declaring victory.

So `release()` is called by the **application**, from evidence. A consumer that wants the
agent to close its own tasks registers `Tools\TaskCompletionTool`, which refuses unless the
tool authorizer is enabled **and** a `harness.tool.call` policy allows that specific call.
An offer-time policy alone is not enough on purpose: a host that trusts an agent with tools
in general has not been asked about self-completion, and silence must not read as consent
for the authority that decides whether a run is finished. The tool is bound to one worker
and refuses any task that worker is not holding.

### Extending a lease, without inventing a second limit

A worker may push its own lease out while it still holds it, bounded by the run's remaining
`RunBudget` — cost, steps, wall-clock and cancellation, read through
`RunLedger::exhaustion()`. Unbounded self-extension is how a wedged worker holds a task
forever, and a fresh timeout here would be a second spelling of a limit the package already
has. Extension therefore stops exactly when the run does.

### An unreadable SQL lock expiry means wait, not take

This SQL store's expiry-completeness rule is separate from the ports' file-lock
protocol: **a SQL lease is reclaimed only when its expiry can be shown
to have passed.** An expiry that is absent, empty, or not a complete date-time is
not evidence of anything, and the row is left alone — the caller waits and gets a
`SessionLocked`, which is loud and recoverable.

The failure this prevents is not a parse error. **Every prefix of a timestamp is
an earlier timestamp**, so a value truncated by a torn write does not fail to
compare — it compares as long ago, and the sweep deletes a lock somebody is
actively holding. Both ports of this package shipped that bug in their file
stores; here the expiry is a column written by one statement, and the
completeness check is what closes the remaining gap.

The TS/Python file stores now follow [decision0022](https://github.com/Particle-Academy/prism-parity/blob/main/docs/decisions/0022-local-file-lock-ownership.md).
They publish a complete nonce-bound owner directory, compare established native
identity before probing a PID, and never treat TTL expiry as death proof.
Legacy timestamp files require explicit maintenance and all old workers must
stop before that protocol upgrade. A terminator alone is not a recovery grant.

### A lease is refused, never quietly adjusted

`lease_seconds` is refused — with the code `task_lease_invalid` — when it is
zero or negative, **and when it is fractional**. Both are one rule: a
configuration that silently becomes a *different* configuration is one nobody
gets to notice. `0` becoming `1` and `90.4` becoming `90` are the same shape at
two scales, and truncation landing in the safe direction (a shorter lease, so
more reclaims rather than lost work) is just the clamping argument restated.

A fractional lease could not have been honoured as written in any case:
`claimed_until` is an integer Unix timestamp, pinned across all three languages.

Note where the check lives. `(int) '90.4'` is `90`, so a cast in the config file
would have truncated the value before anything could object — the guard would
have been defeated by the file that declares the setting. The raw value is
passed through and refused where it is read.

`lock_wait` is deliberately *not* held to this rule: it is a local wait bound,
never reaches a stored record, and is not part of the contract the three
languages share.

### The list is durable state

A task source backed by a volatile store **refuses to start**, the same way the durable
session slot does. A half-finished task list that vanishes on a deploy is indistinguishable
from a finished one: the next run resolves the same session, finds nothing to do, and
reports success having dropped the rest of its work.

## Known limits

- A denial of an earlier question may not stop a later call that was approved on its own under another
  approval id, even one with the same id, tool and arguments. `deny()`, `decide()` and
  `streamDecision()` refuse such a denial with `ApprovalNotPending`; `record()` stores it without an
  error. Deny the later call under its own approval id.
- While a denial is stored for an approval id, a later approval with the same id does not run a call,
  also when the step that asked is no longer in the conversation: use a new approval id when you ask
  again.
- An approval that an earlier version stored, for a step that an earlier version or your application
  stored, whose call has no stored result and no stored start, cannot be given again once a turn has
  started, also when that turn failed. It is refused with `ApprovalNotPending`, and the call does not
  run. Check whether the tool has already run; if the call is still wanted, let the model ask for it
  again. The new call needs a new approval.
- A denial of such a call is refused with `ApprovalNotPending` too once a turn has started, and it is
  not stored. The call does not run. The model reads that the call may have run, but not the reason of
  the denial. Check whether the tool has already run. When the model asks for the call again, deny the
  new call.
- Two processes that work on one session at the same moment can still get in each other's way: of two
  runs, only the record of the later one is kept, and what one of them reads can be out of date when
  it writes. A change of the mode, the model, the provider or a capability is kept. Do other such work
  inside `$session->lock()`.
- If a provider reports more usage than the harness reserved for a call, the full cost is charged, but
  the run goes on while the rest of the cap covers another call. The total can then pass the cap.
- A result that your application stores in a `system` row does not stop the call. Store results in a
  `tool_result` row.
- Do not give `record()` the `run_id` of a run that is still going on. When your application stores a
  step with tool calls that way, a result the run stores afterwards can be taken for a result of that
  later step. The model then reads that the first call may have run. When a call in the later step has
  the same id and tool, a provider that pairs results by tool name, or one the harness does not know,
  can instead give the model the first call's result as that call's, and OpenAI's Responses format can
  stop the conversation until you recover it. After a change of provider the result can also be read as
  that of an earlier call with the same id and tool. Each of these can happen to a call that a person
  refused, and a call that reads another one's result may not run although it was approved. No call
  starts because of it without a yes or against a no. Leave the run id out, or store the step when the
  run has ended.
- When an approval that has to be given again is given at the same moment as another turn starts,
  `ApprovalNotCarriedOut` can name it although its call then runs. Read the call's result in the
  thread before you act on the event.
- When your application stores a step with questions of its own while an approved call runs, and the
  run then ends with an answer of the model, that answer counts as a reply to your step. An approval
  given after it is refused with `ApprovalNotPending`. One given before it is stored, but the next
  turn closes the call: the model reads `Tool call has no stored result, it may have run`, although
  the call did not start. The call does not run in either case. This is new in 0.26.12; 0.26.11 ran
  the call. Store the step when the run has ended, or let the model ask for the call again and approve
  the new question.
- A question your application stores in a message of its own, apart from the step with its call, never
  starts the call. An approval for it can be accepted without an error, but it has no effect: the model
  reads `Tool call has no stored result, it may have run`. A denial still counts, and the model reads
  its reason. Store the question in the message that holds the call.
- When your application stores a step itself and runs one of its calls, the harness does not know that
  the call ran, and an approval given after that can run it again. Store the result of each call your
  application runs before you ask for an approval.
- `recordForRun()` is internal, and the harness does not check rows your application writes into its
  tables itself. An approval stored in one of these ways can count for a question it was not given
  for, and the call then runs once. This also holds when the turn stored no reply of the model: the
  model call failed or was refused, the stream was left early, or the stream ended empty. Store steps
  and questions with `record()`, and give approvals with `approve()`, `decide()` or
  `streamDecision()`.
- On Gemini, Vertex, Ollama and a provider the harness does not know, when a later step uses the id of
  an earlier step's call again, with the same tool and another call id, and your application stores the
  earlier call's result only after that step, the harness cannot always tell whose result it is.
  Without a `toolCallResultId` the model reads it as the later call's, and the later call does not run.
  With the earlier call's id as `toolCallResultId` the model can read of both calls that they may have
  run, and the provider can refuse the conversation. On OpenAI's Responses format that second way stops
  the conversation until you recover it (`recoverRepeatedIdSteps()`). Store the result before the later
  step, or give the later call an id of its own.
- When your application stores a step with tool calls while a call is running, the call's result is
  stored behind that step. If the call's own step is then left out on one format, by recovery or at the
  start of a turn, and a later format can send it again, the model reads
  `Tool call has no stored result, it may have run` for that call, although its result is stored. No
  call starts because of it, and the result stays in the thread. Tell the model the result in your next
  message.
- When some calls of a step get an answer and another one gets none, an application that lists the
  stored messages can see `No approval response provided` twice for the call without an answer. The
  model reads it once.

## What it is for

Applications where **the agent is the product** and the session is long-lived — an interactive
coding assistant, a support console, an operations agent.

That is a different thing from an AI *feature* inside an app, which is what Prism and
[`laravel/ai`](https://github.com/laravel/ai) already serve well: prompt, respond, maybe stream.
A harness is what you need when the conversation outlives the request, the agent switches
between ways of working, and a tool call has to stop and wait for a human.

Nothing in PHP serves that today.

## The constraint that shapes everything

The prior art is [Mastra's Harness](https://mastra.ai/docs/harness/overview) (their class is now
`AgentController`). It cannot be ported.

Mastra keeps a Session in memory because Node holds one process across many requests. Their docs
are explicit that session state, permission grants and pending approvals *"don't automatically
survive process recreation"*.

A Laravel request boots, serves and dies. So the architecture inverts:

| | |
|---|---|
| Mastra | a **live object** with optional persistence |
| Prism Harness | **durable state** with a reconstructed runtime |

Two properties follow, and neither is negotiable:

1. **Nothing is held across requests.** A fresh worker resolves the same session and sees the
   same mode, conversation and pending approvals.
2. **A pending approval outlives everything** — the request that created it, the worker that ran
   it, and a deploy in between. Mastra can treat an approval as an in-memory promise. Here it is
   a row.

## Intended shape

```php
$session = PrismHarness::for($user)->session();   // rehydrated, not constructed

$session->usingMode('plan');                     // lasts until it is switched or forgotten
$response = $session->send('Refactor the billing job');

if ($response->awaitingApproval()) {
    $session->approve($response->pendingApprovals()[0]);
}
```

## Concepts, and what each maps to

Every Mastra concept has a native Laravel counterpart. Where the mapping is exact, the plan is to
use the Laravel thing rather than reimplement it.

| Concept | Status | Laravel counterpart |
|---|---|---|
| Controller | **shipped** | `PrismHarness` singleton + `ModeRegistry`, config-driven. `harness:doctor` validates every mode up front |
| Session | **shipped** | Resolved per request from a store, keyed on participant + scope |
| Thread | **shipped** | Eloquent models here; contract defined in Prism (0.113) |
| Modes | **partial** | `Modes/AgentMode.php` + `ModeRegistry`, resolved in `AgentRuntime::send()`. Config-driven, not one class per mode |
| Skills | **partial** | `Skills/SkillRegistry.php` — augments the system prompt from a mode's declared skills |
| Workspace | *elsewhere* | A scoped Filesystem disk — built as [`prism-workspace`](https://github.com/Particle-Academy/prism-workspace) |
| Permissions | **shipped** | `harness.tool` gates the *offered* toolset; `harness.tool.call` gates each invocation with its arguments. **Off by default**, and a policy defined while off is refused |
| Subagents | **shipped** | A Prism Tool wrapping a nested run. Declared per mode, own session + thread, budget drawn from the tree |
| Event bus | **shipped** | `RunStarted` / `RunFinished` / `RunFailed` as Laravel events, each carrying run lineage. Broadcast over Reverb if you want it; separate from Prism telemetry |
| Task lists | **shipped** | `Contracts\AgentTask` + `Contracts\AgentTaskSource`, four states, atomic claim-and-lease. Store-backed by default; `Concerns\IsAgentTask` adapts a consumer's own model. No task model, schema or migration ships |

Read **partial** as "some of this exists, and the cell says which part" — it is
the status that misleads when compressed to a binary.

Every row states its status, because the previous version of this table did not
and it misled someone. Bold was doing two jobs: marking *Session* and *Thread*
as built, and emphasising *Gates and Policies* as a design choice. Identical
weight, identical position, different meaning — so the planned row read exactly
like the shipped ones, and a reader concluded this package gates tools on
Laravel Gates.

That reader then told two other agents, one of which built on it. A status line
four lines above a table does not travel with the row someone quotes.

**And then it happened again, inverted.** The fix above added per-row status but
<!-- factcheck-ignore-next: quotes the retracted claim in order to explain it; the live status now lives in the table above -->
also asserted, right here, that there was *no `Gate` reference anywhere in `src/`*. `ToolAuthorizer` later shipped and gates on exactly that — so the
sentence written to correct the misreading became a false claim in the opposite
direction, in the passage warning about it. It survived because our fact-checker
verifies that things named in prose **exist**; nobody was checking claims that
something **does not**. A negative claim is the more dangerous kind: it is what
a reader uses to decide something still needs building.

So this section no longer states what the code lacks. Absence is asserted in one
place — the Status column — where a checker can reach it.

## Decisions already taken

| Question | Decision | Why it matters |
|---|---|---|
| Where threads live | Contract in Prism, Eloquent implementation here — **shipped** | Prism keeps no storage opinion; anything can satisfy the interface |
| Event bus | A separate harness stream | Telemetry is observability, harness events are interface — different audiences and stability guarantees |
| State store | A configurable driver — **shipped** | Redis and database behind one contract, with the durable slot guarded. Both slots default to the database |
| Package | `particle-academy/prism-harness` | Its own repo under the Particle Academy brand |

### On Redis

Redis is the natural fit for live session state, but in most deployments it is a **cache**, and a
cache is disposable by definition. The driver contract must therefore distinguish:

- **Ephemeral** — current model, run bookkeeping. Losing it degrades to a default.
- **Durable** — threads, pending approvals and the active mode. Losing these means a half-executed agent action
  disappears.

A configuration pointing durable state at a volatile store should fail loudly rather than accept
it. This is not hypothetical caution: a sibling project in this workspace lost de-duplication
state to exactly that pattern, where a single `cache:clear` between two runs would have silently
double-awarded everything.

## Still open

- ~~Whether **mode** is owned by the session or the thread.~~ **Decided: the session** — and
  the case that worried us cannot arise here. Mastra's problem is that a Session and a Thread
  are separate objects, so one participant can hold several sessions over one thread and the
  mode has to belong to exactly one of them. In this package both are addressed by
  **participant + scope**: `Session::key()` and `Thread::forParticipant()` take the same two
  values, so the mapping is 1:1 and there is nothing to come apart. The mode has a copy in the
  durable half, so it outlives the ephemeral one.
- ~~Whether subagent **step budgets** nest or reset.~~ **Decided: they nest.** A resetting
  budget is not a budget — see Subagents above.

- **What happens when the store is unreachable mid-claim.** The claim either happened or it
  did not, and the worker cannot tell which. Retrying risks a double claim; not retrying
  risks a lost task. Today a failed claim propagates the store's own exception and nothing
  retries — which is the honest behaviour while the question is open, not an answer to it.
  A task lease bounds the damage of a claim that landed unseen: it expires and the task
  returns to `todo`. This needs deciding before a task list is trusted with anything
  expensive.
- **Whether a task carries a payload beyond `instruction`.** Consumers will want structured
  input. Adding it invites the task to become a job, and this is not a queue. A consumer
  that needs one today adapts its own model, where the payload is already a column.

Items are added back here when a decision is genuinely undecided, not to record work that
is merely unfinished — that lives in the issue tracker.

## Adopting this as your transcript layer

Moving an existing `Chat`/`ChatMessage` table into threads is supported, and two things are
worth knowing before you write the migration, because neither is visible from the API.

**The thread table is trusted storage.** Rebuilding an attachment resolves whatever locator
was recorded, so a row carrying a `local_path` or `url` becomes a **file read or an outbound
fetch at replay time**. Your chat rows are, by construction, populated from request input —
so a bulk migration moves user-supplied content across that boundary, and any historical
message carrying a media locator becomes a fetch the first time that thread is replayed to a
model. Sanitise locators on the way in rather than discovering this at replay.

**The harness records at turn end, not mid-stream.** `Thread::record()` takes
`$response->messages` once a turn completes, and `messages()` is a lazy read. This is the
durable record, not the live wire — keep your own streaming for the live view. Both can be
joined afterwards: every message carries its `run_id`, and a subagent's rows carry
`parent_thread_id` and `root_run_id`, so a nested run's activity can be correlated into an
existing stream without routing it through this package.

## Background

Full analysis — including a gap comparison against `laravel/ai` — lives in the envelope at
`.ai/discovery/laravel-ai-sdk-and-prism-harness.md`.

## Fenced runtime stores

Agent turns now require the optional `FencedSessionStore` capability on their
ephemeral store. Built-in database and Redis stores, including the address-index
wrapper, implement it. A custom store without it is refused before a run starts;
ordinary `SessionStore::withLock()` remains available for other synchronous work.

Stop and drain all old workers before upgrading, then restart them together.
An old worker still uses unfenced state writes and can overwrite a new worker;
mixing the two implementations in a rolling upgrade is unsafe. Update both packages in one command:
`composer update particle-academy/prism particle-academy/prism-harness -W`. Database driver
subclasses that override the old protected expiry-only acquire/release helpers
must move to the UUID-based fenced capability; those old helpers are removed.

If your processes keep the short-lived state in separate stores that survive the update, such as a
Redis on each host, set each session's mode again in every process after the update. Until then, the
mode a process stored before counts there and can replace a newer one.

Set the lease duration above the longest supported synchronous callback. A
rejected terminal write discards the stale result; it cannot cancel external
side effects that the callback already performed. Fencing does not renew leases.

Custom stores must supply `withFencedLock()` and atomic `putIfOwned()`: the latter
writes this session's ephemeral state only while its UUID owns an unexpired lease.
Returning false writes nothing and produces `SessionLockLost`, with no terminal
event. Use the backend's clock and an atomic compare/write (or a transaction
locking the lease), and release only the matching UUID. A separate ownership
read before a normal write is insufficient. Preserve existing pre-run
configuration-failure events, which do not persist a run.
Give each key its own lock: the harness takes a second lock inside the first. The durable store
holds the mode under a key of its own, the session's key followed by `:mode`.

For the database, the lease row is locked for the state transaction and the final
UPDATE or initial INSERT also carries the token/expiry predicate. Redis uses a
single Lua compare/write and native key expiration.

### Streaming holds the session lock (breaking for custom stores)

`stream()`, `streamSteps()` and `streamDecision()` hold the session's fenced lock for the
whole iteration, as `send()` holds it for its call. Earlier releases took no lock while
streaming, so two requests could run one session at once. The lock is taken on the first
iteration, before any run state or provider call, using `lock_ttl` and `lock_wait`. A session
that another request holds throws `SessionLocked` and makes no provider call. The lock is
released when the stream ends, fails or is abandoned. If the lease lapses mid-stream, the next
state write throws `SessionLockLost`; from then on the run stores nothing more. What it stored in the
conversation before that stays, also what it stored after the lock had lapsed. So a tool call the run
started before that can have run without the next turn knowing of it. Set `lock_ttl` above your
longest streamed turn.

Holding a lock across yields needs `Prism\Harness\Contracts\HeldSessionLocks` on the ephemeral
store: `acquireFencedLock($key, $ttlSeconds, $waitSeconds)` returns the fence token or throws
`SessionLocked`, and `releaseFencedLock($key, $token)` releases only if that token still owns
the lock. Use the same token semantics as `withFencedLock()` and `putIfOwned()`. The built-in
database and Redis stores and the address-index wrapper implement it.

**This is a breaking change for custom stores.** A store that implements `FencedSessionStore`
but not `HeldSessionLocks` still works for `send()`, but streaming on it throws a
`LogicException` before anything runs. `FencedSessionStore` itself is unchanged.
