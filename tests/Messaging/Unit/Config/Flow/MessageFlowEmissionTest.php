<?php

declare(strict_types=1);

namespace Test\Ecotone\Messaging\Unit\Config\Flow;

use DomainException;
use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\DecisionBoundary;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\EventTag;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\NamedEvent;
use Ecotone\Api\EventSourcing\DynamicConsistencyBoundaryConfiguration;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\EventSourcing\EventCriteria;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Gateway\EventBus;
use Ecotone\Api\Gateway\QueryBus;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Messaging\Flow\FlowEdgeKind;
use Ecotone\Api\Messaging\Flow\FlowNodeKind;
use Ecotone\Api\Modelling\WithAggregateVersioning;
use Ecotone\Api\Modelling\WithEvents;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\TestCase;
use SensitiveParameter;
use Test\Ecotone\Messaging\Fixture\Handler\ClosureInAttribute\FetchClosureDecisionService;
use Test\Ecotone\Messaging\Fixture\Handler\ClosureInAttribute\FetchClosureOrderWasPlaced;
use Test\Ecotone\Messaging\Fixture\Handler\ClosureInAttribute\FetchClosureUserOrders;
use Test\Ecotone\Messaging\Fixture\Handler\ClosureInAttribute\FetchClosureUserScope;

/**
 * licence Apache-2.0
 * @internal
 */
final class MessageFlowEmissionTest extends TestCase
{
    public function test_event_static_factory_is_shown_as_published(): void
    {
        $service = new class () {
            #[CommandHandler('factory.external')]
            public function handle(array $payload, EventBus $bus): void
            {
                $bus->publish(EmissionEvent::create());
            }
        };
        $graph = EcotoneLite::bootstrapFlowTesting([], [$service], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)->getMessageFlowGraph();

        self::assertCount(1, $edges = $graph->edgesOfKind(FlowEdgeKind::EMITS, 'handler:' . $service::class . '::handle', 'message:' . EmissionEvent::class));
        self::assertSame(['inferred' => true, 'via' => 'publish'], $edges[0]->attributes);
    }

    public function test_aggregate_static_helper_event_is_shown_as_recorded_on_the_fresh_instance(): void
    {
        $aggregate = new #[Aggregate] class () {
            use WithEvents;

            #[Identifier]
            private string $id = 'order';

            #[CommandHandler('factory.local')]
            public static function create(): static
            {
                $order = new static();
                $order->recordThat(self::placed());

                return $order;
            }

            private static function placed(): EmissionEvent
            {
                return new EmissionEvent();
            }
        };
        $graph = EcotoneLite::bootstrapFlowTesting([$aggregate::class], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)->getMessageFlowGraph();

        self::assertCount(1, $edges = $graph->edgesOfKind(FlowEdgeKind::EMITS, 'handler:' . $aggregate::class . '::create', 'message:' . EmissionEvent::class));
        self::assertSame(['inferred' => true, 'via' => 'recordThat'], $edges[0]->attributes);
    }
    public function test_event_assigned_before_publication_is_shown_as_published(): void
    {
        $service = new class () {
            #[CommandHandler('event.variable')]
            public function handle(array $payload, EventBus $bus): void
            {
                $event = new EmissionEvent();
                $bus->publish($event);
            }
        };
        $graph = EcotoneLite::bootstrapFlowTesting([], [$service], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)->getMessageFlowGraph();

        self::assertCount(1, $edges = $graph->edgesOfKind(FlowEdgeKind::EMITS, 'handler:' . $service::class . '::handle', 'message:' . EmissionEvent::class));
        self::assertSame('publish', $edges[0]->attributes['via']);
    }

    public function test_event_returned_from_private_helper_is_shown_as_published(): void
    {
        $service = new class () {
            #[CommandHandler('event.helper')]
            public function handle(array $payload, EventBus $bus): void
            {
                $bus->publish($this->event());
            }

            private function event(): EmissionEvent
            {
                return new EmissionEvent();
            }
        };
        $graph = EcotoneLite::bootstrapFlowTesting([], [$service], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)->getMessageFlowGraph();

        self::assertCount(1, $edges = $graph->edgesOfKind(FlowEdgeKind::EMITS, 'handler:' . $service::class . '::handle', 'message:' . EmissionEvent::class));
        self::assertSame('publish', $edges[0]->attributes['via']);
    }

    public function test_this_record_that_is_shown_as_recorded_without_subscribers(): void
    {
        $aggregate = new #[Aggregate] class () {
            use WithEvents;

            #[Identifier]
            private string $id = 'order';

            #[CommandHandler('record.instance')]
            public function record(): void
            {
                $this->recordThat(new EmissionEvent());
            }
        };
        $graph = EcotoneLite::bootstrapFlowTesting([$aggregate::class], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)->getMessageFlowGraph();

        self::assertCount(1, $edges = $graph->edgesOfKind(FlowEdgeKind::EMITS, 'handler:' . $aggregate::class . '::record', 'message:' . EmissionEvent::class));
        self::assertSame(['inferred' => true, 'via' => 'recordThat'], $edges[0]->attributes);
    }

    public function test_shared_recursive_helper_yields_one_emission_for_each_handler(): void
    {
        $service = new class () {
            #[CommandHandler('helper.first')]
            public function first(array $payload, EventBus $bus): void
            {
                $bus->publish($this->event(2));
            }

            #[CommandHandler('helper.second')]
            public function second(array $payload, EventBus $bus): void
            {
                $bus->publish($this->event(3));
            }

            private function event(int $depth): EmissionEvent
            {
                return $depth > 0 ? $this->event($depth - 1) : new EmissionEvent();
            }
        };
        $graph = EcotoneLite::bootstrapFlowTesting([], [$service], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)->getMessageFlowGraph();

        foreach (['first', 'second'] as $method) {
            self::assertCount(1, $edges = $graph->edgesOfKind(FlowEdgeKind::EMITS, 'handler:' . $service::class . '::' . $method));
            self::assertSame('message:' . EmissionEvent::class, $edges[0]->to);
            self::assertSame(['inferred' => true, 'via' => 'publish'], $edges[0]->attributes);
        }
    }

    public function test_class_constant_routing_key_is_shown_as_published(): void
    {
        $service = new class () {
            #[CommandHandler('route.constant')]
            public function handle(EventBus $bus): void
            {
                $bus->publishWithRouting(EmissionEvent::NAME, []);
            }
        };
        $graph = EcotoneLite::bootstrapFlowTesting([], [$service], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)->getMessageFlowGraph();

        self::assertCount(1, $graph->edgesOfKind(FlowEdgeKind::EMITS, 'handler:' . $service::class . '::handle', 'message:emission.created'));
    }

    public function test_backed_enum_routing_key_is_shown_as_published(): void
    {
        $service = new class () {
            #[CommandHandler('route.enum')]
            public function handle(EventBus $bus): void
            {
                $bus->publishWithRouting(EmissionRoute::CREATED->value, []);
            }
        };
        $graph = EcotoneLite::bootstrapFlowTesting([], [$service], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)->getMessageFlowGraph();

        self::assertCount(1, $graph->edgesOfKind(FlowEdgeKind::EMITS, 'handler:' . $service::class . '::handle', 'message:emission.enum'));
    }

    public function test_named_event_is_one_node_reached_by_its_class_and_its_name(): void
    {
        $service = new class () {
            #[CommandHandler('named.publish')]
            public function publish(EventBus $bus): void
            {
                $bus->publish(new NamedEmissionEvent());
                $bus->publishWithRouting('emission.named', []);
            }

            #[EventHandler]
            public function typed(NamedEmissionEvent $event): void
            {
            }

            #[EventHandler('emission.named')]
            public function named(array $payload): void
            {
            }
        };
        $graph = EcotoneLite::bootstrapFlowTesting([], [$service], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)->getMessageFlowGraph();

        $event = 'message:' . NamedEmissionEvent::class;
        self::assertFalse($graph->hasNode('message:emission.named'));
        self::assertSame('emission.named', $graph->node($event)->attributes['namedAs']);
        foreach (['typed', 'named'] as $method) {
            self::assertCount(1, $graph->edgesOfKind(FlowEdgeKind::ROUTED_TO, $event, 'handler:' . $service::class . '::' . $method));
        }
        self::assertSame([$event], array_values(array_unique(array_column($graph->edgesOfKind(FlowEdgeKind::EMITS, 'handler:' . $service::class . '::publish'), 'to'))));
    }

    public function test_named_event_handled_only_by_its_name_is_reached_from_its_publisher(): void
    {
        $service = new class () {
            #[CommandHandler('named.only')]
            public function publish(EventBus $bus): void
            {
                $bus->publish(new NamedEmissionEvent());
            }

            #[EventHandler('emission.named')]
            public function named(array $payload): void
            {
            }
        };
        $graph = EcotoneLite::bootstrapFlowTesting([NamedEmissionEvent::class], [$service], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)->getMessageFlowGraph();

        $event = 'message:' . NamedEmissionEvent::class;
        self::assertFalse($graph->hasNode('message:emission.named'));
        self::assertCount(1, $graph->edgesOfKind(FlowEdgeKind::EMITS, 'handler:' . $service::class . '::publish', $event));
        self::assertCount(1, $graph->edgesOfKind(FlowEdgeKind::ROUTED_TO, $event, 'handler:' . $service::class . '::named'));
    }

    public function test_command_sent_by_class_has_the_correct_message_kind(): void
    {
        $service = new class () {
            #[CommandHandler('outbound.trigger')]
            public function handle(CommandBus $bus): void
            {
                $bus->send(new EmissionCommand());
            }
        };
        $graph = EcotoneLite::bootstrapFlowTesting([], [$service], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)->getMessageFlowGraph();

        self::assertSame(FlowNodeKind::COMMAND, $graph->node('message:' . EmissionCommand::class)->kind);
        self::assertCount(1, $graph->edgesOfKind(FlowEdgeKind::EMITS, 'handler:' . $service::class . '::handle', 'message:' . EmissionCommand::class));
    }

    public function test_command_sent_by_routing_key_has_the_correct_message_kind(): void
    {
        $service = new class () {
            #[CommandHandler('outbound.trigger')]
            public function handle(CommandBus $bus): void
            {
                $bus->sendWithRouting('outbound.command', []);
            }
        };
        $graph = EcotoneLite::bootstrapFlowTesting([], [$service], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)->getMessageFlowGraph();

        self::assertSame(FlowNodeKind::COMMAND, $graph->node('message:outbound.command')->kind);
        self::assertCount(1, $graph->edgesOfKind(FlowEdgeKind::EMITS, 'handler:' . $service::class . '::handle', 'message:outbound.command'));
    }

    public function test_query_sent_by_class_has_the_correct_message_kind(): void
    {
        $service = new class () {
            #[CommandHandler('outbound.trigger')]
            public function handle(QueryBus $bus): void
            {
                $bus->send(new EmissionQuery());
            }
        };
        $graph = EcotoneLite::bootstrapFlowTesting([], [$service], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)->getMessageFlowGraph();

        self::assertSame(FlowNodeKind::QUERY, $graph->node('message:' . EmissionQuery::class)->kind);
        self::assertCount(1, $graph->edgesOfKind(FlowEdgeKind::EMITS, 'handler:' . $service::class . '::handle', 'message:' . EmissionQuery::class));
    }

    public function test_query_sent_by_routing_key_has_the_correct_message_kind(): void
    {
        $service = new class () {
            #[CommandHandler('outbound.trigger')]
            public function handle(QueryBus $bus): void
            {
                $bus->sendWithRouting('outbound.query', []);
            }
        };
        $graph = EcotoneLite::bootstrapFlowTesting([], [$service], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)->getMessageFlowGraph();

        self::assertSame(FlowNodeKind::QUERY, $graph->node('message:outbound.query')->kind);
        self::assertCount(1, $graph->edgesOfKind(FlowEdgeKind::EMITS, 'handler:' . $service::class . '::handle', 'message:outbound.query'));
    }

    public function test_single_quoted_routing_keys_keep_literal_backslash_sequences(): void
    {
        $service = new class () {
            #[CommandHandler('literal.single')]
            public function handle(EventBus $bus): void
            {
                $bus->publishWithRouting('literal\new\thing', []);
            }
        };
        $graph = EcotoneLite::bootstrapFlowTesting([], [$service], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)->getMessageFlowGraph();

        self::assertCount(1, $graph->edgesOfKind(FlowEdgeKind::EMITS, 'handler:' . $service::class . '::handle', 'message:literal\new\thing'));
    }

    public function test_double_quoted_routing_keys_decode_php_escapes_and_unicode(): void
    {
        $service = new class () {
            #[CommandHandler('literal.double')]
            public function handle(EventBus $bus): void
            {
                $bus->publishWithRouting("literal\path\n\e\u{1F680}", []);
            }
        };
        $graph = EcotoneLite::bootstrapFlowTesting([], [$service], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)->getMessageFlowGraph();

        self::assertCount(1, $graph->edgesOfKind(FlowEdgeKind::EMITS, 'handler:' . $service::class . '::handle', "message:literal\path\n\e\u{1F680}"));
    }

    public function test_values_built_for_a_sent_command_constructor_are_not_shown_as_commands(): void
    {
        $service = new class () {
            #[CommandHandler('outbound.arguments')]
            public function handle(CommandBus $bus): void
            {
                $bus->send(new EmissionCommandWithCode(EmissionCode::of('A-1'), new EmissionCode('B-2'), sprintf('pay_%s', EmissionCode::of('C-3')->value)));
            }
        };
        $graph = EcotoneLite::bootstrapFlowTesting([], [$service], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)->getMessageFlowGraph();

        self::assertCount(1, $graph->edgesOfKind(FlowEdgeKind::EMITS, 'handler:' . $service::class . '::handle', 'message:' . EmissionCommandWithCode::class));
        self::assertFalse($graph->hasNode('message:' . EmissionCode::class));
    }

    public function test_value_returned_from_a_helper_for_a_sent_command_constructor_is_not_shown_as_command(): void
    {
        $service = new class () {
            #[CommandHandler('outbound.helper.argument')]
            public function handle(CommandBus $bus): void
            {
                $bus->send(new EmissionCommandWithCode($this->code(), $this->code(), 'reference'));
            }

            private function code(): EmissionCode
            {
                return new EmissionCode('A-1');
            }
        };
        $graph = EcotoneLite::bootstrapFlowTesting([], [$service], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)->getMessageFlowGraph();

        self::assertCount(1, $graph->edgesOfKind(FlowEdgeKind::EMITS, 'handler:' . $service::class . '::handle', 'message:' . EmissionCommandWithCode::class));
        self::assertFalse($graph->hasNode('message:' . EmissionCode::class));
    }

    public function test_exception_thrown_from_a_sent_match_is_not_shown_as_command(): void
    {
        $service = new class () {
            #[CommandHandler('outbound.match')]
            public function handle(array $payload, CommandBus $bus): void
            {
                $bus->send(match ($payload['outcome']) {
                    'sent' => new EmissionCommand(),
                    default => throw new DomainException('Unknown outcome'),
                });
            }
        };
        $graph = EcotoneLite::bootstrapFlowTesting([], [$service], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)->getMessageFlowGraph();

        self::assertCount(1, $graph->edgesOfKind(FlowEdgeKind::EMITS, 'handler:' . $service::class . '::handle', 'message:' . EmissionCommand::class));
        self::assertFalse($graph->hasNode('message:' . DomainException::class));
    }

    public function test_metadata_values_of_a_published_event_are_not_shown_as_events(): void
    {
        $service = new class () {
            #[CommandHandler('outbound.metadata')]
            public function handle(EventBus $bus): void
            {
                $bus->publish(new EmissionEvent(), ['code' => EmissionCode::of('A-1')->value]);
            }
        };
        $graph = EcotoneLite::bootstrapFlowTesting([], [$service], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)->getMessageFlowGraph();

        self::assertCount(1, $graph->edgesOfKind(FlowEdgeKind::EMITS, 'handler:' . $service::class . '::handle', 'message:' . EmissionEvent::class));
        self::assertFalse($graph->hasNode('message:' . EmissionCode::class));
    }

    public function test_metadata_values_after_an_attributed_closure_are_not_shown_as_events(): void
    {
        $service = new class () {
            #[CommandHandler('outbound.metadata.attributed')]
            public function handle(EventBus $bus): void
            {
                $bus->publish(new EmissionEvent(), ['reference' => (fn (#[SensitiveParameter] string $value) => $value)('A-1'), 'code' => EmissionCode::of('A-1')->value]);
            }
        };
        $graph = EcotoneLite::bootstrapFlowTesting([], [$service], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)->getMessageFlowGraph();

        self::assertCount(1, $graph->edgesOfKind(FlowEdgeKind::EMITS, 'handler:' . $service::class . '::handle', 'message:' . EmissionEvent::class));
        self::assertFalse($graph->hasNode('message:' . EmissionCode::class));
    }

    #[RequiresPhp('>= 8.5.0')]
    public function test_value_returned_from_a_closure_in_a_parameter_attribute_is_not_shown_as_event(): void
    {
        $graph = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [FetchClosureUserOrders::class, FetchClosureOrderWasPlaced::class],
            containerOrAvailableServices: [FetchClosureDecisionService::class => new FetchClosureDecisionService()],
            extensionObjects: [DynamicConsistencyBoundaryConfiguration::createWithDefaults()],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        )->getMessageFlowGraph();

        self::assertCount(1, $graph->edgesOfKind(kind: FlowEdgeKind::EMITS, from: 'handler:flow.fetchClosure', to: 'message:' . FetchClosureOrderWasPlaced::class));
        self::assertFalse($graph->hasNode('message:' . FetchClosureUserScope::class));
    }

    public function test_value_built_for_a_returned_event_constructor_is_not_shown_as_event(): void
    {
        $service = new class () {
            #[DecisionBoundary]
            public static function boundary(EmissionDecisionCommand $command): EventCriteria
            {
                return EventCriteria::tag('order', $command->orderId);
            }

            #[CommandHandler(endpointId: 'returned.arguments')]
            public function handle(EmissionDecisionCommand $command): array
            {
                return [
                    new EmissionDecisionEvent(orderId: $command->orderId, codes: array_map(static fn (string $code): EmissionCode => new EmissionCode($code), [$command->orderId]), code: EmissionCode::of('B-2')),
                ];
            }
        };
        $graph = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [EmissionDecisionEvent::class],
            containerOrAvailableServices: [$service],
            extensionObjects: [DynamicConsistencyBoundaryConfiguration::createWithDefaults()],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        )->getMessageFlowGraph();

        self::assertCount(1, $graph->edgesOfKind(kind: FlowEdgeKind::EMITS, from: 'handler:returned.arguments', to: 'message:' . EmissionDecisionEvent::class));
        self::assertFalse($graph->hasNode('message:' . EmissionCode::class));
    }

    public function test_exception_returned_from_a_helper_to_be_thrown_is_not_shown_as_event(): void
    {
        $service = new class () {
            #[DecisionBoundary]
            public static function boundary(EmissionDecisionCommand $command): EventCriteria
            {
                return EventCriteria::tag('order', $command->orderId);
            }

            #[CommandHandler(endpointId: 'returned.refusal')]
            public function handle(EmissionDecisionCommand $command): array
            {
                if ($command->orderId === '') {
                    throw self::refused($command);
                }

                return [new EmissionDecisionEvent(orderId: $command->orderId, codes: [], code: new EmissionCode('A-1'))];
            }

            private static function refused(EmissionDecisionCommand $command): EmissionRefusal
            {
                return EmissionRefusal::because('Order has no id');
            }
        };
        $graph = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [EmissionDecisionEvent::class],
            containerOrAvailableServices: [$service],
            extensionObjects: [DynamicConsistencyBoundaryConfiguration::createWithDefaults()],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        )->getMessageFlowGraph();

        self::assertCount(1, $graph->edgesOfKind(kind: FlowEdgeKind::EMITS, from: 'handler:returned.refusal', to: 'message:' . EmissionDecisionEvent::class));
        self::assertFalse($graph->hasNode('message:' . EmissionRefusal::class));
    }
    public function test_command_handed_to_another_handler_of_the_same_class_is_not_shown_as_sent(): void
    {
        $service = new class () {
            #[CommandHandler]
            public function refuse(EmissionDecisionCommand $command): void
            {
                $this->fail(new EmissionCommand());
            }

            #[CommandHandler]
            public function fail(EmissionCommand $command): void
            {
            }
        };
        $graph = EcotoneLite::bootstrapFlowTesting([], [$service], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)->getMessageFlowGraph();

        self::assertTrue($graph->hasNode('message:' . EmissionCommand::class));
        self::assertSame([], $graph->edgesOfKind(FlowEdgeKind::EMITS, to: 'message:' . EmissionCommand::class));
    }

    public function test_event_built_by_a_helper_is_shown_as_published_by_a_handler_named_like_the_bus_method(): void
    {
        $service = new class () {
            #[CommandHandler('named.publish')]
            public function publish(array $payload, EventBus $bus): void
            {
                $bus->publish($this->event());
            }

            private function event(): EmissionEvent
            {
                return new EmissionEvent();
            }
        };
        $graph = EcotoneLite::bootstrapFlowTesting([], [$service], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)->getMessageFlowGraph();

        self::assertCount(1, $graph->edgesOfKind(kind: FlowEdgeKind::EMITS, from: 'handler:' . $service::class . '::publish', to: 'message:' . EmissionEvent::class));
    }

    public function test_command_built_by_a_helper_is_shown_as_sent_by_a_handler_named_like_the_bus_method(): void
    {
        $service = new class () {
            #[CommandHandler('named.send')]
            public function send(array $payload, CommandBus $bus): void
            {
                $bus->send($this->command());
            }

            #[CommandHandler]
            public function take(EmissionCommand $command): void
            {
            }

            private function command(): EmissionCommand
            {
                return new EmissionCommand();
            }
        };
        $graph = EcotoneLite::bootstrapFlowTesting([], [$service], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)->getMessageFlowGraph();

        self::assertCount(1, $graph->edgesOfKind(kind: FlowEdgeKind::EMITS, from: 'handler:' . $service::class . '::send', to: 'message:' . EmissionCommand::class));
    }

    public function test_event_returned_with_metadata_by_an_event_sourced_aggregate_is_shown_as_emitted_without_its_wrapper(): void
    {
        $order = new #[EventSourcingAggregate] class () {
            use WithAggregateVersioning;

            #[Identifier]
            private string $id = 'order';

            #[CommandHandler('sourced.place')]
            public static function place(array $payload): array
            {
                return [Event::create(new EmissionEvent(), ['source' => 'test'])];
            }

            #[Apply]
            public function applyEmission(EmissionEvent $event): void
            {
            }
        };
        $graph = EcotoneLite::bootstrapFlowTesting([$order::class], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)->getMessageFlowGraph();

        self::assertCount(1, $graph->edgesOfKind(kind: FlowEdgeKind::EMITS, from: 'handler:' . $order::class . '::place', to: 'message:' . EmissionEvent::class));
        self::assertFalse($graph->hasNode('message:' . Event::class));
    }

    public function test_event_recorded_with_metadata_is_shown_as_recorded_without_its_wrapper(): void
    {
        $aggregate = new #[Aggregate] class () {
            use WithEvents;

            #[Identifier]
            private string $id = 'order';

            #[CommandHandler('record.wrapped')]
            public function record(): void
            {
                $this->recordThat(Event::create(new EmissionEvent(), ['source' => 'test']));
            }
        };
        $graph = EcotoneLite::bootstrapFlowTesting([$aggregate::class], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)->getMessageFlowGraph();

        self::assertCount(1, $edges = $graph->edgesOfKind(kind: FlowEdgeKind::EMITS, from: 'handler:' . $aggregate::class . '::record', to: 'message:' . EmissionEvent::class));
        self::assertSame(['inferred' => true, 'via' => 'recordThat'], $edges[0]->attributes);
        self::assertFalse($graph->hasNode('message:' . Event::class));
    }

    public function test_event_returned_with_metadata_by_a_decision_boundary_handler_is_shown_as_emitted_without_its_wrapper(): void
    {
        $service = new class () {
            #[DecisionBoundary]
            public static function boundary(EmissionDecisionCommand $command): EventCriteria
            {
                return EventCriteria::tag('order', $command->orderId);
            }

            #[CommandHandler(endpointId: 'returned.wrapped')]
            public function handle(EmissionDecisionCommand $command): array
            {
                return [Event::create(new EmissionDecisionEvent(orderId: $command->orderId, codes: [], code: new EmissionCode('A-1')), ['source' => 'test'])];
            }
        };
        $graph = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [EmissionDecisionEvent::class],
            containerOrAvailableServices: [$service],
            extensionObjects: [DynamicConsistencyBoundaryConfiguration::createWithDefaults()],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        )->getMessageFlowGraph();

        self::assertCount(1, $edges = $graph->edgesOfKind(kind: FlowEdgeKind::EMITS, from: 'handler:returned.wrapped', to: 'message:' . EmissionDecisionEvent::class));
        self::assertSame(['inferred' => true, 'via' => 'return'], $edges[0]->attributes);
        self::assertFalse($graph->hasNode('message:' . Event::class));
    }

    public function test_values_built_for_the_metadata_of_a_wrapped_event_are_not_shown_as_events(): void
    {
        $service = new class () {
            #[DecisionBoundary]
            public static function boundary(EmissionDecisionCommand $command): EventCriteria
            {
                return EventCriteria::tag('order', $command->orderId);
            }

            #[CommandHandler(endpointId: 'wrapped.create')]
            public function create(EmissionDecisionCommand $command): array
            {
                return [Event::create(new EmissionDecisionEvent(orderId: $command->orderId, codes: [], code: new EmissionCode('A-1')), ['code' => EmissionCode::of('B-2')->value, 'other' => (new EmissionCode('C-3'))->value])];
            }
        };
        $graph = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [EmissionDecisionEvent::class],
            containerOrAvailableServices: [$service],
            extensionObjects: [DynamicConsistencyBoundaryConfiguration::createWithDefaults()],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        )->getMessageFlowGraph();

        self::assertCount(1, $graph->edgesOfKind(kind: FlowEdgeKind::EMITS, from: 'handler:wrapped.create', to: 'message:' . EmissionDecisionEvent::class));
        self::assertFalse($graph->hasNode('message:' . EmissionCode::class));
    }

    public function test_event_wrapped_with_an_explicit_type_is_shown_as_recorded_without_its_metadata(): void
    {
        $aggregate = new #[Aggregate] class () {
            use WithEvents;

            #[Identifier]
            private string $id = 'order';

            #[CommandHandler('record.typed')]
            public function record(): void
            {
                $this->recordThat(Event::createWithType('emission.typed', new EmissionEvent(), ['code' => EmissionCode::of('A-1')->value]));
                $this->recordThat(Event::create(metadata: ['code' => (new EmissionCode('B-2'))->value], event: new NamedEmissionEvent()));
            }
        };
        $graph = EcotoneLite::bootstrapFlowTesting([$aggregate::class], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)->getMessageFlowGraph();

        self::assertCount(1, $graph->edgesOfKind(kind: FlowEdgeKind::EMITS, from: 'handler:' . $aggregate::class . '::record', to: 'message:' . EmissionEvent::class));
        self::assertCount(1, $graph->edgesOfKind(kind: FlowEdgeKind::EMITS, from: 'handler:' . $aggregate::class . '::record', to: 'message:' . NamedEmissionEvent::class));
        self::assertFalse($graph->hasNode('message:' . EmissionCode::class));
    }
}

final class EmissionDecisionCommand
{
    public function __construct(public string $orderId)
    {
    }
}

final class EmissionDecisionEvent
{
    /**
     * @param list<EmissionCode> $codes
     */
    public function __construct(#[EventTag('order')] public string $orderId, public array $codes, public EmissionCode $code)
    {
    }
}

final class EmissionRefusal extends DomainException
{
    public static function because(string $reason): self
    {
        return new self($reason);
    }
}

final class EmissionEvent
{
    public const NAME = 'emission.created';

    public static function create(): static
    {
        return new static();
    }
}

enum EmissionRoute: string
{
    case CREATED = 'emission.enum';
}

#[NamedEvent('emission.named')]
final class NamedEmissionEvent
{
}

final class EmissionCommand
{
}

final class EmissionQuery
{
}

final class EmissionCode
{
    public function __construct(public readonly string $value)
    {
    }

    public static function of(string $value): self
    {
        return new self($value);
    }
}

final class EmissionCommandWithCode
{
    public function __construct(public readonly EmissionCode $code, public readonly EmissionCode $otherCode, public readonly string $reference)
    {
    }
}
