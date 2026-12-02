<?php

declare(strict_types=1);

namespace Test\Ecotone\Modelling\Unit;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Headers;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Messaging\MessageHeaders;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Uid\Uuid;
use Test\Ecotone\Modelling\Fixture\MetadataPropagating\FakeLoggingGateway;
use Test\Ecotone\Modelling\Fixture\MetadataPropagating\FakeLoggingService;
use Test\Ecotone\Modelling\Fixture\MetadataPropagating\OrderService;
use Test\Ecotone\Modelling\Fixture\MetadataPropagating\PropagatingGateway;
use Test\Ecotone\Modelling\Fixture\MetadataPropagating\PropagatingOrderService;

/**
 * @covers \Ecotone\Modelling\MessageHandling\MetadataPropagator\MessageHeadersPropagatorInterceptor
 * @internal
 */
/**
 * licence Apache-2.0
 * @internal
 */
final class HeaderPropagationTest extends TestCase
{
    public function test_will_provide_propagate_correlation_id_header()
    {
        $ecotoneTestSupport = EcotoneLite::bootstrapFlowTesting(
            [],
            [new OrderService()],
            enabledModules: [],
        );

        $messageId = Uuid::v7()->toRfc4122();
        $correlationId = Uuid::v7()->toRfc4122();

        $headers = $ecotoneTestSupport
            ->sendCommandWithRouting(
                'placeOrder',
                metadata: [
                    MessageHeaders::MESSAGE_ID => $messageId,
                    MessageHeaders::MESSAGE_CORRELATION_ID => $correlationId,
                ]
            )
            ->popRecordedEventHeaders()[0];

        $this->assertNotSame($messageId, $headers->getMessageId());
        $this->assertSame($correlationId, $headers->getCorrelationId());
    }

    public function test_will_provide_message_parent_id_if_message_id_have_changed()
    {
        $ecotoneTestSupport = EcotoneLite::bootstrapFlowTesting(
            [],
            [new OrderService()],
            enabledModules: [],
        );

        $messageId = Uuid::v7()->toRfc4122();
        $headers = $ecotoneTestSupport
            ->sendCommandWithRouting(
                'placeOrder',
                metadata: [
                    MessageHeaders::MESSAGE_ID => $messageId,
                ]
            )
            ->popRecordedEventHeaders()[0];

        $this->assertNotSame($messageId, $headers->getMessageId());
        $this->assertSame($messageId, $headers->getParentId());
    }

    public function test_will_not_provide_message_parent_id_if_message_id_is_same()
    {
        $ecotoneTestSupport = EcotoneLite::bootstrapFlowTesting(
            [],
            [new OrderService()],
            enabledModules: [],
        );

        $messageId = Uuid::v7()->toRfc4122();
        $headers = $ecotoneTestSupport
            ->sendCommandWithRouting(
                'placeOrderAndPropagateMetadata',
                metadata: [
                    MessageHeaders::MESSAGE_ID => $messageId,
                ]
            )
            ->popRecordedEventHeaders()[0];

        $this->assertSame($messageId, $headers->getMessageId());
        $this->assertNull($headers->getParentId());
    }

    public function test_will_propagate_custom_message_gateway()
    {
        $ecotoneTestSupport = EcotoneLite::bootstrapFlowTesting(
            [PropagatingGateway::class],
            [new OrderService(), new PropagatingOrderService()],
            enabledModules: [],
        );

        $ecotoneTestSupport->getGateway(PropagatingGateway::class)->placeOrderWithPropagation([
            'token' => '123',
        ]);

        $headers = $ecotoneTestSupport->popRecordedEventHeaders()[0];

        $this->assertSame('123', $headers->get('token'));
    }

    public function test_will_not_propagate_when_propagation_of_message_gateway_is_disabled()
    {
        $ecotoneTestSupport = EcotoneLite::bootstrapFlowTesting(
            [PropagatingGateway::class],
            [new OrderService(), new PropagatingOrderService()],
            enabledModules: [],
        );

        $ecotoneTestSupport->getGateway(PropagatingGateway::class)->placeOrderWithoutPropagation([
            'token' => '123',
        ]);

        $headers = $ecotoneTestSupport->popRecordedEventHeaders()[0];

        $this->assertFalse($headers->containsKey('token'));
    }

    public function test_interceptors_which_do_not_propagate_do_not_affect_event_bus_propagation()
    {
        $ecotoneTestSupport = EcotoneLite::bootstrapFlowTesting(
            [FakeLoggingGateway::class, PropagatingGateway::class],
            [new OrderService(), new FakeLoggingService()],
            enabledModules: [],
        );

        $ecotoneTestSupport->getGateway(PropagatingGateway::class)->placeOrderWithPropagation([
            'token' => '123',
        ]);

        $headers = $ecotoneTestSupport->popRecordedEventHeaders()[0];

        $this->assertSame('123', $headers->get('token'));
    }

    public function test_a_message_handled_by_a_consumer_started_from_the_console_keeps_its_own_correlation_id(): void
    {
        $orders = new class () {
            public array $handled = [];

            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'order.placing')]
            public function place(string $orderId, #[Headers] array $headers): void
            {
                $this->handled[] = ['correlationId' => $headers[MessageHeaders::MESSAGE_CORRELATION_ID], 'parentId' => $headers[MessageHeaders::PARENT_MESSAGE_ID] ?? null];
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$orders::class],
            containerOrAvailableServices: [$orders],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('orders')],
            enabledModules: [],
        );
        $ecotone->sendCommandWithRouting('order.place', '1', metadata: [MessageHeaders::MESSAGE_CORRELATION_ID => 'c0ffee00-0000-4000-8000-00000000000a']);
        $ecotone->sendCommandWithRouting('order.place', '2', metadata: [MessageHeaders::MESSAGE_CORRELATION_ID => 'c0ffee00-0000-4000-8000-00000000000b']);

        $ecotone->runConsoleCommand('ecotone:run', ['consumerName' => 'orders', 'finishWhenNoMessages' => true]);

        $this->assertSame([
            ['correlationId' => 'c0ffee00-0000-4000-8000-00000000000a', 'parentId' => null],
            ['correlationId' => 'c0ffee00-0000-4000-8000-00000000000b', 'parentId' => null],
        ], $orders->handled);
    }

    public function test_a_message_redelivered_to_a_consumer_started_from_the_console_after_its_handler_failed_keeps_its_own_correlation_id(): void
    {
        $orders = new class () {
            public array $handled = [];
            public array $failed = [];

            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'order.placing')]
            public function place(string $orderId, #[Headers] array $headers): void
            {
                if ($orderId === '1' && $this->failed === []) {
                    $this->failed[] = $headers[MessageHeaders::MESSAGE_CORRELATION_ID];

                    throw new RuntimeException('order 1 failed');
                }
                $this->handled[$orderId] = ['correlationId' => $headers[MessageHeaders::MESSAGE_CORRELATION_ID], 'parentId' => $headers[MessageHeaders::PARENT_MESSAGE_ID] ?? null];
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$orders::class],
            containerOrAvailableServices: [$orders],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('orders')],
            enabledModules: [],
        );
        $ecotone->sendCommandWithRouting('order.place', '1', metadata: [MessageHeaders::MESSAGE_CORRELATION_ID => 'c0ffee00-0000-4000-8000-00000000000a']);
        $ecotone->sendCommandWithRouting('order.place', '2', metadata: [MessageHeaders::MESSAGE_CORRELATION_ID => 'c0ffee00-0000-4000-8000-00000000000b']);

        try {
            $ecotone->runConsoleCommand('ecotone:run', ['consumerName' => 'orders', 'finishWhenNoMessages' => true]);
        } catch (RuntimeException) {
        }
        $ecotone->runConsoleCommand('ecotone:run', ['consumerName' => 'orders', 'finishWhenNoMessages' => true]);

        ksort($orders->handled);
        $this->assertSame(['c0ffee00-0000-4000-8000-00000000000a'], $orders->failed);
        $this->assertSame(
            [
                '1' => ['correlationId' => 'c0ffee00-0000-4000-8000-00000000000a', 'parentId' => null],
                '2' => ['correlationId' => 'c0ffee00-0000-4000-8000-00000000000b', 'parentId' => null],
            ],
            $orders->handled,
        );
    }
}
