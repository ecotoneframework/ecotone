<?php

declare(strict_types=1);

namespace Test\Ecotone\Messaging\Unit\Channel;

use DateTimeImmutable;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Delayed;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Priority;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\FinalFailureStrategy;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Scheduling\Duration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * licence Apache-2.0
 * @internal
 */
final class AsynchronousHandlerPriorityTest extends TestCase
{
    #[DataProvider('in_memory_channels')]
    public function test_a_message_of_a_handler_with_higher_priority_is_handled_before_the_ones_waiting(bool $delayable): void
    {
        $ecotone = $this->bootstrap($delayable);

        $ecotone->sendCommandWithRouting('order.standard', 'espresso');
        $ecotone->sendCommandWithRouting('order.urgent', 'flat white');
        $ecotone->sendCommandWithRouting('order.standard', 'latte');
        $ecotone->sendCommandWithRouting('order.urgent', 'cortado');

        $this->assertSame(
            ['flat white', 'cortado', 'espresso', 'latte'],
            $ecotone->run('orders')->sendQueryWithRouting('order.handled'),
        );
    }

    #[DataProvider('in_memory_channels')]
    public function test_a_message_of_a_handler_with_lower_priority_is_handled_after_the_ones_without_any(bool $delayable): void
    {
        $ecotone = $this->bootstrap($delayable);

        $ecotone->sendCommandWithRouting('order.whenever', 'decaf');
        $ecotone->sendCommandWithRouting('order.standard', 'espresso');
        $ecotone->sendCommandWithRouting('order.explicitDefault', 'mocha');
        $ecotone->sendCommandWithRouting('order.standard', 'latte');

        $this->assertSame(
            ['espresso', 'mocha', 'latte', 'decaf'],
            $ecotone->run('orders')->sendQueryWithRouting('order.handled'),
        );
    }

    #[DataProvider('in_memory_channels')]
    public function test_priority_sent_in_metadata_decides_the_order(bool $delayable): void
    {
        $ecotone = $this->bootstrap($delayable);

        $ecotone->sendCommandWithRouting('order.standard', 'espresso');
        $ecotone->sendCommandWithRouting('order.standard', 'latte', metadata: [MessageHeaders::PRIORITY => 10]);
        $ecotone->sendCommandWithRouting('order.urgent', 'flat white');

        $this->assertSame(
            ['latte', 'flat white', 'espresso'],
            $ecotone->run('orders')->sendQueryWithRouting('order.handled'),
        );
    }

    public function test_a_delayed_message_with_higher_priority_goes_first_once_it_is_due(): void
    {
        $handler = new class () {
            private array $handled = [];

            #[Asynchronous('orders')]
            #[CommandHandler('order.standard', endpointId: 'order.standard.endpoint')]
            public function standard(string $order): void
            {
                $this->handled[] = $order;
            }

            #[Priority(5)]
            #[Delayed(10000)]
            #[Asynchronous('orders')]
            #[CommandHandler('order.urgentLater', endpointId: 'order.urgentLater.endpoint')]
            public function urgentLater(string $order): void
            {
                $this->handled[] = $order;
            }

            #[QueryHandler('order.handled')]
            public function handled(): array
            {
                return $this->handled;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            [$handler::class],
            [$handler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('orders')],
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00'),
        );

        $ecotone->sendCommandWithRouting('order.urgentLater', 'flat white');
        $ecotone->sendCommandWithRouting('order.standard', 'espresso');

        $this->assertSame(['espresso'], $ecotone->run('orders')->sendQueryWithRouting('order.handled'));

        $ecotone->sendCommandWithRouting('order.standard', 'latte');
        $ecotone->advanceTimeBy(Duration::seconds(10));

        $this->assertSame(
            ['espresso', 'flat white', 'latte'],
            $ecotone->run('orders')->sendQueryWithRouting('order.handled'),
        );
    }

    #[DataProvider('in_memory_channels')]
    public function test_a_failed_message_released_back_to_the_channel_keeps_its_priority(bool $delayable): void
    {
        $handler = new class () {
            private array $handled = [];
            private bool $failed = false;

            #[Asynchronous('orders')]
            #[CommandHandler('order.standard', endpointId: 'order.standard.endpoint')]
            public function standard(string $order): void
            {
                $this->handled[] = $order;
            }

            #[Priority(5)]
            #[Asynchronous('orders')]
            #[CommandHandler('order.urgent', endpointId: 'order.urgent.endpoint')]
            public function urgent(string $order): void
            {
                if (! $this->failed) {
                    $this->failed = true;
                    throw new RuntimeException('the first attempt fails');
                }
                $this->handled[] = $order;
            }

            #[QueryHandler('order.handled')]
            public function handled(): array
            {
                return $this->handled;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            [$handler::class],
            [$handler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('orders', delayable: $delayable, finalFailureStrategy: FinalFailureStrategy::RELEASE)],
        );

        $ecotone->sendCommandWithRouting('order.urgent', 'flat white');
        $ecotone->run('orders', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, stopOnError: false));
        $ecotone->sendCommandWithRouting('order.standard', 'espresso');

        $this->assertSame(
            ['flat white', 'espresso'],
            $ecotone->run('orders', ExecutionPollingMetadata::createWithTestingSetup(stopOnError: false))->sendQueryWithRouting('order.handled'),
        );
    }

    #[DataProvider('in_memory_channels')]
    public function test_the_subscriber_of_an_event_with_higher_priority_handles_it_before_the_ones_waiting(bool $delayable): void
    {
        $subscribers = new class () {
            private array $handled = [];

            #[Asynchronous('orders')]
            #[EventHandler('order.placed', endpointId: 'order.notifying')]
            public function notify(string $order): void
            {
                $this->handled[] = "notify {$order}";
            }

            #[Priority(5)]
            #[Asynchronous('orders')]
            #[EventHandler('order.placed', endpointId: 'order.reserving')]
            public function reserve(string $order): void
            {
                $this->handled[] = "reserve {$order}";
            }

            #[QueryHandler('order.handled')]
            public function handled(): array
            {
                return $this->handled;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            [$subscribers::class],
            [$subscribers],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('orders', delayable: $delayable)],
        );

        $ecotone->publishEventWithRouting('order.placed', 'A');
        $ecotone->publishEventWithRouting('order.placed', 'B');

        $this->assertSame(
            ['reserve A', 'reserve B', 'notify A', 'notify B'],
            $ecotone->run('orders')->sendQueryWithRouting('order.handled'),
        );
    }

    public static function in_memory_channels(): array
    {
        return [
            'delaying messages' => [true],
            'not delaying messages' => [false],
        ];
    }

    private function bootstrap(bool $delayable): FlowTestSupport
    {
        $handler = new class () {
            private array $handled = [];

            #[Asynchronous('orders')]
            #[CommandHandler('order.standard', endpointId: 'order.standard.endpoint')]
            public function standard(string $order): void
            {
                $this->handled[] = $order;
            }

            #[Priority]
            #[Asynchronous('orders')]
            #[CommandHandler('order.explicitDefault', endpointId: 'order.explicitDefault.endpoint')]
            public function explicitDefault(string $order): void
            {
                $this->handled[] = $order;
            }

            #[Priority(5)]
            #[Asynchronous('orders')]
            #[CommandHandler('order.urgent', endpointId: 'order.urgent.endpoint')]
            public function urgent(string $order): void
            {
                $this->handled[] = $order;
            }

            #[Priority(-1)]
            #[Asynchronous('orders')]
            #[CommandHandler('order.whenever', endpointId: 'order.whenever.endpoint')]
            public function whenever(string $order): void
            {
                $this->handled[] = $order;
            }

            #[QueryHandler('order.handled')]
            public function handled(): array
            {
                return $this->handled;
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            [$handler::class],
            [$handler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('orders', delayable: $delayable)],
        );
    }
}
