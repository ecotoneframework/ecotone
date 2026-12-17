<?php

declare(strict_types=1);

namespace Test\Ecotone\Messaging\Execution;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\Collected;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Gathered;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Scheduled;
use Ecotone\Api\Attribute\Splitter;
use Ecotone\Api\ExtensionObject\DynamicMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\CollectedMessages;
use Ecotone\Api\Messaging\GatheredParts;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Support\LicensingException;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class ConsumerCoroutinesRefusedTest extends TestCase
{
    private const SCHEDULED_ENDPOINT_REFUSAL = 'Endpoint `report.schedule` is set to run on 2 coroutines, but it runs on a schedule instead of consuming a channel, so every coroutine would run each scheduled execution again. '
        . 'Leave out the `coroutines` option of ecotone:run, ExecutionPollingMetadata::withCoroutines() and PollingMetadata::withCoroutines() for this endpoint. '
        . 'To do its work on coroutines, let it send messages to an #[Asynchronous] handler and run that channel\'s consumer on coroutines.';
    private const STREAM_CONSUMER_REFUSAL = 'Consumer `shipments` is set to consume on 3 coroutines, but it reads %s (a RabbitMQ stream or an in-memory streaming channel read directly or through a dynamic channel, or a Kafka topic read through a dynamic channel; a dynamic channel with a custom receiving strategy counts as reading every stream channel of the application), where the position of the last handled message is what gets committed. '
        . 'A coroutine finishing a later message would commit past an earlier message another coroutine is still handling, so that message is never handled when the process stops, and the messages are handled out of order. A dynamic channel takes turns between the channels it reads, so a coroutine waiting for partitions of one Kafka topic stops reading the others. '
        . 'Leave out the `coroutines` option of ecotone:run, ExecutionPollingMetadata::withCoroutines() and PollingMetadata::withCoroutines() for this consumer. '
        . 'To handle more of its messages at once: a Kafka topic is consumed on coroutines by the consumer of its own channel or #[KafkaConsumer], where each coroutine is given its own partitions; a RabbitMQ stream is read in order by one consumer, so let its handler send the work to an #[Asynchronous] queue channel and consume that channel on coroutines. A dynamic channel whose custom receiving strategy reads only queue channels can consume on coroutines when it receives through DynamicMessageChannelBuilder::createRoundRobin(), createRoundRobinWithDifferentChannels() or createThrottlingStrategy() naming those channels.';

    private const GATHERED_HANDLER_REFUSAL = 'Consumer `summaries` is set to consume on 3 coroutines, but it handles the messages of #[Gathered] handler `%s::summarize` (endpoint `import.summary.handler`): parts finishing together would be recorded in their group at the same time, all but one would lose the group\'s optimistic write on every attempt until the instant retries run out, and a group missing those parts is never gathered. '
        . 'Leave out the `coroutines` option of ecotone:run, ExecutionPollingMetadata::withCoroutines() and PollingMetadata::withCoroutines() for this consumer. '
        . 'To handle more messages at once, keep the handlers doing the work of the parts on another channel and consume that channel on coroutines.';
    private const COLLECTED_HANDLER_REFUSAL = 'Consumer `search` is set to consume on 3 coroutines, but it handles the messages of #[Collected] handler `%s::index` (endpoint `product.index.handler`): messages arriving together would be recorded in their batch at the same time, all but one would lose the batch\'s optimistic write on every attempt until the instant retries run out, and those messages are missing from the batch. '
        . 'Leave out the `coroutines` option of ecotone:run, ExecutionPollingMetadata::withCoroutines() and PollingMetadata::withCoroutines() for this consumer. '
        . 'To handle more messages at once, keep handlers that should run at once on another channel and consume that channel on coroutines.';

    private const WITHOUT_LICENCE_REFUSAL = 'Consumer `shipments` is set to consume on 3 coroutines, which is available only with an Ecotone Enterprise licence, and this application runs without one. '
        . 'Either provide a licence key (see https://docs.ecotone.tech/enterprise), '
        . 'or consume one message at a time: leave out the `coroutines` option of ecotone:run, ExecutionPollingMetadata::withCoroutines() and PollingMetadata::withCoroutines(). '
        . 'To handle more messages at once without a licence, start more processes of this consumer.';

    public function test_consuming_on_coroutines_passed_when_running_the_consumer_is_refused_without_an_enterprise_licence(): void
    {
        $ecotone = $this->bootstrapShipments(licenceKey: null);

        $this->expectException(LicensingException::class);
        $this->expectExceptionMessage(self::WITHOUT_LICENCE_REFUSAL);

        $ecotone->run('shipments', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withCoroutines(3));
    }

    public function test_consuming_on_the_coroutines_option_of_the_console_command_is_refused_without_an_enterprise_licence(): void
    {
        $ecotone = $this->bootstrapShipments(licenceKey: null);

        $this->expectException(LicensingException::class);
        $this->expectExceptionMessage(self::WITHOUT_LICENCE_REFUSAL);

        $ecotone->runConsoleCommand('ecotone:run', ['consumerName' => 'shipments', 'coroutines' => 3, 'finishWhenNoMessages' => true]);
    }

    public function test_coroutines_in_the_polling_metadata_are_refused_without_an_enterprise_licence_when_the_application_boots(): void
    {
        $this->expectException(LicensingException::class);
        $this->expectExceptionMessage(self::WITHOUT_LICENCE_REFUSAL);

        $this->bootstrapShipments(PollingMetadata::create('shipments')->withCoroutines(3), licenceKey: null);
    }

    public function test_one_coroutine_consumes_without_an_enterprise_licence(): void
    {
        $ecotone = $this->bootstrapShipments(PollingMetadata::create('shipments')->withCoroutines(1), licenceKey: null);
        $ecotone->sendCommandWithRouting('shipment.ship');

        $ecotone->runConsoleCommand('ecotone:run', ['consumerName' => 'shipments', 'coroutines' => 1, 'finishWhenNoMessages' => true]);

        $this->assertSame(1, $ecotone->sendQueryWithRouting('shipment.shipped'));
    }

    public function test_consuming_on_coroutines_passed_when_running_the_consumer_is_refused_without_a_coroutine_runtime(): void
    {
        $this->requireNoCoroutineRuntime();
        $ecotone = $this->bootstrapShipments();

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(
            'Consumer `shipments` is set to consume on 4 coroutines, but this PHP has neither the openswoole nor the swoole extension loaded, so there is nothing to run coroutines on. '
            . 'Install one of the extensions for the PHP that runs the consumer, or consume one message at a time: leave out the `coroutines` option of ecotone:run, ExecutionPollingMetadata::withCoroutines() and PollingMetadata::withCoroutines(). '
            . 'To handle more messages at once without coroutines, start more processes of this consumer.'
        );

        $ecotone->run('shipments', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withCoroutines(4));
    }

    public function test_consuming_on_coroutines_of_the_polling_metadata_is_refused_without_a_coroutine_runtime(): void
    {
        $this->requireNoCoroutineRuntime();
        $ecotone = $this->bootstrapShipments(PollingMetadata::create('shipments')->withCoroutines(2));

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Consumer `shipments` is set to consume on 2 coroutines, but this PHP has neither the openswoole nor the swoole extension loaded');

        $ecotone->run('shipments', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
    }

    public function test_consuming_on_coroutines_of_the_console_command_is_refused_without_a_coroutine_runtime(): void
    {
        $this->requireNoCoroutineRuntime();
        $ecotone = $this->bootstrapShipments();

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Consumer `shipments` is set to consume on 3 coroutines, but this PHP has neither the openswoole nor the swoole extension loaded');

        $ecotone->runConsoleCommand('ecotone:run', ['consumerName' => 'shipments', 'coroutines' => 3, 'finishWhenNoMessages' => true]);
    }

    public function test_one_coroutine_consumes_without_a_coroutine_runtime(): void
    {
        $ecotone = $this->bootstrapShipments(PollingMetadata::create('shipments')->withCoroutines(1));
        $ecotone->sendCommandWithRouting('shipment.ship');

        $ecotone->run('shipments', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withCoroutines(1));

        $this->assertSame(1, $ecotone->sendQueryWithRouting('shipment.shipped'));
    }

    public function test_polling_metadata_with_less_than_one_coroutine_is_refused(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(
            'Consumer `shipments` cannot consume on 0 coroutines: a consumer needs at least one. '
            . 'Pass a positive number to PollingMetadata::withCoroutines(), or leave it out to consume one message at a time.'
        );

        PollingMetadata::create('shipments')->withCoroutines(0);
    }

    public function test_execution_polling_metadata_with_less_than_one_coroutine_is_refused(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(
            'A consumer cannot consume on -1 coroutines: it needs at least one. '
            . 'Pass a positive number to ExecutionPollingMetadata::withCoroutines() or to the `coroutines` option of ecotone:run, or leave it out to consume one message at a time.'
        );

        ExecutionPollingMetadata::createWithDefaults()->withCoroutines(-1);
    }

    public function test_polling_metadata_constructed_with_less_than_one_coroutine_is_refused_when_the_application_boots(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(
            'Consumer `shipments` cannot consume on 0 coroutines: a consumer needs at least one. '
            . 'Pass a positive number as `coroutines` of PollingMetadata, or leave it out to consume one message at a time.'
        );

        $this->bootstrapShipments(new PollingMetadata('shipments', coroutines: 0));
    }

    public function test_scheduled_endpoint_is_refused_to_run_on_coroutines_passed_when_running_it(): void
    {
        $ecotone = $this->bootstrapReports();

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(self::SCHEDULED_ENDPOINT_REFUSAL);

        $ecotone->run('report.schedule', ExecutionPollingMetadata::createWithTestingSetup()->withCoroutines(2));
    }

    public function test_scheduled_endpoint_is_refused_to_run_on_the_coroutines_option_of_the_console_command(): void
    {
        $ecotone = $this->bootstrapReports();

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(self::SCHEDULED_ENDPOINT_REFUSAL);

        $ecotone->runConsoleCommand('ecotone:run', ['consumerName' => 'report.schedule', 'handledMessageLimit' => 1, 'coroutines' => 2]);
    }

    public function test_scheduled_endpoint_with_coroutines_in_its_polling_metadata_is_refused_when_the_application_boots(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(self::SCHEDULED_ENDPOINT_REFUSAL);

        $this->bootstrapReports(PollingMetadata::create('report.schedule')->withCoroutines(2));
    }

    public function test_consumer_of_a_stream_is_refused_to_consume_on_coroutines_passed_when_running_it(): void
    {
        $ecotone = $this->bootstrapShipments(channel: SimpleMessageChannelBuilder::createStreamingChannel('shipments'));

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(sprintf(self::STREAM_CONSUMER_REFUSAL, 'a stream'));

        $ecotone->run('shipments', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withCoroutines(3));
    }

    public function test_consumer_of_a_stream_is_refused_to_consume_on_the_coroutines_option_of_the_console_command(): void
    {
        $ecotone = $this->bootstrapShipments(channel: SimpleMessageChannelBuilder::createStreamingChannel('shipments'));

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(sprintf(self::STREAM_CONSUMER_REFUSAL, 'a stream'));

        $ecotone->runConsoleCommand('ecotone:run', ['consumerName' => 'shipments', 'finishWhenNoMessages' => true, 'coroutines' => 3]);
    }

    public function test_consumer_of_a_stream_with_coroutines_in_its_polling_metadata_is_refused_when_the_application_boots(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(sprintf(self::STREAM_CONSUMER_REFUSAL, 'a stream'));

        $this->bootstrapShipments(
            PollingMetadata::create('shipments')->withCoroutines(3),
            SimpleMessageChannelBuilder::createStreamingChannel('shipments'),
        );
    }

    public function test_consumer_of_a_dynamic_channel_receiving_from_a_stream_is_refused_to_consume_on_coroutines_passed_when_running_it(): void
    {
        $ecotone = $this->bootstrapShipmentsOnADynamicChannel(SimpleMessageChannelBuilder::createStreamingChannel('shipments_of_tenant'));

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(sprintf(self::STREAM_CONSUMER_REFUSAL, 'the stream `shipments_of_tenant`'));

        $ecotone->run('shipments', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withCoroutines(3));
    }

    public function test_consumer_of_a_dynamic_channel_receiving_from_a_stream_with_coroutines_in_its_polling_metadata_is_refused_when_the_application_boots(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(sprintf(self::STREAM_CONSUMER_REFUSAL, 'the stream `shipments_of_tenant`'));

        $this->bootstrapShipmentsOnADynamicChannel(
            SimpleMessageChannelBuilder::createStreamingChannel('shipments_of_tenant'),
            PollingMetadata::create('shipments')->withCoroutines(3),
        );
    }

    public function test_consumer_of_a_dynamic_channel_receiving_from_queues_boots_with_coroutines_in_its_polling_metadata(): void
    {
        $ecotone = $this->bootstrapShipmentsOnADynamicChannel(
            SimpleMessageChannelBuilder::createQueueChannel('shipments_of_tenant'),
            PollingMetadata::create('shipments')->withCoroutines(3),
        );
        $ecotone->sendCommandWithRouting('shipment.ship');

        $ecotone->run('shipments', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withCoroutines(1));

        $this->assertSame(1, $ecotone->sendQueryWithRouting('shipment.shipped'));
    }

    public function test_consumer_of_a_dynamic_channel_receiving_from_a_dynamic_channel_over_a_stream_is_refused_when_the_application_boots(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(sprintf(self::STREAM_CONSUMER_REFUSAL, 'the stream `shipments_of_region`'));

        $this->bootstrapShipmentsOnADynamicChannel(
            SimpleMessageChannelBuilder::createStreamingChannel('shipments_of_region'),
            PollingMetadata::create('shipments')->withCoroutines(3),
            DynamicMessageChannelBuilder::createRoundRobin('shipments_of_tenant', ['shipments_of_region']),
        );
    }

    public function test_consumer_of_a_throttled_dynamic_channel_receiving_from_a_stream_is_refused_when_the_application_boots(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(sprintf(self::STREAM_CONSUMER_REFUSAL, 'the stream `shipments_of_tenant`'));

        $this->bootstrapShipmentsOnADynamicChannel(
            SimpleMessageChannelBuilder::createStreamingChannel('shipments_of_tenant'),
            PollingMetadata::create('shipments')->withCoroutines(3),
            dynamicChannel: DynamicMessageChannelBuilder::createThrottlingStrategy('shipments', 'shipment.isTenantServed', ['shipments_of_tenant']),
        );
    }

    public function test_consumer_of_a_throttled_dynamic_channel_receiving_from_queues_boots_with_coroutines_beside_a_stream_it_does_not_read(): void
    {
        $ecotone = $this->bootstrapShipmentsOnADynamicChannel(
            SimpleMessageChannelBuilder::createQueueChannel('shipments_of_tenant'),
            PollingMetadata::create('shipments')->withCoroutines(3),
            SimpleMessageChannelBuilder::createStreamingChannel('audit'),
            DynamicMessageChannelBuilder::createThrottlingStrategy('shipments', 'shipment.isTenantServed', ['shipments_of_tenant']),
        );
        $ecotone->sendCommandWithRouting('shipment.ship');

        $ecotone->run('shipments', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withCoroutines(1));

        $this->assertSame(1, $ecotone->sendQueryWithRouting('shipment.shipped'));
    }

    public function test_consumer_of_a_dynamic_channel_with_a_custom_receiving_strategy_is_refused_when_the_application_has_a_stream(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(sprintf(self::STREAM_CONSUMER_REFUSAL, 'the stream `audit`'));

        $this->bootstrapShipmentsOnADynamicChannel(
            SimpleMessageChannelBuilder::createQueueChannel('shipments_of_tenant'),
            PollingMetadata::create('shipments')->withCoroutines(3),
            SimpleMessageChannelBuilder::createStreamingChannel('audit'),
            DynamicMessageChannelBuilder::createRoundRobin('shipments', ['shipments_of_tenant'])->withCustomReceivingStrategy('shipment.channelToReceiveFrom'),
        );
    }

    public function test_consumer_of_a_stream_consumes_one_message_at_a_time(): void
    {
        $ecotone = $this->bootstrapShipments(channel: SimpleMessageChannelBuilder::createStreamingChannel('shipments'));
        $ecotone->sendCommandWithRouting('shipment.ship');

        $ecotone->run('shipments', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame(1, $ecotone->sendQueryWithRouting('shipment.shipped'));
    }

    #[DataProvider('handlers_recording_messages_into_one_group')]
    public function test_consumer_of_a_gathered_or_collected_handler_is_refused_to_consume_on_coroutines_passed_when_running_it(object $handler, string $channel, string $refusal): void
    {
        $ecotone = $this->bootstrapQueueConsumedBy($handler, $channel);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(sprintf($refusal, $handler::class));

        $ecotone->run($channel, ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withCoroutines(3));
    }

    #[DataProvider('handlers_recording_messages_into_one_group')]
    public function test_consumer_of_a_gathered_or_collected_handler_is_refused_to_consume_on_the_coroutines_option_of_the_console_command(object $handler, string $channel, string $refusal): void
    {
        $ecotone = $this->bootstrapQueueConsumedBy($handler, $channel);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(sprintf($refusal, $handler::class));

        $ecotone->runConsoleCommand('ecotone:run', ['consumerName' => $channel, 'finishWhenNoMessages' => true, 'coroutines' => 3]);
    }

    #[DataProvider('handlers_recording_messages_into_one_group')]
    public function test_consumer_of_a_gathered_or_collected_handler_with_coroutines_in_its_polling_metadata_is_refused_when_the_application_boots(object $handler, string $channel, string $refusal): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(sprintf($refusal, $handler::class));

        $this->bootstrapQueueConsumedBy($handler, $channel, PollingMetadata::create($channel)->withCoroutines(3));
    }

    public function test_consumer_of_the_parts_boots_with_coroutines_beside_the_consumer_of_their_gathered_handler(): void
    {
        $handler = self::handlers_recording_messages_into_one_group()['gathered'][0];

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            [],
            [$handler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('rows'), SimpleMessageChannelBuilder::createQueueChannel('summaries'), PollingMetadata::create('rows')->withCoroutines(3)],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $ecotone->sendCommandWithRouting('import', [1, 2]);
        $ecotone->run('rows', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withCoroutines(1));
        $ecotone->run('summaries', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([[1 => 2, 2 => 4]], $handler->gathered);
    }

    public static function handlers_recording_messages_into_one_group(): array
    {
        return [
            'gathered' => [new class () {
                public array $gathered = [];

                #[CommandHandler('import', endpointId: 'import.handler', outputChannelName: 'import.row')]
                #[Splitter(gatherChannelName: 'import.summary')]
                public function import(array $rows): array
                {
                    return $rows;
                }

                #[Asynchronous('rows')]
                #[InternalHandler('import.row', endpointId: 'import.row.handler')]
                public function row(int $row): int
                {
                    return $row * 2;
                }

                #[Gathered]
                #[Asynchronous('summaries')]
                #[InternalHandler('import.summary', endpointId: 'import.summary.handler')]
                public function summarize(GatheredParts $parts): void
                {
                    $this->gathered[] = $parts->results;
                }
            }, 'summaries', self::GATHERED_HANDLER_REFUSAL],
            'collected' => [new class () {
                #[Collected(maxSize: 3)]
                #[Asynchronous('search')]
                #[CommandHandler('product.index', endpointId: 'product.index.handler')]
                public function index(CollectedMessages $changes): void
                {
                }
            }, 'search', self::COLLECTED_HANDLER_REFUSAL],
        ];
    }

    private function bootstrapQueueConsumedBy(object $handler, string $channel, ?PollingMetadata $pollingMetadata = null): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            [],
            [$handler],
            extensionObjects: array_values(array_filter([SimpleMessageChannelBuilder::createQueueChannel('rows'), SimpleMessageChannelBuilder::createQueueChannel($channel), $pollingMetadata])),
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function bootstrapReports(?PollingMetadata $pollingMetadata = null): FlowTestSupport
    {
        $reports = new class () {
            #[Scheduled(requestChannelName: 'report.send', endpointId: 'report.schedule')]
            public function schedule(): string
            {
                return 'daily';
            }

            #[CommandHandler('report.send')]
            public function send(string $report): void
            {
            }
        };

        return EcotoneLite::bootstrapFlowTesting([], [$reports], extensionObjects: array_values(array_filter([$pollingMetadata])));
    }

    private function requireNoCoroutineRuntime(): void
    {
        if (extension_loaded('openswoole') || extension_loaded('swoole')) {
            $this->markTestSkipped('This PHP can run coroutines');
        }
    }

    private function bootstrapShipmentsOnADynamicChannel(SimpleMessageChannelBuilder $receivedFrom, ?PollingMetadata $pollingMetadata = null, ?MessageChannelBuilder $anotherChannel = null, ?DynamicMessageChannelBuilder $dynamicChannel = null): FlowTestSupport
    {
        $shipments = new class () {
            private int $shipped = 0;

            #[Asynchronous('shipments')]
            #[CommandHandler('shipment.ship', endpointId: 'shipment.ship.endpoint')]
            public function ship(): void
            {
                $this->shipped++;
            }

            #[QueryHandler('shipment.shipped')]
            public function shipped(): int
            {
                return $this->shipped;
            }

            #[InternalHandler('shipment.isTenantServed')]
            public function isTenantServed(): bool
            {
                return true;
            }

            #[InternalHandler('shipment.channelToReceiveFrom')]
            public function channelToReceiveFrom(): string
            {
                return 'shipments_of_tenant';
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            [],
            [$shipments],
            extensionObjects: array_values(array_filter([
                $dynamicChannel ?? DynamicMessageChannelBuilder::createRoundRobin('shipments', ['shipments_of_tenant']),
                $receivedFrom,
                $anotherChannel,
                $pollingMetadata,
            ])),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function bootstrapShipments(?PollingMetadata $pollingMetadata = null, ?SimpleMessageChannelBuilder $channel = null, ?string $licenceKey = LicenceTesting::VALID_LICENCE): FlowTestSupport
    {
        $shipments = new class () {
            private int $shipped = 0;

            #[Asynchronous('shipments')]
            #[CommandHandler('shipment.ship', endpointId: 'shipment.ship.endpoint')]
            public function ship(): void
            {
                $this->shipped++;
            }

            #[QueryHandler('shipment.shipped')]
            public function shipped(): int
            {
                return $this->shipped;
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            [],
            [$shipments],
            extensionObjects: array_values(array_filter([$channel ?? SimpleMessageChannelBuilder::createQueueChannel('shipments'), $pollingMetadata])),
            licenceKey: $licenceKey,
        );
    }
}
