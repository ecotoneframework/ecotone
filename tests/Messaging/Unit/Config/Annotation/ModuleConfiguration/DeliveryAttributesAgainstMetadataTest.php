<?php

declare(strict_types=1);

namespace Test\Ecotone\Messaging\Unit\Config\Annotation\ModuleConfiguration;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\ContentType;
use Ecotone\Api\Attribute\Delayed;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Priority;
use Ecotone\Api\Attribute\TimeToLive;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class DeliveryAttributesAgainstMetadataTest extends TestCase
{
    public function test_delay_time_to_live_and_priority_sent_in_metadata_win_over_the_attributes(): void
    {
        $headers = $this->headersOfMessageSentTo('handle', metadata: [
            MessageHeaders::DELIVERY_DELAY => 7,
            MessageHeaders::TIME_TO_LIVE => 8,
            MessageHeaders::PRIORITY => 9,
        ]);

        $this->assertSame(7, $headers[MessageHeaders::DELIVERY_DELAY]);
        $this->assertSame(8, $headers[MessageHeaders::TIME_TO_LIVE]);
        $this->assertSame(9, $headers[MessageHeaders::PRIORITY]);
    }

    public function test_the_attributes_apply_when_metadata_carries_no_value(): void
    {
        $headers = $this->headersOfMessageSentTo('handle', metadata: []);

        $this->assertSame(1000, $headers[MessageHeaders::DELIVERY_DELAY]);
        $this->assertSame(2000, $headers[MessageHeaders::TIME_TO_LIVE]);
        $this->assertSame(3, $headers[MessageHeaders::PRIORITY]);
    }

    public function test_an_attribute_told_to_override_the_value_from_metadata_wins(): void
    {
        $headers = $this->headersOfMessageSentTo('handleOverriding', metadata: [
            MessageHeaders::DELIVERY_DELAY => 7,
            MessageHeaders::TIME_TO_LIVE => 8,
            MessageHeaders::PRIORITY => 9,
            MessageHeaders::CONTENT_TYPE => 'application/x-php',
        ]);

        $this->assertSame(1000, $headers[MessageHeaders::DELIVERY_DELAY]);
        $this->assertSame(2000, $headers[MessageHeaders::TIME_TO_LIVE]);
        $this->assertSame(3, $headers[MessageHeaders::PRIORITY]);
        $this->assertSame('application/json', $headers[MessageHeaders::CONTENT_TYPE]);
    }

    public function test_metadata_published_with_an_event_wins_over_the_attributes_of_its_handler(): void
    {
        $headers = $this->bootstrap()
            ->publishEventWithRouting('order.placed', '{}', metadata: [
                MessageHeaders::DELIVERY_DELAY => 7,
                MessageHeaders::TIME_TO_LIVE => 8,
                MessageHeaders::PRIORITY => 9,
            ])
            ->popRecordedMessagesFrom('async')[0]->getHeaders()->headers();

        $this->assertSame(7, $headers[MessageHeaders::DELIVERY_DELAY]);
        $this->assertSame(8, $headers[MessageHeaders::TIME_TO_LIVE]);
        $this->assertSame(9, $headers[MessageHeaders::PRIORITY]);
    }

    public function test_the_attributes_of_an_event_handler_apply_when_metadata_carries_no_value(): void
    {
        $headers = $this->bootstrap()
            ->publishEventWithRouting('order.placed', '{}')
            ->popRecordedMessagesFrom('async')[0]->getHeaders()->headers();

        $this->assertSame(1000, $headers[MessageHeaders::DELIVERY_DELAY]);
        $this->assertSame(2000, $headers[MessageHeaders::TIME_TO_LIVE]);
        $this->assertSame(3, $headers[MessageHeaders::PRIORITY]);
    }

    private function headersOfMessageSentTo(string $routingKey, array $metadata): array
    {
        return $this->bootstrap()
            ->sendCommandWithRouting($routingKey, '{}', metadata: $metadata)
            ->popRecordedMessagesFrom('async')[0]->getHeaders()->headers();
    }

    private function bootstrap(): FlowTestSupport
    {
        $handler = new class () {
            #[Delayed(1000)]
            #[TimeToLive(2000)]
            #[Priority(3)]
            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(): void
            {
            }

            #[Delayed(1000)]
            #[TimeToLive(2000)]
            #[Priority(3)]
            #[Asynchronous('async')]
            #[EventHandler('order.placed', endpointId: 'whenOrderPlaced.endpoint')]
            public function whenOrderPlaced(): void
            {
            }

            #[Delayed(1000, overrideValueFromMetadata: true)]
            #[TimeToLive(2000, overrideValueFromMetadata: true)]
            #[Priority(3, overrideValueFromMetadata: true)]
            #[ContentType('application/json', overrideValueFromMetadata: true)]
            #[Asynchronous('async')]
            #[CommandHandler('handleOverriding', endpointId: 'handleOverriding.endpoint')]
            public function handleOverriding(): void
            {
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            containerOrAvailableServices: [$handler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('async')],
            enabledModules: [],
            testConfiguration: TestConfiguration::createWithDefaults()->withSpyOnChannel('async'),
        );
    }
}
