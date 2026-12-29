# Steps that cannot be replayed

Every later request replays a thread's stored steps. A step can be replayed only when each of its tool calls has an id of its own, in the step and among the steps before it, and its stored provider content matches its calls. The harness checks both when it receives a step, and gives you a way to recover a thread that already holds a step that fails them.

## When a step is received

The run ends with the refusal. If none of the turn's tools was started, nothing of the turn is stored. Otherwise the turn's earlier steps are stored. The refused step is stored with them, without the provider content that cannot be sent back, unless it was refused before any of its calls could run. The next `send` works as usual either way. If the provider refuses the next request because of such a step, start a new thread: recovery does not mark it, because the step can be sent.

- **`duplicate_tool_call_id`** (`Prism\Harness\Exceptions\DuplicateToolCallId`). Two of the step's calls repeat an id within the step, or a call takes the id of an earlier step's call. Within the step, that id can be a call id, a provider call id or item id, the key a call's result is paired by (its provider call id, otherwise its id), a call id named by an approval request, or an approval id.
- **`invalid_tool_call_id`** (`Prism\Harness\Exceptions\InvalidToolCallId`). A call reaches the harness with an empty id, or without a visible name.
- **`tool_not_available`** (`Prism\Harness\Exceptions\UnavailableToolCall`). A streamed call has an empty name, on a provider that pairs results by id.
- **`unreplayable_stored_content`** (`Prism\Harness\Exceptions\UnreplayableStoredContent`). The step's provider content does not match its calls. For example, it names a call the step does not hold, an output item names a call id that is not the key one of its calls' results is paired by, or it names an item id that none of the calls with that call id carries.

A refusal that Prism itself raises reaches you as `InvalidToolCallId` or `UnreplayableStoredContent`, with Prism's code. So `code()` can be `duplicate_tool_call_id` on an `UnreplayableStoredContent`: match on the code, not on the class.

A provider can send a call without an id. On Anthropic and on the Chat Completions formats Prism gives such a call an id of its own before the harness sees it, and the step is kept. xAI numbers the calls of each reply afresh, so its parallel calls, and calls of later replies, can arrive with the same id. There Prism gives each repeated call an id of its own too. On Gemini, Vertex and Ollama a result is paired by the tool's name, and Prism gives a call a new id when the provider sent none, or one that the conversation or the same reply already holds; so ids are not judged when a step is received or recovered, and a call without a visible name is refused with `invalid_tool_call_id`, streamed or not. On OpenAI's Responses format, a call with an empty call id is refused with `invalid_tool_call_id`; streamed, it ends the stream with Prism's own exception, which has no code.

Which stored provider content can be sent back is decided by one list, `resources/stored-item-kinds.json`, which the harness applies itself before anything of a turn is stored or sent. Each kind a turn stores is either sent back as stored, kept and not sent back (OpenAI keeps provider-run items beside a step this way), or refused with `unreplayable_stored_content`. These are refused:

- a call or result that the client would run or answer;
- content that only a user turn carries;
- on Anthropic, a kind the list does not name that is shaped like a tool call or result;
- on OpenAI's Responses format, any kind the list does not name;
- an entry with no plain type;
- an entry whose keys or type hold a character outside printable ASCII. Stored item keys and types must be ASCII; keys are compared by ASCII lower case only, and values are never compared or refused for their characters.

Provider-run calls that core keeps beside a step's own content are judged by the same list. On OpenAI, calls and results that Anthropic ran are not refused there: OpenAI is never sent them, and the text of the answer is sent. On Anthropic, blocks core drops before the last Anthropic fallback are not refused by kind and are never sent; such a block must be well-formed and may not reuse a call id of the step. Stored content that core cannot map at all is refused with `unreplayable_stored_content` as well. A request core refuses to send because of the stored conversation is refused with the code core gives it: `unreplayable_stored_content`, `unresolved_tool_result`, `duplicate_tool_call_id` or `invalid_tool_call_id`. A new provider-run output kind on Responses is refused until a release adds it to the list.

A streamed step whose calls have no id, no visible name or a repeated id is refused before any of its calls runs. A sent or structured step whose calls have no visible name, share the key their results are paired by, or take the id of an earlier step's call is refused before any of its calls runs too. For every other reason a step is refused only after core has run its calls that need no approval, so those can have run. They are then stored with their results.

These exceptions implement `Prism\Harness\Contracts\HasErrorCode`, so match on `code()`.

## Recovering a thread

An earlier release could store a step that fails these checks. When the next turn starts, a stored step whose calls share an id, or take the id of an earlier step's call, is marked as recovery marks it, and the turn goes on without it. A session with any other such step is refused, with `unreplayable_stored_content`, or with `invalid_tool_call_id` when an id is empty, until it is recovered.

```php
use Prism\Harness\PrismHarness;

$harness = app(PrismHarness::class);

// What would be marked, with nothing written and no event dispatched:
$harness->recoverRepeatedIdSteps($threads, dryRun: true);

// Mark them:
$harness->recoverRepeatedIdSteps($threads);
```

`$threads` is a `Thread` or any iterable of them. The result lists each marked step as `thread_id`, `session_key`, `position` and `call_ids`. A row holding a result that requests leave out, because its call already has another, is listed too, with `reason: "duplicate_tool_result"`: nothing is written for it, and it is listed each time.

Recovery marks every step that cannot be replayed, for the same reasons as when a step is received. A stored xAI step whose calls share an id is one of them. The reason recorded is `repeated_call_id`, `stored_content_mismatch` or `empty_call_id`. A step is also marked `stored_content_mismatch` when:

- it is an answer with no tool calls whose provider content holds a tool call or a tool result. A structured answer stored by 0.26.11 on Anthropic, from a turn that used a tool, has this shape;
- on OpenAI's Responses format, a call has no call id and its step is sent without output items, answered or not, or a stored result answers one of its calls under another call id than the call is sent with, or names none. In a step that is sent with output items, a call without a call id is sent under its own `id`. Core sends the call and its result by those ids, and the provider pairs them only when they are the same. Chat Completions pairs a result by the call's id, so this does not apply there.

A row the harness recorded from a provider response is sent as stored or not at all, so such a session is refused until recovered. A step a host recorded through `record()` is sent from its own text and calls instead, without the provider content that does not match, and it is checked, against the pairing rule and the list above, in the form it is sent in. A host step whose sent form holds content the list refuses is refused until recovered. On OpenAI's Responses format, give each call a host records its call id (`ToolCall`'s `resultId`). A host call with none is sent under its own `id`, in the call and in its result, when its step is sent with output items: its own, or those the harness makes from the step's text and calls. Store its result with that `id` as `toolCallResultId`. When the step has neither a text nor output items of its own, the session is refused until it is recovered. It is also refused when the harness stored a result for such a call without its call id, as 0.26.11 and older did, for example that nobody answered its question, or what the tool returned after an approval. A call recorded with its call id is refused for neither reason. Recovery leaves out the step and its result, so the model does not know whether the tool ran: if it did, say so in your next message.

The checks are made for the provider and API format the session sends with. Running them reads the whole thread on every request. That is a known cost of this release, and it fails closed.

A chat with tool calls from Anthropic, or from another provider that gives its calls no call id, is refused with `unreplayable_stored_content` when it moves to OpenAI's Responses format. Set the new provider, then run `recoverRepeatedIdSteps()`: the chat goes on, but the model no longer sees those steps or their results.

- **Nothing stored is rewritten.** For each marked step, one tool result row is appended. All rows are written in one transaction, under the session's lock. A thread with no session (a shared thread) is recovered in one transaction without a lock.
- **Never sent again while it cannot be replayed.** The marked step, the rows that answer its calls and the appended row are left out of every later request for as long as the step cannot be replayed (see below for when it can).
- **Calls without a result end as not run, and pending requests are denied**, except as said below. Both carry the code `recovered_unreplayable`.
- **An answer a person has given stays as it was given.** No denial is recorded over it. Its call does not run.
- **A call that may have run ends as unconfirmed.** This covers a call a run started and a call that needed no approval. It ends with the code `prior_run_unconfirmed` and the text "Tool call has no stored result, it may have run", and its approval is not denied. A call of a step your application recorded ends with the same code and text when its tool takes no approval in the session's mode, or when the step takes the id of an earlier step's call: your application may have run it.
- **An earlier step can be ended too.** Suppose an earlier step asked for approval, and only the marked steps came after it. Its open calls that asked for approval end as replaced in one further appended row, except calls that may have run, which end as unconfirmed.
- **A later decision runs nothing.** An approval of a recovered step given afterwards is refused with `ApprovalNotPending`, and none of its calls is started. The denials recovery recorded stand for good, even if the thread is later sent with another provider, API format or core, under which the step could be replayed. The step is then sent again with its calls still denied, and `RecoveryRowIgnored` reports that its marking was not honoured.
- **Running recovery again changes nothing.** A second run writes nothing.

### Events

- `Prism\Harness\Events\StepMarkedUnreplayable` (`sessionKey`, `position`, `callIds`) is dispatched once for each step marked, by recovery or at the start of a turn.
- `Prism\Harness\Events\ApprovalNotCarriedOut` (`sessionKey`, `runId`, `approvalId`, `toolCallId`, `result`) is dispatched for each approved call without a result that ends this way. `runId` is `null` when `recoverRepeatedIdSteps()` ended it.
- `Prism\Harness\Events\RecoveryRowIgnored` (`sessionKey`, `position`, `claimed`) reports a row with recovery's shape whose marking the harness does not honour.
  - A row that names an earlier step as recovery's rows do, where that step can now be replayed, keeps its denials. The step is sent with the row as its results.
  - Any other such row is never sent, and nothing in it is read except a denial, which still stops its call. That covers a row that names no earlier step in recovery's way, and any row after the first for the same step.

### Rows only recovery writes

Recovery's rows carry the payload keys `unreplayable`, `recovery_denial` and `harness`. Saving a row through the model, with or without events, is refused with `reserved_row_key` (`Prism\Harness\Exceptions\ReservedRowKey`) when the new row carries one of these keys and is not one of recovery's own rows, even while recovery runs, or when the row being changed already carries one. Deleting a row that carries one through the model, quietly or not, is refused the same way.

Writes that bypass the model, such as the query builder or a database client, are not refused. Such a row is read where it has recovery's shape and names an earlier step as recovery's rows do. It can never approve anything: every call it answers stays denied. Its result text is sent as the step's results when that step can be replayed.
