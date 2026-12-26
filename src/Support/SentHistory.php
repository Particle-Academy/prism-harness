<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Prism\Contracts\Message;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolCall;

/**
 * The stored conversation as core sends it.
 *
 * Core sends a call whose arguments cannot be read with none, once a later
 * message answers it, by putting a copy of its message in the request. A run
 * tells the messages it was handed from the new ones by the objects
 * themselves, so a copy core made reads as a step the provider sent. The
 * replacement is made here first, before the conversation is handed over:
 * core then has nothing left to replace and hands back the same objects.
 * Nothing stored changes.
 *
 * @internal
 */
final class SentHistory
{
    /**
     * @param  list<Message>  $messages
     * @return list<Message>
     */
    public static function of(array $messages): array
    {
        $answered = [];
        for ($index = count($messages) - 1; $index >= 0; $index--) {
            $message = $messages[$index];
            if ($message instanceof ToolResultMessage) {
                foreach ($message->toolResults as $result) {
                    $answered[$result->toolCallId] = true;
                }
            }
            if (! $message instanceof AssistantMessage) {
                continue;
            }
            $calls = array_map(static fn (ToolCall $call): ToolCall => isset($answered[$call->id])
                ? $call->withoutMalformedArguments()
                : $call, $message->toolCalls);
            if ($calls !== $message->toolCalls) {
                $messages[$index] = $message->withToolCalls($calls);
            }
        }

        return $messages;
    }
}
