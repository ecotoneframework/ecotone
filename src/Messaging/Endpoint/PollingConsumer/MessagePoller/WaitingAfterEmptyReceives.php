<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Endpoint\PollingConsumer\MessagePoller;

use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\Gateway\EcotoneClockInterface;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessagePoller;
use Ecotone\Api\Scheduling\DatePoint;
use Ecotone\Api\Scheduling\Duration;

/**
 * licence Apache-2.0
 */
final class WaitingAfterEmptyReceives implements MessagePoller
{
    private const WAITS_IN_MILLISECONDS = [300, 900, 2700];

    private int $emptyReceivesInARow = 0;
    private DatePoint $startedAt;

    public function __construct(private MessagePoller $messagePoller, private EcotoneClockInterface $clock)
    {
        $this->startedAt = $clock->now();
    }

    public function receiveWithTimeout(PollingMetadata $pollingMetadata): ?Message
    {
        $receiveStartedAt = $this->clock->now();
        $message = $this->messagePoller->receiveWithTimeout($pollingMetadata);
        if ($message !== null) {
            $this->emptyReceivesInARow = 0;

            return $message;
        }

        $wait = Duration::milliseconds(self::WAITS_IN_MILLISECONDS[min($this->emptyReceivesInARow, count(self::WAITS_IN_MILLISECONDS) - 1)]);
        $this->emptyReceivesInARow++;
        $nextReceiveAt = $receiveStartedAt->add($wait);
        if ($pollingMetadata->executionTimeLimitInMilliseconds > 0) {
            $nextReceiveAt = min($nextReceiveAt, $this->startedAt->add(Duration::milliseconds($pollingMetadata->executionTimeLimitInMilliseconds)));
        }
        if ($nextReceiveAt > $this->clock->now()) {
            $this->clock->sleep($nextReceiveAt->durationSince($this->clock->now()));
        }

        return null;
    }

    public function onConsumerStop(): void
    {
        $this->messagePoller->onConsumerStop();
    }
}
