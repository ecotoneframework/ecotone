<?php

declare(strict_types=1);

namespace Ecotone\Modelling\EventSourcingExecutor;

use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Modelling\ApplyMethod;

/**
 * licence Apache-2.0
 */
final class NextStateEventApplier implements EventApplier
{
    public const STATE_HEADER = 'ecotone_modelling_apply_state';

    /**
     * @param class-string $className
     */
    public function __construct(
        private string $className,
        private AggregateMethodInvoker $aggregateMethodInvoker,
        private MessageBuilder $messageBuilder,
        private string $initialStateMethodName,
    ) {
    }

    public function initialState(): object
    {
        return $this->className::{$this->initialStateMethodName}();
    }

    public function apply(object $state, ApplyMethod $applyMethod, object $event, array $metadata): object
    {
        return $this->aggregateMethodInvoker->executeMethod(
            aggregate: $state,
            applyMethod: $applyMethod,
            message: $this->messageBuilder->withPayload($event)
                ->setMultipleHeaders($metadata)
                ->setHeader(self::STATE_HEADER, $state)
                ->build(),
        );
    }
}
