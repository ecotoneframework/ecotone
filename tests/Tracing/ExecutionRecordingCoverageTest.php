<?php

declare(strict_types=1);

namespace Test\Ecotone\Tracing;

use DateTimeImmutable;
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\Fetch;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\InitialState;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Router;
use Ecotone\Api\Attribute\Splitter;
use Ecotone\Api\Attribute\Transformer;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Modelling\WithAggregateVersioning;
use Ecotone\Api\Tracing\ExecutionRecording;
use Ecotone\Api\Tracing\TracingConfiguration;
use Ecotone\Api\Tracing\TracingLevel;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Test\Flow\FlowScenarioCatalogue;
use Ecotone\Test\LicenceTesting;
use RuntimeException;
use Throwable;

/**
 * licence Apache-2.0
 * @internal
 */
final class ExecutionRecordingCoverageTest extends TracingTestCase
{
    public function test_the_route_a_command_or_query_bus_selects_is_recorded_with_why(): void
    {
        $orders = new class () {
            #[CommandHandler(endpointId: 'placeOrder')]
            public function place(ExecutionRecordedPlaceOrder $command): void
            {
            }

            #[QueryHandler('order.count', endpointId: 'countOrders')]
            public function count(): int
            {
                return 1;
            }
        };

        $lines = $this->recorded([$orders::class, ExecutionRecordedPlaceOrder::class], [$orders], [], function (FlowTestSupport $ecotone): void {
            $ecotone->sendCommand(new ExecutionRecordedPlaceOrder());
            $ecotone->sendQueryWithRouting('order.count');
        });

        self::assertStep($lines, 'route to placeOrder.target', ['chosen by: class ExecutionRecordedPlaceOrder']);
        self::assertStep($lines, 'route to countOrders.target', ['chosen by: name order.count']);
    }

    public function test_transformers_splitters_routers_bridges_and_orchestrators_are_recorded_in_their_own_role(): void
    {
        $endpoints = new class () {
            #[Transformer('order.normalize')]
            public function normalize(string $order): string
            {
                return strtoupper($order);
            }

            #[Router('order.route')]
            public function route(string $order): string
            {
                return 'order.normalize';
            }

            #[Splitter('order.split', outputChannelName: 'order.normalize')]
            public function split(string $orders): array
            {
                return explode(',', $orders);
            }

            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'placeOrder')]
            public function place(string $order): void
            {
            }
        };

        $lines = $this->recorded([$endpoints::class], [$endpoints], [SimpleMessageChannelBuilder::createQueueChannel('orders')], function (FlowTestSupport $ecotone): void {
            $ecotone->sendDirectToChannel('order.route', 'b');
            $ecotone->sendDirectToChannel('order.split', 'c,d');
            $ecotone->sendCommandWithRouting('order.place', 'e');
            $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        });

        self::assertStep($lines, 'router class@anonymous::route', ['returns: string']);
        self::assertContains('route to order.normalize', $lines);
        self::assertStep($lines, 'transformer class@anonymous::normalize', ['returns: string']);
        self::assertStep($lines, 'splitter class@anonymous::split', ['returns: array']);
        self::assertCount(3, array_keys($lines, 'direct channel order.normalize', true));
        self::assertStep($lines, 'bridge Bridge::handle', ['returns: a message of string']);
        self::assertSame([], array_values(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'handler class@anonymous::normalize') || str_starts_with($line, 'handler class@anonymous::split'))));
        self::assertNotEmpty(array_filter(self::executionOf('orchestrator gateway starting the flow'), fn (string $line): bool => str_starts_with($line, 'orchestrator ')));
    }

    public function test_the_gathering_store_calls_are_recorded_under_the_gatherer(): void
    {
        $lines = self::executionOf('tag-partitioned projection backfilled asynchronously in two batches');

        self::assertStep($lines, 'open gathering group of 2 parts', ['group: {generated#1}']);
        self::assertStep($lines, 'record part 1 of 2 in InMemoryGatheredGroupStore', ['group: {generated#1}']);
        self::assertStep($lines, 'record part 2 of 2 in InMemoryGatheredGroupStore', ['group: {generated#1}']);
    }

    public function test_a_consumed_message_starts_its_process_at_the_receive_with_what_the_channel_applied(): void
    {
        $lines = $this->recorded([$this->orders()::class], [$this->orders()], [SimpleMessageChannelBuilder::createQueueChannel('orders')], function (FlowTestSupport $ecotone): void {
            $ecotone->sendCommandWithRouting('order.place', 'order-1', metadata: [MessageHeaders::PRIORITY => 5]);
            $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        });
        $receive = array_search('sub-flow process 2: receive orders, class@anonymous::place', $lines, true);

        self::assertIsInt($receive);
        self::assertSame(['receive orders', '↳ sent by: process 1, the command order.place', 'take from channel orders', '↳ received with: priority 5'], array_slice($lines, $receive + 1, 4));
    }

    public function test_the_receive_and_send_phases_of_channel_interceptors_are_recorded(): void
    {
        $lines = $this->recorded([$this->orders()::class], [$this->orders()], [SimpleMessageChannelBuilder::createQueueChannel('orders')], function (FlowTestSupport $ecotone): void {
            $ecotone->sendCommandWithRouting('order.place', 'order-1');
            $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        });

        self::assertStep($lines, 'after receive TracingChannelInterceptor::afterReceiveCompletion', ['failure: none']);
        self::assertStep($lines, 'after send SendRetryChannelInterceptor::afterSendCompletion', ['failure: none']);
        self::assertStep($lines, 'after send TracingChannelInterceptor::afterSendCompletion', ['failure: none']);
    }

    public function test_the_acknowledgement_of_a_consumed_message_is_recorded_with_the_strategy_that_decided_it(): void
    {
        $lines = $this->recorded([$this->orders()::class], [$this->orders()], [SimpleMessageChannelBuilder::createQueueChannel('orders')], function (FlowTestSupport $ecotone): void {
            $ecotone->sendCommandWithRouting('order.place', 'order-1');
            $ecotone->sendCommandWithRouting('order.place', 'failing');
            $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false)->withHandledMessageLimit(2));
        });

        self::assertStep($lines, 'acknowledge', ['outcome: accepted']);
        self::assertStep($lines, 'acknowledge', ['outcome: resent to the channel', 'chosen by: final failure strategy resend']);
    }

    public function test_an_aggregate_is_recorded_as_identifier_resolution_load_handler_and_save_with_its_repository_calls(): void
    {
        $lines = self::executionOf('state-stored aggregate recording an event');

        self::assertNotEmpty(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'resolve the aggregate identifier')));
        self::assertNotEmpty(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'save the aggregate')));
        self::assertNotEmpty(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'repository saves ')));
    }

    public function test_the_events_an_aggregate_recorded_are_published_from_its_save(): void
    {
        $lines = self::recordingOf('state-stored aggregate recording an event')->lines;
        $save = array_key_first(array_filter($lines, fn (string $line): bool => str_starts_with(trim($line), 'save the aggregate')));
        $publish = array_key_first(array_filter($lines, fn (string $line, int $position): bool => $position > (int) $save && str_starts_with(trim($line), 'gateway EventBus::publish'), ARRAY_FILTER_USE_BOTH));

        self::assertIsInt($save);
        self::assertIsInt($publish);
        self::assertGreaterThan(strlen($lines[$save]) - strlen(ltrim($lines[$save])), strlen($lines[$publish]) - strlen(ltrim($lines[$publish])));
    }

    public function test_a_saga_load_is_recorded_as_found_or_as_dropping_the_message(): void
    {
        self::assertStep(self::executionOf('saga continued by a second event mapped to it'), 'load the aggregate', ['found: the aggregate']);
        self::assertStep(self::executionOf('event for an unknown saga is dropped'), 'load the aggregate', ['found: nothing, message dropped']);
    }

    public function test_an_event_sourced_aggregate_is_recorded_applying_its_events_when_loaded(): void
    {
        $lines = $this->recorded([ExecutionRecordedEventSourcedOrder::class, ExecutionRecordedOrderWasPlaced::class], [], [], function (FlowTestSupport $ecotone): void {
            $ecotone->sendCommandWithRouting('es_order.place', ['orderId' => 'order-1']);
            $ecotone->sendCommandWithRouting('es_order.cancel', ['orderId' => 'order-1']);
        });

        self::assertNotEmpty(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'repository finds ExecutionRecordedEventSourcedOrder')));
        self::assertStep($lines, 'apply ExecutionRecordedOrderWasPlaced to ExecutionRecordedEventSourcedOrder', ['service: EnterpriseAggregateMethodInvoker']);
    }

    public function test_a_readonly_aggregate_is_folded_by_the_state_each_apply_returns_while_recorded(): void
    {
        $changes = null;
        $lines = $this->recorded([ExecutionRecordedReadonlyOrder::class, ExecutionRecordedOrderWasPlaced::class, ExecutionRecordedOrderWasChanged::class], [], [], function (FlowTestSupport $ecotone) use (&$changes): void {
            $ecotone->sendCommandWithRouting('readonly_order.place', ['orderId' => 'order-1']);
            $ecotone->sendCommandWithRouting('readonly_order.change', metadata: ['aggregate.id' => 'order-1']);
            $ecotone->sendCommandWithRouting('readonly_order.change', metadata: ['aggregate.id' => 'order-1']);
            $changes = $ecotone->sendQueryWithRouting('readonly_order.changes', metadata: ['aggregate.id' => 'order-1']);
        }, licenceKey: null);

        self::assertSame(2, $changes);
        self::assertStep($lines, 'apply ExecutionRecordedOrderWasChanged to ExecutionRecordedReadonlyOrder', ['service: OpenCoreAggregateMethodInvoker']);
    }

    public function test_a_handler_fetching_an_aggregate_runs_the_same_while_recorded(): void
    {
        $orders = new class () {
            public ?string $fetched = null;

            #[CommandHandler('order.inspect')]
            public function inspect(string $orderId, #[Fetch('payload')] ExecutionRecordedEventSourcedOrder $order): void
            {
                $this->fetched = $orderId;
            }
        };

        $lines = $this->recorded([ExecutionRecordedEventSourcedOrder::class, ExecutionRecordedOrderWasPlaced::class, $orders::class], [$orders], [], function (FlowTestSupport $ecotone): void {
            $ecotone->sendCommandWithRouting('es_order.place', ['orderId' => 'order-1']);
            $ecotone->sendCommandWithRouting('order.inspect', 'order-1');
        });

        self::assertSame('order-1', $orders->fetched);
        self::assertStep($lines, 'repository finds ExecutionRecordedEventSourcedOrder', ['found: version 1', 'identifiers: {"orderId":"order-1"}']);
    }

    public function test_a_send_through_the_messaging_entrypoint_is_an_entry_saying_which_headers_it_propagated(): void
    {
        $lines = self::executionOf('tag-partitioned projection backfilled asynchronously in two batches');
        $process = (int) array_search('process 2: backfill course_seats, ProjectingConsoleCommands::backfillProjection', $lines, true);

        self::assertSame('entrypoint sends to ecotone.channel.ecotone:projection:backfill', $lines[$process + 1]);
        self::assertStringStartsWith('↳ propagating: ', $lines[$process + 2]);
        self::assertContains('entrypoint sends to projecting_manager_backfill:course_seats', $lines);
    }

    public function test_a_delayed_retry_and_the_dead_letter_decision_are_recorded(): void
    {
        $lines = self::executionOf('failure is retried with a delay, then sent to the dead letter');

        self::assertStep($lines, 'send orders', ['retry: 1, delayed 0 ms', 'taken by: process 3, a separate consumer run']);
        self::assertStep($lines, 'forward to dead_letter', ['chosen by: output channel of DelayedRetryErrorHandler::handle', 'kept: routing slip order.placing.target.execute']);
    }

    public function test_a_conversion_is_recorded_as_its_own_step_on_the_send_and_on_the_handler_argument(): void
    {
        $orders = new class () {
            #[Asynchronous('orders')]
            #[CommandHandler(endpointId: 'placeOrder')]
            public function place(ExecutionRecordedPlaceOrder $command): void
            {
            }
        };

        $lines = $this->recorded([$orders::class, ExecutionRecordedPlaceOrder::class], [$orders], [SimpleMessageChannelBuilder::createQueueChannel('orders', conversionMediaType: MediaType::APPLICATION_X_PHP_SERIALIZED)], function (FlowTestSupport $ecotone): void {
            $ecotone->sendCommand(new ExecutionRecordedPlaceOrder());
            $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        });

        self::assertContains('convert ExecutionRecordedPlaceOrder (application/x-php) to string (application/x-php-serialized)', $lines);
        self::assertNotEmpty(preg_grep('/^convert argument command$/', $lines));
        self::assertNotEmpty(preg_grep('/^convert string \(application\/x-php-serialized\) to ExecutionRecordedPlaceOrder/', $lines));
    }

    public function test_an_argument_that_cannot_be_converted_is_recorded_as_a_failed_conversion_not_as_the_handler_failing(): void
    {
        $orders = new class () {
            #[CommandHandler('order.place')]
            public function place(ExecutionRecordedPlaceOrder $command): void
            {
            }
        };

        $lines = $this->recorded([$orders::class, ExecutionRecordedPlaceOrder::class], [$orders], [], function (FlowTestSupport $ecotone): void {
            try {
                $ecotone->sendCommandWithRouting('order.place', 'not an order');
            } catch (Throwable) {
            }
        });

        self::assertNotEmpty(preg_grep('/^↳ failure: throws /', array_slice($lines, (int) array_search('convert argument command', $lines, true) + 1, 1)));
        self::assertEmpty(preg_grep('/^handler class@anonymous::place/', $lines));
    }

    public function test_a_projection_run_records_its_transaction_stream_loads_flush_partition_saves_and_the_dispatch_of_its_batches(): void
    {
        $lines = self::executionOf('tag-partitioned projection backfilled asynchronously in two batches');
        $dispatching = array_slice($lines, (int) array_search('process 2: backfill course_seats, ProjectingConsoleCommands::backfillProjection', $lines, true), 60);

        self::assertStep($dispatching, 'dispatch 2 partition batches to backfill', ['service: GatheredPartitionBatchDispatcher, for backfill']);
        self::assertStep($dispatching, 'open gathering group of 2 parts', ['group: {generated#1}']);
        self::assertContains('begin the projection transaction', $lines);
        self::assertContains('commit the projection transaction', $lines);
        self::assertNotEmpty(preg_grep('/^load events of course_seats partition /', $lines));
        self::assertNotEmpty(preg_grep('/^save partition .* of course_seats$/', $lines));
        self::assertContains('flush the projection', $lines);
    }

    public function test_a_step_run_by_a_service_the_licence_chose_names_that_service(): void
    {
        $splitter = new class () {
            #[Splitter('order.split', outputChannelName: 'order.item')]
            public function split(string $orders): array
            {
                return explode(',', $orders);
            }

            #[InternalHandler('order.item')]
            public function item(string $item): void
            {
            }
        };
        $run = fn (FlowTestSupport $ecotone) => $ecotone->sendDirectToChannel('order.split', 'a,b');

        self::assertStep($this->recorded([$splitter::class], [$splitter], [], $run, licenceKey: null), 'processor MethodInvokerProcessor', ['chosen by: no licence, over UngatheredSplitterProcessor']);
        self::assertStep($this->recorded([$splitter::class], [$splitter], [], $run), 'processor UngatheredSplitterProcessor', ['chosen by: licence, over MethodInvokerProcessor']);
    }

    public function test_a_consumer_that_stops_on_a_failure_is_recorded_releasing_the_message(): void
    {
        $lines = $this->recorded([$this->orders()::class], [$this->orders()], [SimpleMessageChannelBuilder::createQueueChannel('orders')], function (FlowTestSupport $ecotone): void {
            $ecotone->sendCommandWithRouting('order.place', 'failing');
            try {
                $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
            } catch (RuntimeException) {
            }
        });

        self::assertStep($lines, 'acknowledge', ['outcome: released back to the channel, the consumer stops', 'chosen by: final failure strategy resend']);
    }

    public function test_a_consumer_that_stops_on_a_deleted_cached_container_is_recorded_with_that_reason(): void
    {
        $orders = new class () {
            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'placeOrder')]
            public function place(string $cacheDirectory): void
            {
                $greeter = EcotoneLite::bootstrap(classesToResolve: [GreeterOnCachedContainer::class], containerOrAvailableServices: [new GreeterOnCachedContainer()], enabledModules: [], useCachedVersion: true, cacheDirectoryPath: $cacheDirectory);
                foreach ([...glob($cacheDirectory . '/ecotone/*/*.php'), ...glob($cacheDirectory . '/ecotone/*/*/*.php')] as $cachedFile) {
                    unlink($cachedFile);
                }
                set_error_handler(static fn (): bool => true, E_WARNING);
                try {
                    $greeter->getQueryBus()->sendWithRouting('greet');
                } finally {
                    restore_error_handler();
                }
            }
        };
        $lines = $this->recorded(classes: [$orders::class], services: [$orders], extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('orders')], run: function (FlowTestSupport $ecotone): void {
            $ecotone->sendCommandWithRouting('order.place', sys_get_temp_dir() . '/ecotone_recorded_deleted_container/' . uniqid('', true));
            try {
                $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));
            } catch (ConfigurationException) {
            }
        });

        self::assertStep($lines, 'acknowledge', ['outcome: released back to the channel, the consumer stops', 'chosen by: deleted cached container']);
    }

    /**
     * @param list<class-string> $classes
     * @param list<object> $services
     * @param list<object> $extensionObjects
     * @param callable(FlowTestSupport): void $run
     * @return list<string>
     */
    private function recorded(array $classes, array $services, array $extensionObjects, callable $run, ?string $licenceKey = LicenceTesting::VALID_LICENCE): array
    {
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            $classes,
            [...$services],
            [...$extensionObjects, TracingConfiguration::createWithDefaults()->withLevel(TracingLevel::Framework)],
            enabledModules: [],
            licenceKey: $licenceKey,
            initialTime: new DateTimeImmutable('2026-11-22 10:00:00'),
        );
        $run($ecotone);

        return array_map(trim(...), $ecotone->popExecutionRecording()->linesWithEveryHint);
    }

    /**
     * @param list<string> $lines
     * @param list<string> $hints
     */
    private static function assertStep(array $lines, string $label, array $hints): void
    {
        $found = [];
        foreach (array_keys($lines, $label, true) as $position) {
            $under = [];
            for ($next = $position + 1; str_starts_with($lines[$next] ?? '', '↳ '); $next++) {
                $under[] = substr($lines[$next], strlen('↳ '));
            }
            $matching = array_values(array_intersect($under, $hints));
            sort($matching);
            $found[] = $label . ': ' . implode('; ', $matching);
        }
        sort($hints);
        self::assertContains($label . ': ' . implode('; ', $hints), $found);
    }

    /**
     * @return list<string>
     */
    private static function executionOf(string $scenarioName): array
    {
        return array_map(trim(...), self::recordingOf($scenarioName)->linesWithEveryHint);
    }

    private static function recordingOf(string $scenarioName): ExecutionRecording
    {
        foreach (FlowScenarioCatalogue::runningOnThisPhp() as $scenario) {
            if ($scenario->name !== $scenarioName) {
                continue;
            }
            $ecotone = EcotoneLite::bootstrapFlowTesting(
                $scenario->classesToResolve,
                [...$scenario->services],
                [...$scenario->extensionObjects, TracingConfiguration::createWithDefaults()->withLevel(TracingLevel::Framework)],
                enabledModules: [],
                licenceKey: LicenceTesting::VALID_LICENCE,
                initialTime: new DateTimeImmutable('2026-11-22 10:00:00'),
            );
            foreach (array_keys($scenario->stages) as $stage) {
                self::assertNull($scenario->runStage($stage, $ecotone));
            }

            return $ecotone->popExecutionRecording();
        }
        self::fail("No scenario named {$scenarioName} in the flow scenario catalogue");
    }

    private function orders(): object
    {
        return new class () {
            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'placeOrder')]
            public function place(string $order): void
            {
                if ($order === 'failing') {
                    throw new RuntimeException('placing failed');
                }
            }
        };
    }

}

final class ExecutionRecordedPlaceOrder
{
}


#[EventSourcingAggregate]
final class ExecutionRecordedEventSourcedOrder
{
    use WithAggregateVersioning;

    #[Identifier]
    private string $orderId;

    #[CommandHandler('es_order.place')]
    public static function place(array $command): array
    {
        return [new ExecutionRecordedOrderWasPlaced($command['orderId'])];
    }

    #[CommandHandler('es_order.cancel')]
    public function cancel(): array
    {
        return [];
    }

    #[Apply]
    public function applyPlaced(ExecutionRecordedOrderWasPlaced $event): void
    {
        $this->orderId = $event->orderId;
    }
}

#[EventSourcingAggregate]
final readonly class ExecutionRecordedReadonlyOrder
{
    public function __construct(
        #[Identifier] public string $orderId,
        public int $changes,
    ) {
    }

    #[InitialState]
    public static function initialState(): self
    {
        return new self('', 0);
    }

    #[CommandHandler('readonly_order.place')]
    public static function place(array $command): array
    {
        return [new ExecutionRecordedOrderWasPlaced($command['orderId'])];
    }

    #[CommandHandler('readonly_order.change')]
    public function change(): array
    {
        return [new ExecutionRecordedOrderWasChanged($this->orderId)];
    }

    #[QueryHandler('readonly_order.changes')]
    public function changes(): int
    {
        return $this->changes;
    }

    #[Apply]
    public static function placed(ExecutionRecordedOrderWasPlaced $event, self $state): self
    {
        return new self($event->orderId, 0);
    }

    #[Apply]
    public static function changed(ExecutionRecordedOrderWasChanged $event, self $state): self
    {
        return new self($state->orderId, $state->changes + 1);
    }
}

final class ExecutionRecordedOrderWasChanged
{
    public function __construct(public readonly string $orderId)
    {
    }
}

final class ExecutionRecordedOrderWasPlaced
{
    public function __construct(public readonly string $orderId)
    {
    }
}

/**
 * licence Apache-2.0
 */
final class GreeterOnCachedContainer
{
    #[QueryHandler('greet')]
    public function greet(): string
    {
        return 'hello';
    }
}
