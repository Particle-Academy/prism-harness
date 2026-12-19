# Steps that cannot be replayed

Every later request replays a thread's stored steps. A step can be replayed only when each of its tool calls has its own id and its stored provider content matches its calls. The harness checks both when it receives a step, and gives you a way to recover a thread that already holds a step that fails them.

## When a step is received

A step is refused before anything from its turn is stored, and the next send works as usual.

- **`duplicate_tool_call_id`** (`Prism\Harness\Exceptions\DuplicateToolCallId`). Two of the step's calls repeat an id within the step. That id can be a call id, a provider call id or item id, the key a call's result is paired by (its provider call id, otherwise its id), a call id named by an approval request, or an approval id. A streamed step is refused before any of its calls runs.
- **`unreplayable_stored_content`** (`Prism\Harness\Exceptions\UnreplayableStoredContent`). The step's provider content does not match its calls. For example, it names a call the step does not hold, an output item names a call id that is not the key one of its calls' results is paired by, or it names an item id that none of the calls with that call id carries. On OpenAI, a call with no call id cannot be paired with its result, and is refused the same way.

On xAI, parallel calls can be given the same id. A step whose calls share only that id is kept, sent or streamed, as long as none of its calls names a tool that needs approval and the step asks for no approval. Each of its calls runs once. A structured turn on xAI is not exempt: a step whose calls share an id is refused with `duplicate_tool_call_id`.

Which stored provider content can be sent back is decided by one list that the harness shares with core, `resources/stored-item-kinds.json`. Each kind a turn stores is either sent back as stored, kept and not sent back (OpenAI keeps provider-run items beside a step this way), or refused with `unreplayable_stored_content`. These are refused:

- a call or result that the client would run or answer;
- content that only a user turn carries;
- on Anthropic, a kind the list does not name that is shaped like a tool call or result;
- on OpenAI's Responses format, any kind the list does not name;
- an entry with no plain type.

Provider-run calls that core keeps beside a step's own content are judged by the same list. A new provider-run output kind on Responses is refused until a release adds it to the list.

A sent or structured step reaches the harness only after core has run its calls that need no approval. Those calls can therefore have run before the step is refused.

Both exceptions implement `Prism\Harness\Contracts\HasErrorCode`, so match on `code()`.

## Recovering a thread

An earlier release could store a step that fails these checks. Such a session is refused with `unreplayable_stored_content` until it is recovered.

```php
use Prism\Harness\PrismHarness;

$harness = app(PrismHarness::class);

// What would be marked, with nothing written and no event dispatched:
$harness->recoverRepeatedIdSteps($threads, dryRun: true);

// Mark them:
$harness->recoverRepeatedIdSteps($threads);
```

`$threads` is a `Thread` or any iterable of them. The result lists each marked step as `thread_id`, `session_key`, `position` and `call_ids`.

Recovery marks every step that cannot be replayed, for the same reasons and with the same xAI rule as when a step is received. A stored step that the receipt check would keep is left alone. The reason recorded is `repeated_call_id` or `stored_content_mismatch`. A step is also marked `stored_content_mismatch` when:

- it is an answer with no tool calls whose provider content holds a tool call or a tool result. A structured answer stored by 0.26.11 on Anthropic, from a turn that used a tool, has this shape;
- on OpenAI's Responses format, a call is sent with no call id, answered or not, or a stored result answers one of its calls under another call id than the call is sent with, or names none. Core sends the call and its result by those ids, and the provider pairs them only when they are the same. Chat Completions pairs a result by the call's id, so this does not apply there.

A row the harness recorded from a provider response is sent as stored or not at all, so such a session is refused until recovered. A step a host recorded through `record()` is sent from its own text and calls instead, without the provider content that does not match, and it is checked as it is sent. On OpenAI's Responses format, give each call a host records its call id (`ToolCall`'s `resultId`): a host call with none cannot be paired with its result, and the session is refused until it is recovered.

The checks are made for the provider and API format the session sends with. Running them reads the whole thread on every request. That is a known cost of this release, and it fails closed.

- **Nothing stored is rewritten.** For each marked step, one tool result row is appended. All rows are written in one transaction, under the session's lock. A thread with no session (a shared thread) is recovered in one transaction without a lock.
- **Never sent again.** The marked step, the rows that answer its calls and the appended row are left out of every later request.
- **Calls without a result end as not run, and pending requests are denied.** Both carry the code `recovered_unreplayable`.
- **A call that may have run ends as unconfirmed.** This covers a call a run started and a call that needed no approval. It ends with the code `prior_run_unconfirmed` and the text "Tool call was interrupted, it may have run", and its approval is not denied.
- **An earlier step can be ended too.** Suppose an earlier step asked for approval, and only the marked steps came after it. Its open calls end as replaced in one further appended row, except calls that may have run, which end as unconfirmed.
- **A later decision runs nothing.** Answering a recovered step's approval afterwards runs none of its calls. The denials recovery recorded stand for good, even if the thread is later sent with another provider, API format or core, under which the step could be replayed. The step is then sent again with its calls still denied, and `RecoveryRowIgnored` reports that its marking was not honoured.
- **Running recovery again changes nothing.** A second run writes nothing.

### Events

- `Prism\Harness\Events\StepMarkedUnreplayable` (`sessionKey`, `position`, `callIds`) is dispatched once for each step marked.
- `Prism\Harness\Events\RecoveryRowIgnored` (`sessionKey`, `position`, `claimed`) reports a row with recovery's shape whose marking the harness does not honour.
  - A row that names an earlier step as recovery's rows do, where that step can now be replayed, keeps its denials. The step is sent with the row as its results.
  - Any other such row is never sent or read. That covers a row that names no earlier step in recovery's way, and any row after the first for the same step.

### Rows only recovery writes

Recovery's rows carry the payload keys `unreplayable`, `recovery_denial` and `harness`. Saving a row through the model is refused with `reserved_row_key` (`Prism\Harness\Exceptions\ReservedRowKey`) when the new row carries one of these keys and is not one of recovery's own rows, even while recovery runs, or when the row being changed already carries one.

Writes that bypass the model, such as the query builder or a database client, are not refused. Such a row is read only where recovery itself would have written it, and there it can only deny.
