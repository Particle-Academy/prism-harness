<?php

declare(strict_types=1);

namespace Prism\Harness\Structured;

use Prism\Harness\Exceptions\DuplicateToolCallId;
use Prism\Harness\Support\BlankTurns;
use Prism\Harness\Support\RunningStep;
use Prism\Harness\Support\StepCallIds;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Providers\Anthropic\Handlers\StructuredStrategies\ToolStructuredStrategy;
use Prism\Prism\Structured\Response;
use Prism\Prism\Structured\Step;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/**
 * What a structured turn adds to the thread.
 *
 * A text run hands back `$response->messages` and the harness records the ones
 * it did not send. A structured run has no such collection — Prism's structured
 * response carries steps, and each step carries the messages that were SENT to
 * produce it — so the turn is rebuilt here from what the steps did.
 *
 * Rebuilt rather than skipped, because the alternative is a thread that holds
 * the answer and forgets the four tool calls behind it. A later turn reading
 * that conversation sees an agent that knew something for no reason, and a
 * person reading it cannot audit the work.
 *
 * THE DOCUMENT IS STORED AS TEXT, with the parsed object beside it under
 * `structured` when it satisfies the schema. A refused document keeps its text
 * only. The text is the record and the object is a view of it: every
 * reader that handles a thread today keeps working, and a reader that wants the
 * document parsed has it without re-parsing. No provider message map reads that
 * key, so it stays in storage rather than going back out to a model.
 */
final class StructuredTranscript
{
    /** The result of the call core's own tool hands the document over with. */
    public const DOCUMENT_RECEIVED = 'The document was received.';

    /**
     * @param  bool  $ran  whether the run started any call
     * @param  list<string>  $offered  the names of the tools the run offered
     * @param  BlankTurns|null  $blank  the blank turns the run asked again after (G-391.3)
     * @param  bool  $passed  whether the document satisfies the schema; only then is it stored parsed
     * @param  bool  $failed  whether the steps are stored as they came, because an error ended a plain turn: a last step that called tools is then no answer
     * @return list<Message>
     */
    public static function of(Response $response, ?UserMessage $prompt, bool $ran = false, array $offered = [], ?BlankTurns $blank = null, bool $passed = false, bool $failed = false): array
    {
        // A step whose calls repeat an id is refused before anything of the
        // turn is stored, including a step whose calls are not written below
        // (a step left waiting on approvals).
        foreach ($response->steps as $step) {
            if (StepCallIds::repeatCalls($step->toolCalls)) {
                throw DuplicateToolCallId::inStep();
            }
        }
        if (StepCallIds::repeatCalls($response->toolCalls)) {
            throw DuplicateToolCallId::inStep();
        }

        $messages = [];
        // In order: the SAME message objects the requests carried, so they are
        // recorded flagged and replayed as they were sent.
        $continued = $blank?->continued() ?? [];

        if ($prompt instanceof UserMessage) {
            $messages[] = $prompt;
        }

        // Every step but the last is a tool round: what the model asked for,
        // and what it got back. The last step is the answer, appended below
        // with the document on it.
        foreach ($response->steps->slice(0, -1) as $step) {
            // A step that called nothing and did not end the run was a blank
            // end_turn the run continued after.
            if ($step->toolCalls === [] && $continued !== []) {
                [$assistant, $continuation] = array_shift($continued);
                $messages[] = $assistant;
                $messages[] = $continuation;

                continue;
            }
            $messages[] = new AssistantMessage($failed ? self::said($step) : $step->text, $step->toolCalls, $step->additionalContent);

            if ($step->toolResults !== []) {
                $messages[] = new ToolResultMessage($step->toolResults);
            }
        }

        $last = $response->steps->last();

        // A last step that still holds tool results is a run that ended on its
        // step ceiling rather than on an answer, or while another call of the
        // step waits. Its results belong in the thread too, before the text the
        // model managed to produce. A call that waits did not run, and nobody
        // can answer it later: a structured turn stores no question. A step in
        // which every call waits is left out only when the run started none.
        // The call of core's own tool does not wait: it is the document.
        if ($last instanceof Step && ($last->toolResults !== []
            || ($ran && $last->finishReason === FinishReason::ToolCalls && self::unanswered($last) !== []))) {
            $messages[] = new AssistantMessage($failed ? self::said($last) : '', $last->toolCalls, $last->additionalContent);
            $messages[] = new ToolResultMessage([...$last->toolResults, ...array_map(static fn (ToolCall $call): ToolResult => new ToolResult(
                $call->id, $call->name, $call->argumentsForResult(),
                $call->name === ToolStructuredStrategy::STRUCTURED_OUTPUT_TOOL_NAME && ! in_array($call->name, $offered, true) ? self::DOCUMENT_RECEIVED : RunningStep::NOT_STARTED,
                $call->resultId), self::unanswered($last))]);
            if ($failed) {
                return $messages;
            }
        }

        // The answer holds no calls, so it keeps no provider content that
        // holds one: the last step's tool blocks or items are its calls, and
        // were written with that step above, or never ran.
        $content = self::withoutCalls($response->additionalContent);
        $answer = new AssistantMessage(
            $response->text,
            [],
            ! $passed || $response->structured === null ? $content : [...$content, 'structured' => $response->structured],
        );
        // Flagged when the run ended on a blank turn.
        $blank?->flagFinal([$answer]);
        $messages[] = $answer;

        return $messages;
    }

    /**
     * The text the model wrote beside the calls of the step. Where a provider
     * sends the document as text, core leaves a step's own text empty; the
     * message that goes back to the model has it.
     */
    private static function said(Step $step): string
    {
        foreach (array_reverse($step->messages) as $message) {
            if ($message instanceof AssistantMessage && $message->toolCalls == $step->toolCalls) {
                return $message->content;
            }
        }

        return $step->text;
    }

    /**
     * The calls of the step that have no result.
     *
     * @return list<ToolCall>
     */
    public static function unanswered(Step|Response $step): array
    {
        $answered = array_map(static fn (ToolResult $result): string => $result->toolCallId, $step->toolResults);

        return array_values(array_filter($step->toolCalls, static fn (ToolCall $call): bool => ! in_array($call->id, $answered, true)));
    }

    /**
     * Provider content without the Anthropic content blocks or OpenAI output
     * items that hold a tool call or a tool result. A message is sent from
     * its own text when its provider content is gone.
     *
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>
     */
    private static function withoutCalls(array $content): array
    {
        $blocks = $content['content_blocks'] ?? null;
        if (is_array($blocks) && array_filter($blocks, static fn (mixed $block): bool => is_array($block)
            && in_array($block['type'] ?? null, ['tool_use', 'tool_result'], true)) !== []) {
            unset($content['content_blocks']);
        }
        $items = $content['output_items'] ?? null;
        if (is_array($items) && array_filter($items, static fn (mixed $item): bool => is_array($item)
            && in_array($item['type'] ?? null, ['function_call', 'function_call_output'], true)) !== []) {
            unset($content['output_items']);
        }

        return $content;
    }
}
