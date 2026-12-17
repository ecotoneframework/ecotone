<?php

declare(strict_types=1);

namespace Test\Ecotone\Messaging\Unit\Channel\DeliveryConfirmation;

use Ecotone\Api\ExtensionObject\PollableChannelConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Test\ChannelTestSupport;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;
use Test\Ecotone\Messaging\Fixture\HighThroughputPublishing\AsyncOrderSubscriber;
use Test\Ecotone\Messaging\Fixture\HighThroughputPublishing\FakeTransactionModule;
use Test\Ecotone\Messaging\Fixture\HighThroughputPublishing\InMemoryHighThroughputPublishingChannelBuilder;
use Test\Ecotone\Messaging\Fixture\HighThroughputPublishing\OperationsLog;
use Test\Ecotone\Messaging\Fixture\HighThroughputPublishing\OrderService;
use Test\Ecotone\Messaging\Fixture\HighThroughputPublishing\OrderWasPlaced;

/**
 * licence Apache-2.0
 * @internal
 */
final class HighThroughputPublishingCollectorMatrixTest extends TestCase
{
    public function test_with_collector_disabled_messages_fire_directly_during_handler_and_await_before_commit(): void
    {
        $operationsLog = new OperationsLog();
        $ecotoneLite = $this->bootstrapEcotone($operationsLog, collectorEnabled: false);

        $ecotoneLite->sendCommandWithRouting('order.place', 'espresso');

        $this->assertSame(
            [
                'transaction started',
                'command handler executed',
                'published message to broker',
                'published message to broker',
                'delivery confirmations awaited',
                'delivery confirmations awaited',
                'transaction committed',
            ],
            $operationsLog->getOperations(),
        );
    }

    public function test_messages_are_consumable_from_channel_with_and_without_collector(): void
    {
        foreach ([true, false] as $collectorEnabled) {
            $ecotoneLite = $this->bootstrapEcotone(new OperationsLog(), $collectorEnabled);

            $ecotoneLite->sendCommandWithRouting('order.place', 'espresso');

            $this->assertEquals(
                [new OrderWasPlaced('espresso-1'), new OrderWasPlaced('espresso-2')],
                [
                    ChannelTestSupport::of($ecotoneLite)->receiveMessageFrom('async_orders')->getPayload(),
                    ChannelTestSupport::of($ecotoneLite)->receiveMessageFrom('async_orders')->getPayload(),
                ],
            );
            $this->assertNull(ChannelTestSupport::of($ecotoneLite)->receiveMessageFrom('async_orders'));
        }
    }

    private function bootstrapEcotone(OperationsLog $operationsLog, bool $collectorEnabled): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            [FakeTransactionModule::class],
            [new OrderService($operationsLog), new AsyncOrderSubscriber(), OperationsLog::class => $operationsLog],
            extensionObjects: [
                PollableChannelConfiguration::neverRetry('async_orders')->withCollector($collectorEnabled),
                InMemoryHighThroughputPublishingChannelBuilder::create('async_orders'),
            ],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}
