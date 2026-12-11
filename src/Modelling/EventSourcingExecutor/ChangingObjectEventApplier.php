<?php

declare(strict_types=1);

namespace Ecotone\Modelling\EventSourcingExecutor;

use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Modelling\ApplyMethod;

/**
 * licence Apache-2.0
 */
final class ChangingObjectEventApplier implements EventApplier
{
    /**
     * @param class-string $className
     */
    public function __construct(
        private string $className,
        private AggregateMethodInvoker $aggregateMethodInvoker,
        private MessageBuilder $messageBuilder,
    ) {
    }

    public function initialState(): object
    {
        return new $this->className();
    }

    public function apply(object $state, ApplyMethod $applyMethod, object $event, array $metadata): object
    {
        $this->aggregateMethodInvoker->executeMethod(
            aggregate: $state,
            applyMethod: $applyMethod,
            message: $this->messageBuilder->withPayload($event)->setMultipleHeaders($metadata)->build(),
        );

        return $state;
    }
}
