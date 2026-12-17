<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Endpoint\PollingConsumer;

use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\Gateway\EcotoneClockInterface;
use Ecotone\Api\Scheduling\Duration;
use Ecotone\Messaging\Endpoint\ConsumerLifecycle;

/**
 * licence Apache-2.0
 */
final class ContinuousPollingConsumer implements ConsumerLifecycle
{
    private bool $hasInitialDelayPassed = false;

    public function __construct(
        private PollToGatewayTaskExecutor $taskExecutor,
        private PollingMetadata $pollingMetadata,
        private EcotoneClockInterface $clock,
    ) {
    }

    public function run(): void
    {
        if (! $this->hasInitialDelayPassed) {
            $this->hasInitialDelayPassed = true;
            if ($this->pollingMetadata->initialDelayInMilliseconds > 0) {
                $this->clock->sleep(Duration::milliseconds($this->pollingMetadata->initialDelayInMilliseconds));
            }
        }

        $this->taskExecutor->execute($this->pollingMetadata);
    }

    public function stop(): void
    {
    }

    public function isRunningInSeparateThread(): bool
    {
        return true;
    }
}
