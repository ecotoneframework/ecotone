<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Endpoint\PollingConsumer;

use Closure;
use Ecotone\Messaging\Endpoint\ConsumerLifecycle;

/**
 * licence Apache-2.0
 */
interface ConsumerCoroutines
{
    /**
     * @param Closure(): ConsumerLifecycle $createConsumer
     */
    public function consume(string $endpointId, int $coroutines, Closure $createConsumer): void;
}
