<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Channel;

use DateTimeInterface;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\Messaging\BatchMessage;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Messaging\PollableChannel;
use Ecotone\Api\Scheduling\DatePoint;
use Ecotone\Api\Scheduling\Duration;
use Ecotone\Messaging\Config\Container\DefinedObject;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Support\GenericMessage;
use Ecotone\Messaging\Support\LicensingException;

/**
 * licence Apache-2.0
 */
final class DelayableQueueChannel implements PollableChannel, DefinedObject
{
    /** @var int[] */
    private array $handledInOrderOf = [];
    private int $latestOrderOfMessageWithoutDelay = 0;

    /**
     * @param Message[] $queue
     */
    public function __construct(private string $name, private array $queue = [], private int|DateTimeInterface $releaseMessagesAwaitingFor = 0, private bool $batchMessagesSupport = false)
    {
        $messages = $this->queue;
        $this->queue = [];
        foreach ($messages as $message) {
            $this->enqueue($message);
        }
    }

    public static function create(string $name, bool $batchMessagesSupport = false): self
    {
        return new self($name, batchMessagesSupport: $batchMessagesSupport);
    }

    public function enableBatchMessagesSupport(): void
    {
        $this->batchMessagesSupport = true;
    }

    /**
     * @inheritDoc
     */
    public function send(Message $message): void
    {
        $payload = $message->getPayload();
        if ($payload instanceof BatchMessage) {
            if (! $this->batchMessagesSupport) {
                throw LicensingException::create('Sending BatchMessage is available only with Ecotone Enterprise licence. See https://docs.ecotone.tech/enterprise for details.');
            }

            foreach ($payload->entries as $entry) {
                $this->enqueue(GenericMessage::createWithArrayHeaders($entry['payload'], [MessageHeaders::TIMESTAMP => $message->getHeaders()->getTimestamp(), ...$entry['headers']]));
            }

            return;
        }

        $this->enqueue($message);
    }

    public function sendToBeginning(Message $message): void
    {
        $this->queue = array_merge([$message], $this->queue);
        $this->handledInOrderOf = array_merge([min([$this->dueAtInMilliseconds($message), ...$this->handledInOrderOf])], $this->handledInOrderOf);
    }

    private function enqueue(Message $message): void
    {
        $order = $this->dueAtInMilliseconds($message);
        if (! $message->getHeaders()->containsKey(MessageHeaders::DELIVERY_DELAY)) {
            $order = max($order, $this->latestOrderOfMessageWithoutDelay);
            $this->latestOrderOfMessageWithoutDelay = $order;
        }

        $this->queue[] = $message;
        $this->handledInOrderOf[] = $order;
    }

    /**
     * @inheritDoc
     */
    public function receive(): ?Message
    {
        $earliestDuePosition = null;
        $earliestDueAt = null;
        $highestPriority = null;
        foreach ($this->queue as $position => $message) {
            if (! $this->isDue($message)) {
                continue;
            }

            $dueAt = $this->handledInOrderOf[$position];
            $priority = MessagePriority::of($message);
            if ($earliestDueAt === null || $priority > $highestPriority || ($priority === $highestPriority && $dueAt < $earliestDueAt)) {
                $earliestDuePosition = $position;
                $earliestDueAt = $dueAt;
                $highestPriority = $priority;
            }
        }

        if ($earliestDuePosition === null) {
            return null;
        }

        $message = array_splice($this->queue, $earliestDuePosition, 1)[0];
        array_splice($this->handledInOrderOf, $earliestDuePosition, 1);
        if (! $message->getHeaders()->containsKey(MessageHeaders::DELIVERY_DELAY)) {
            return $message;
        }

        $headers = $message->getHeaders()->headers();
        unset($headers[MessageHeaders::DELIVERY_DELAY]);

        return GenericMessage::createWithArrayHeaders($message->getPayload(), $headers);
    }

    private function isDue(Message $message): bool
    {
        return ! $message->getHeaders()->containsKey(MessageHeaders::DELIVERY_DELAY)
            || $message->getHeaders()->get(MessageHeaders::DELIVERY_DELAY) <= $this->getCurrentDeliveryTimeShift($message);
    }

    private function dueAtInMilliseconds(Message $message): int
    {
        $delay = $message->getHeaders()->containsKey(MessageHeaders::DELIVERY_DELAY) ? $message->getHeaders()->get(MessageHeaders::DELIVERY_DELAY) : 0;

        return $message->getHeaders()->getTimestamp() * 1000 + $delay;
    }

    /**
     * @inheritDoc
     */
    public function receiveWithTimeout(PollingMetadata $pollingMetadata): ?Message
    {
        return $this->receive();
    }

    public function onConsumerStop(): void
    {
        // No cleanup needed for delayable queue channels
    }

    public function releaseMessagesAwaitingFor(int|Duration|DateTimeInterface $time): void
    {
        $this->releaseMessagesAwaitingFor = $time instanceof Duration ? $time->inMilliseconds() : $time;
    }

    public function __toString()
    {
        return 'in memory delayable: ' . $this->name;
    }

    public function getDefinition(): Definition
    {
        return new Definition(self::class, [$this->name, $this->batchMessagesSupport], 'create');
    }

    public function getCurrentDeliveryTimeShift(Message $message): int
    {
        if ($this->releaseMessagesAwaitingFor instanceof DateTimeInterface) {
            $releaseAt = DatePoint::createFromInterface($this->releaseMessagesAwaitingFor);
            $messageTimestamp = DatePoint::createFromTimestamp($message->getHeaders()->getTimestamp());
            return $releaseAt->durationSince($messageTimestamp)->inMilliseconds();
        }

        return $this->releaseMessagesAwaitingFor;
    }
}
