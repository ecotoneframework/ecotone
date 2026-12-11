<?php

declare(strict_types=1);

namespace Test\Ecotone\Messaging\Unit\Config\Annotation\ModuleConfiguration;

use DateTimeImmutable;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Delayed;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ExtensionObject\CombinedMessageChannel;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Scheduling\Duration;
use Ecotone\Messaging\Config\ConfigurationException;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class DeliveryAttributesRefusedByChannelTest extends TestCase
{
    public function test_a_delayed_handler_on_a_channel_that_does_not_delay_messages_is_refused_at_bootstrap(): void
    {
        $handler = $this->delayedHandler();

        $this->expectExceptionMessage('Handler ' . $handler::class . '::handle (endpoint `orders.endpoint`) has #[Delayed], but message channel `orders` does not delay messages, so the message would be handled as soon as it is sent. Remove #[Delayed] from this handler, or send it through a message channel that delays messages.');

        EcotoneLite::bootstrapFlowTesting(
            containerOrAvailableServices: [$handler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('orders', delayable: false)],
            enabledModules: [],
        );
    }

    public function test_a_delayed_handler_on_a_channel_that_delays_messages_is_handled_after_the_delay(): void
    {
        $handler = $this->delayedHandler();

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            containerOrAvailableServices: [$handler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('orders')],
            enabledModules: [],
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00'),
        );

        $ecotone->sendCommandWithRouting('order', 'coffee')->run('orders');
        $this->assertSame([], $ecotone->sendQueryWithRouting('orders'));

        $ecotone->advanceTimeBy(Duration::seconds(1))->run('orders');
        $this->assertSame(['coffee'], $ecotone->sendQueryWithRouting('orders'));
    }

    public function test_a_delayed_handler_on_combined_channels_is_delayed_by_the_first_channel_when_the_second_does_not_delay(): void
    {
        $handler = $this->delayedHandlerOnCombinedChannels();

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            containerOrAvailableServices: [$handler],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('outbox'),
                SimpleMessageChannelBuilder::createQueueChannel('orders', delayable: false),
            ],
            enabledModules: [],
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00'),
        );

        $ecotone->sendCommandWithRouting('order', 'coffee')->run('outbox')->run('orders');
        $this->assertSame([], $ecotone->sendQueryWithRouting('orders'));

        $ecotone->advanceTimeBy(Duration::seconds(1))->run('outbox')->run('orders');
        $this->assertSame(['coffee'], $ecotone->sendQueryWithRouting('orders'));
    }

    public function test_a_delayed_handler_on_combined_channels_is_not_delayed_a_second_time_by_the_second_channel(): void
    {
        $handler = $this->delayedHandlerOnCombinedChannels();

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            containerOrAvailableServices: [$handler],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('outbox'),
                SimpleMessageChannelBuilder::createQueueChannel('orders'),
            ],
            enabledModules: [],
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00'),
        );

        $ecotone->sendCommandWithRouting('order', 'coffee');
        $ecotone->advanceTimeBy(Duration::seconds(1))->run('outbox')->run('orders');

        $this->assertSame(['coffee'], $ecotone->sendQueryWithRouting('orders'));
    }

    public function test_a_delayed_handler_on_combined_channels_whose_first_channel_does_not_delay_is_refused_at_bootstrap(): void
    {
        $handler = $this->delayedHandlerOnCombinedChannels();

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Handler ' . $handler::class . '::handle (endpoint `orders.endpoint`) has #[Delayed], but message channel `outbox` does not delay messages, and it is the first of the combined message channels `outbox`, `orders`, the only one a message is delayed in, so the message would be handled as soon as it is sent. Remove #[Delayed] from this handler, or put a message channel that delays messages first.');

        EcotoneLite::bootstrapFlowTesting(
            containerOrAvailableServices: [$handler],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('outbox', delayable: false),
                SimpleMessageChannelBuilder::createQueueChannel('orders'),
            ],
            enabledModules: [],
        );
    }

    public function test_a_delayed_handler_on_a_combined_message_channel_whose_first_channel_does_not_delay_is_refused_at_bootstrap(): void
    {
        $handler = new class () {
            #[Delayed(1000)]
            #[Asynchronous('outbox_then_orders')]
            #[CommandHandler('order', endpointId: 'orders.endpoint')]
            public function handle(string $order): void
            {
            }
        };

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Handler ' . $handler::class . '::handle (endpoint `orders.endpoint`) has #[Delayed], but message channel `outbox` does not delay messages, and it is the first of the combined message channels `outbox`, `orders`, the only one a message is delayed in, so the message would be handled as soon as it is sent. Remove #[Delayed] from this handler, or put a message channel that delays messages first.');

        EcotoneLite::bootstrapFlowTesting(
            containerOrAvailableServices: [$handler],
            extensionObjects: [
                CombinedMessageChannel::create('outbox_then_orders', ['outbox', 'orders']),
                SimpleMessageChannelBuilder::createQueueChannel('outbox', delayable: false),
                SimpleMessageChannelBuilder::createQueueChannel('orders'),
            ],
            enabledModules: [],
        );
    }

    public function test_the_refusal_names_combined_channels_whose_names_hold_a_percent_sign(): void
    {
        $handler = new class () {
            #[Delayed(1000)]
            #[Asynchronous(['outbox_100%s', 'orders_%d'])]
            #[CommandHandler('order', endpointId: 'orders.endpoint')]
            public function handle(string $order): void
            {
            }
        };

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Handler ' . $handler::class . '::handle (endpoint `orders.endpoint`) has #[Delayed], but message channel `outbox_100%s` does not delay messages, and it is the first of the combined message channels `outbox_100%s`, `orders_%d`, the only one a message is delayed in, so the message would be handled as soon as it is sent. Remove #[Delayed] from this handler, or put a message channel that delays messages first.');

        EcotoneLite::bootstrapFlowTesting(
            containerOrAvailableServices: [$handler],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('outbox_100%s', delayable: false),
                SimpleMessageChannelBuilder::createQueueChannel('orders_%d'),
            ],
            enabledModules: [],
        );
    }

    private function delayedHandlerOnCombinedChannels(): object
    {
        return new class () {
            private array $orders = [];

            #[Delayed(1000)]
            #[Asynchronous(['outbox', 'orders'])]
            #[CommandHandler('order', endpointId: 'orders.endpoint')]
            public function handle(string $order): void
            {
                $this->orders[] = $order;
            }

            #[QueryHandler('orders')]
            public function orders(): array
            {
                return $this->orders;
            }
        };
    }

    private function delayedHandler(): object
    {
        return new class () {
            private array $orders = [];

            #[Delayed(1000)]
            #[Asynchronous('orders')]
            #[CommandHandler('order', endpointId: 'orders.endpoint')]
            public function handle(string $order): void
            {
                $this->orders[] = $order;
            }

            #[QueryHandler('orders')]
            public function orders(): array
            {
                return $this->orders;
            }
        };
    }
}
