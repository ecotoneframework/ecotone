<?php

declare(strict_types=1);

namespace Test\Ecotone\Mcp;

use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Distributed;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\ExtensionObject\ErrorHandlerConfiguration;
use Ecotone\Api\ExtensionObject\RetryTemplateBuilder;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Messaging\Support\LicensingException;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class McpServerTest extends TestCase
{
    public function test_lists_the_flow_catalogue_and_api_tools(): void
    {
        $ecotone = $this->bootstrap([]);

        $tools = array_column($this->ask($ecotone, 'tools/list')['result']['tools'], 'name');

        self::assertContains('ecotone_catalogue', $tools);
        self::assertContains('ecotone_flow', $tools);
        self::assertContains('ecotone_api', $tools);
    }

    public function test_flow_catalogue_and_api_tools_are_loaded_without_a_tool_search(): void
    {
        $ecotone = $this->bootstrap([]);

        $tools = array_column($this->ask($ecotone, 'tools/list')['result']['tools'], null, 'name');

        self::assertTrue($tools['ecotone_flow']['_meta']['anthropic/alwaysLoad']);
        self::assertTrue($tools['ecotone_catalogue']['_meta']['anthropic/alwaysLoad']);
        self::assertTrue($tools['ecotone_api']['_meta']['anthropic/alwaysLoad']);
    }

    public function test_initialize_names_the_service_and_tells_the_agent_to_start_from_the_flow(): void
    {
        $ecotone = $this->bootstrap([]);

        $result = $this->ask($ecotone, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 'agent', 'version' => '1']])['result'];

        self::assertSame('2025-06-18', $result['protocolVersion']);
        self::assertStringContainsString('orders', $result['instructions']);
        self::assertStringContainsString('ecotone_flow', $result['instructions']);
        self::assertStringNotContainsString('cached', $result['instructions']);
    }

    public function test_flow_of_a_routing_key_shows_the_handler_that_takes_it(): void
    {
        $handler = new class () {
            #[EventHandler('order.placed')]
            public function whenOrderPlaced(array $event): void
            {
            }
        };
        $ecotone = $this->bootstrap([$handler]);

        $flow = $this->callTool($ecotone, 'ecotone_flow', ['of' => 'order.placed', 'code' => false]);

        self::assertStringContainsString('whenOrderPlaced', $flow);
    }

    public function test_flow_of_a_routing_key_no_distributed_handler_takes_says_such_events_are_dropped_and_not_redelivered(): void
    {
        $handler = new class () {
            #[Distributed]
            #[EventHandler('tickets.seat.sold')]
            public function whenSeatSold(array $event): void
            {
            }
        };
        $ecotone = $this->bootstrap([$handler]);

        $flow = $this->callTool($ecotone, 'ecotone_flow', ['of' => 'tickets.seat_sold']);

        self::assertStringContainsString('`tickets.seat.sold`', $flow);
        self::assertStringContainsString('it is not kept in the dead letter, and it will not be delivered again after a fix', $flow);
    }

    public function test_flow_of_an_unknown_routing_key_in_a_service_without_distributed_handlers_does_not_speak_of_dropped_events(): void
    {
        $handler = new class () {
            #[EventHandler('order.placed')]
            public function whenOrderPlaced(array $event): void
            {
            }
        };
        $ecotone = $this->bootstrap([$handler]);

        $flow = $this->callTool($ecotone, 'ecotone_flow', ['of' => 'order.shipped']);

        self::assertStringContainsString('Nothing in service `orders` is named `order.shipped`', $flow);
        self::assertStringNotContainsString('Distributed Bus', $flow);
    }

    public function test_api_explains_an_attribute_with_its_parameters_and_where_the_application_uses_it(): void
    {
        $ecotone = $this->bootstrap([]);

        $explanation = $this->callTool($ecotone, 'ecotone_api', ['name' => 'Deduplicated']);

        self::assertStringContainsString('#[Deduplicated] means:', $explanation);
        self::assertStringContainsString('$deduplicationHeaderName', $explanation);
        self::assertStringContainsString('String expressions are evaluated with the variables `payload` and `headers`', $explanation);
    }

    public function test_api_of_a_class_shows_a_variadic_parameter_with_its_dots(): void
    {
        $ecotone = $this->bootstrap([]);

        $explanation = $this->callTool($ecotone, 'ecotone_api', ['name' => 'EventCriteria']);

        self::assertStringContainsString('ofTypes(string ...$eventTypes)', $explanation);
    }

    public function test_answers_a_line_that_is_not_json_with_a_parse_error(): void
    {
        $ecotone = $this->bootstrap([]);

        $ecotone->runConsoleCommand('ecotone:mcp', ['singleJsonRpcMessage' => 'not json']);

        self::assertSame(-32700, json_decode($ecotone->getInMemoryConsoleWriter()->getWrittenContent(), true, flags: JSON_THROW_ON_ERROR)['error']['code']);
    }

    public function test_without_an_enterprise_licence_the_command_says_it_needs_the_licence(): void
    {
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            extensionObjects: [ServiceConfiguration::createWithDefaults()->withServiceName('orders')],
            enabledModules: [],
        );

        $this->expectException(LicensingException::class);
        $this->expectExceptionMessage('is available only with Ecotone Enterprise licence');

        $ecotone->runConsoleCommand('ecotone:mcp', ['singleJsonRpcMessage' => '{"jsonrpc":"2.0","id":1,"method":"ping"}']);
    }

    public function test_a_notification_without_an_id_gets_no_answer(): void
    {
        $ecotone = $this->bootstrap([]);

        $ecotone->runConsoleCommand('ecotone:mcp', ['singleJsonRpcMessage' => '{"jsonrpc":"2.0","method":"notifications/initialized"}']);

        self::assertSame('', $ecotone->getInMemoryConsoleWriter()->getWrittenContent());
    }

    public function test_calling_an_unknown_tool_answers_with_the_available_tools(): void
    {
        $ecotone = $this->bootstrap([]);

        $result = $this->ask($ecotone, 'tools/call', ['name' => 'ecotone_query', 'arguments' => []])['result'];

        self::assertTrue($result['isError']);
        self::assertStringContainsString('There is no tool `ecotone_query`. Available tools: ecotone_catalogue, ecotone_flow, ecotone_api', $result['content'][0]['text']);
    }

    public function test_flow_without_a_starting_point_answers_with_an_error_naming_what_to_pass_and_keeps_serving(): void
    {
        $ecotone = $this->bootstrap([]);

        $failed = $this->ask($ecotone, 'tools/call', ['name' => 'ecotone_flow', 'arguments' => []])['result'];
        $next = $this->ask($ecotone, 'ping');

        self::assertTrue($failed['isError']);
        self::assertSame('Pass `of`: a message class, routing key, handler (Class::method or endpointId) or channel name.', $failed['content'][0]['text']);
        self::assertSame([], (array) $next['result']);
    }

    public function test_instructions_name_failed_messages_and_traces_only_when_their_tools_are_registered(): void
    {
        $ecotone = $this->bootstrap([]);

        $instructions = $this->ask($ecotone, 'initialize', ['protocolVersion' => '2025-06-18'])['result']['instructions'];

        self::assertStringNotContainsString('ecotone_dead_letters', $instructions);
        self::assertStringNotContainsString('ecotone_traces', $instructions);
        self::assertStringNotContainsString('ecotone_query', $instructions);
    }

    public function test_catalogue_lists_handlers_and_the_asynchronous_channel_with_its_transport(): void
    {
        $handler = new class () {
            #[Asynchronous('notifications')]
            #[EventHandler('order.placed', endpointId: 'notifyCustomer')]
            public function notifyCustomer(array $event): void
            {
            }

            #[CommandHandler('order.place')]
            public function place(array $command): void
            {
            }
        };
        $ecotone = $this->bootstrap([$handler], [SimpleMessageChannelBuilder::createQueueChannel('notifications')]);

        $catalogue = $this->callTool($ecotone, 'ecotone_catalogue', []);

        self::assertStringContainsString('order.place', $catalogue);
        self::assertStringContainsString('order.placed', $catalogue);
        self::assertStringContainsString('notifications [', $catalogue);
        self::assertStringContainsString('ecotone:run notifications', $catalogue);
    }

    public function test_catalogue_says_the_retry_schedule_of_another_channel_is_not_applied_to_failures(): void
    {
        $ecotone = $this->bootstrap([], [
            ServiceConfiguration::createWithDefaults()->withServiceName('orders')->withDefaultErrorChannel('errors'),
            ErrorHandlerConfiguration::create('retries', RetryTemplateBuilder::fixedBackOff(100)->maxRetries(2)),
        ]);

        $catalogue = $this->callTool($ecotone, 'ecotone_catalogue', []);

        self::assertStringContainsString('Retry schedule of channel retries is NOT applied to failures, which go to the default error channel errors', $catalogue);
    }

    public function test_flow_of_an_aggregate_lists_what_can_happen_to_it_with_each_handler_signature(): void
    {
        $ecotone = $this->bootstrap([], classesToResolve: [McpTicketAggregate::class]);

        $overview = $this->callTool($ecotone, 'ecotone_flow', ['of' => 'McpTicketAggregate']);

        self::assertStringContainsString('Everything that can happen to it', $overview);
        self::assertStringContainsString('register(array $command): McpTicketAggregate', $overview);
        self::assertStringContainsString('cancel(array $command): void', $overview);
    }

    public function test_flow_of_a_message_lists_its_fields_with_nullable_types(): void
    {
        $handler = new class () {
            #[CommandHandler]
            public function place(McpPlaceOrder $command): void
            {
            }
        };
        $ecotone = $this->bootstrap([$handler]);

        $flow = $this->callTool($ecotone, 'ecotone_flow', ['of' => McpPlaceOrder::class]);

        self::assertStringContainsString('fields: orderId: string, discount: ?int', $flow);
    }

    /**
     * @param list<object> $handlers
     * @param list<object> $extensionObjects
     * @param list<class-string> $classesToResolve
     */
    private function bootstrap(array $handlers, array $extensionObjects = [], array $classesToResolve = []): FlowTestSupport
    {
        $hasServiceConfiguration = array_filter($extensionObjects, fn (object $extension): bool => $extension instanceof ServiceConfiguration) !== [];

        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [...array_map(fn (object $handler): string => $handler::class, $handlers), ...$classesToResolve],
            containerOrAvailableServices: $handlers,
            extensionObjects: $hasServiceConfiguration ? $extensionObjects : [ServiceConfiguration::createWithDefaults()->withServiceName('orders'), ...$extensionObjects],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function callTool(FlowTestSupport $ecotone, string $tool, array $arguments): string
    {
        $result = $this->ask($ecotone, 'tools/call', ['name' => $tool, 'arguments' => $arguments])['result'];

        self::assertFalse($result['isError']);

        return $result['content'][0]['text'];
    }

    private function ask(FlowTestSupport $ecotone, string $method, array $params = []): array
    {
        $before = strlen($ecotone->getInMemoryConsoleWriter()->getWrittenContent());
        $ecotone->runConsoleCommand('ecotone:mcp', ['singleJsonRpcMessage' => json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params], JSON_THROW_ON_ERROR)]);

        return json_decode(substr($ecotone->getInMemoryConsoleWriter()->getWrittenContent(), $before), true, flags: JSON_THROW_ON_ERROR);
    }
}

#[Aggregate]
final class McpTicketAggregate
{
    #[Identifier]
    public string $ticketId = '';

    #[CommandHandler('ticket.register')]
    public static function register(array $command): static
    {
        $ticket = new static();
        $ticket->ticketId = $command['ticketId'];

        return $ticket;
    }

    #[CommandHandler('ticket.cancel')]
    public function cancel(array $command): void
    {
    }
}

final class McpPlaceOrder
{
    public function __construct(public string $orderId, public ?int $discount)
    {
    }
}
