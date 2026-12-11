<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Channel;

use Ecotone\Api\Attribute\Priority;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageHeaders;

/**
 * licence Apache-2.0
 * @internal
 */
final class MessagePriority
{
    public static function of(Message $message): int
    {
        return $message->getHeaders()->containsKey(MessageHeaders::PRIORITY)
            ? (int) $message->getHeaders()->get(MessageHeaders::PRIORITY)
            : Priority::DEFAULT_PRIORITY;
    }

    public static function positionAmong(array $waiting, Message $message): int
    {
        $priority = self::of($message);
        $position = count($waiting);
        while ($position > 0 && self::of($waiting[$position - 1]) < $priority) {
            $position--;
        }

        return $position;
    }
}
