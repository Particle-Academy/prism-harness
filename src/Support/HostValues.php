<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Prism\Contracts\Message;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalResponse;

/**
 * The value objects a host hands the harness, rebuilt as plain core
 * instances from the form they are stored in, before anything checks,
 * announces or writes them.
 *
 * Every check reads properties, while every write stores `toArray()`. A
 * subclass can make the two disagree, and then a check passes on one value
 * while another is stored and later read. Rebuilt from the stored form, the
 * value that is checked, announced and stored is one value.
 *
 * Steps and result rows are rebuilt through the thread's own mapper (calls,
 * approval requests, results and decisions, with unusable arguments sealed
 * as they are stored). User and system rows carry no call or decision and
 * are passed through.
 *
 * @internal
 */
final class HostValues
{
    /**
     * @param  list<Message>  $messages
     * @return list<Message>
     */
    public static function messages(array $messages): array
    {
        return array_map(self::message(...), $messages);
    }

    public static function message(Message $message): Message
    {
        if (! $message instanceof AssistantMessage && ! $message instanceof ToolResultMessage) {
            return $message;
        }
        $json = json_encode(MessageMapper::toArray($message));
        if ($json === false) {
            // Not storable either: the write refuses it as it always has.
            return $message;
        }
        $stored = json_decode($json, true);

        return MessageMapper::fromArray(MessageMapper::typeOf($message), is_array($stored) ? $stored : []);
    }

    /**
     * Each decision as it is stored: its approval id, and an approval only
     * when the stored form says `true`.
     *
     * @param  array<array-key, mixed>  $decisions
     * @return list<ToolApprovalResponse>
     */
    public static function decisions(array $decisions): array
    {
        $plain = [];
        foreach ($decisions as $decision) {
            if (! $decision instanceof ToolApprovalResponse) {
                throw new \InvalidArgumentException('A decision must be a '.ToolApprovalResponse::class.'.');
            }
            $stored = $decision->toArray();
            $plain[] = new ToolApprovalResponse(
                is_string($stored['approval_id'] ?? null) ? $stored['approval_id'] : '',
                ($stored['approved'] ?? null) === true,
                is_string($stored['reason'] ?? null) ? $stored['reason'] : null,
            );
        }

        return $plain;
    }
}
