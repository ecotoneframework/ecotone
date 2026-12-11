<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Channel;

use Ecotone\Api\Messaging\Message;

/**
 * licence Apache-2.0
 * @internal
 */
final class PriorityQueueChannel extends QueueChannel
{
    protected function store(Message $message): void
    {
        array_splice($this->queue, MessagePriority::positionAmong($this->queue, $message), 0, [$message]);
    }
}
