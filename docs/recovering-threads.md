# Steps that cannot be replayed

Every later request replays a thread's stored steps. A step can be replayed only when each of its tool calls has its own id and its stored provider content matches its calls. The harness checks both when it receives a step, and gives you a way to recover a thread that already holds a step that fails them.

## When a step is received

A step is refused before anything from its turn is stored, and the next send works as usual.

- **`duplicate_tool_call_id`** (`Prism\Harness\Exceptions\DuplicateToolCallId`). Two of the step's calls repeat an id within the step. That id can be a call id, a provider call id or item id, the key a call's result is paired by (its provider call id, otherwise its id), a call id named by an approval request, or an approval id. A streamed step is refused before any of its calls runs.
- **`unreplayable_stored_content`** (`Prism\Harness\Exceptions\UnreplayableStoredContent`). The step's provider content does not match its calls. For example, it names a call the step does not hold, an output item names a call id that is not the key one of its calls' results is paired by, or it names an item id that none of the calls with that call id carries. On OpenAI, a call with no call id cannot be paired with its result, and is refused the same way.

On xAI, parallel calls can be given the same id. A step whose calls share only that id is kept, sent or streamed, as long as none of its calls names a tool that needs approval and the step asks for no approval. Each of its calls runs once.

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
- on OpenAI's Responses format, a stored result answers one of its calls under another call id than the call is sent with, or names no call id, or the call itself has none. Core sends the call and its result by those ids, and the provider pairs them only when they are the same. Chat Completions pairs a result by the call's id, so this does not apply there.

A row the harness recorded from a provider response is sent as stored or not at all, so such a session is refused until recovered. A step a host recorded through `record()` is sent from its own text and calls instead, without the provider content that does not match.

- **Nothing stored is rewritten.** For each marked step, one tool result row is appended. All rows are written in one transaction, under the session's lock.
- **Never sent again.** The marked step, the rows that answer its calls and the appended row are left out of every later request.
- **Calls without a result end as not run, and pending requests are denied.** Both carry the code `recovered_unreplayable`.
- **A call that may have run ends as unconfirmed.** This covers a call a run started and a call that needed no approval. It ends with the code `prior_run_unconfirmed` and the text "Tool call was interrupted, it may have run", and its approval is not denied.
- **An earlier step can be ended too.** Suppose an earlier step asked for approval, and only the marked steps came after it. Its open calls end as replaced in one further appended row, except calls that may have run, which end as unconfirmed.
- **A later decision runs nothing.** Answering a recovered step's approval afterwards runs none of its calls.
- **Running recovery again changes nothing.** A second run writes nothing.

### Events

- `Prism\Harness\Events\StepMarkedUnreplayable` (`sessionKey`, `position`, `callIds`) is dispatched once for each step marked.
- `Prism\Harness\Events\RecoveryRowIgnored` (`sessionKey`, `position`, `claimed`) reports a row that has recovery's shape but that the harness does not honour. That covers a row that claims a step which can be replayed, and any row after the first for the same step. Such a row is never sent or read.

### Rows only recovery writes

Recovery's rows carry the payload keys `unreplayable`, `recovery_denial` and `harness`. Saving a row through the model is refused with `reserved_row_key` (`Prism\Harness\Exceptions\ReservedRowKey`) outside recovery when the new row carries one of these keys, or when the row being changed already carries one.

Writes that bypass the model, such as the query builder or a database client, are not refused. The harness honours such a row only where recovery itself would have written it, and there the row can only deny.
