<?php

declare(strict_types=1);

namespace Test\Ecotone\Messaging\Fixture\Handler\ClosureInAttribute;

use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\DecisionBoundary;
use Ecotone\Api\Attribute\DecisionModel;
use Ecotone\Api\Attribute\EventTag;
use Ecotone\Api\Attribute\Fetch;
use Ecotone\Api\Attribute\Payload;
use Ecotone\Api\EventSourcing\EventCriteria;
use Test\Ecotone\Messaging\Fixture\FetchAggregate\PlaceOrder;

/**
 * licence Apache-2.0
 */
final class FetchClosureDecisionService
{
    #[DecisionBoundary]
    public static function boundary(PlaceOrder $command): EventCriteria
    {
        return EventCriteria::tag('order', $command->getOrderId());
    }

    #[CommandHandler(endpointId: 'flow.fetchClosure')]
    public function place(
        PlaceOrder $command,
        #[Fetch(static function (#[Payload] PlaceOrder $command): string {
            return FetchClosureUserScope::of($command->getUserId());
        })] FetchClosureUserOrders $userOrders
    ): array {
        return [new FetchClosureOrderWasPlaced($command->getOrderId())];
    }
}

final class FetchClosureUserScope
{
    public static function of(?string $userId): string
    {
        return (string) $userId;
    }
}

final class FetchClosureOrderWasPlaced
{
    public function __construct(#[EventTag('order')] public string $orderId, #[EventTag('user')] public string $userId = '')
    {
    }
}

#[DecisionModel(tags: ['user'])]
final class FetchClosureUserOrders
{
    #[Apply]
    public function placed(FetchClosureOrderWasPlaced $event): void
    {
    }
}
