<?php

declare(strict_types=1);

namespace Ecotone\Test\Flow\Fixture;

use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\InitialState;

/**
 * licence Apache-2.0
 */
#[EventSourcingAggregate]
final readonly class FlowReadonlyOrder
{
    public function __construct(
        #[Identifier] public string $orderId,
        public bool $cancelled,
    ) {
    }

    #[InitialState]
    public static function initialState(): self
    {
        return new self('', false);
    }

    #[CommandHandler('readonly_order.create', endpointId: 'readonly_order.creating')]
    public static function create(array $command): array
    {
        return [new FlowOrderPlaced($command['orderId'])];
    }

    #[CommandHandler('readonly_order.cancel', endpointId: 'readonly_order.cancelling')]
    public function cancel(): array
    {
        return $this->cancelled ? [] : [new FlowOrderCancelled($this->orderId)];
    }

    #[Apply]
    public static function placed(FlowOrderPlaced $event, self $state): self
    {
        return new self($event->orderId, false);
    }

    #[Apply]
    public static function wasCancelled(FlowOrderCancelled $event, self $state): self
    {
        return new self($state->orderId, true);
    }
}
