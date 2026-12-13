<?php

declare(strict_types=1);

namespace Test\Ecotone\Messaging\Unit\Config\Flow;

use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\DistributedBus;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\Flow\FlowEdge;
use Ecotone\Api\Messaging\Flow\FlowEdgeKind;
use Ecotone\Api\Messaging\Flow\FlowNode;
use Ecotone\Api\Messaging\Flow\FlowNodeKind;
use Ecotone\Api\Pulse\PulseConfiguration;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class MessageFlowPulseTest extends TestCase
{
    public function test_the_channel_and_the_bus_a_service_answers_pulse_through_are_left_out_of_its_flow_graph(): void
    {
        $graph = $this->orders([
            SimpleMessageChannelBuilder::createQueueChannel('monitoring_replies'),
            PulseConfiguration::createWithDefaults('monitoring')->withReplyChannel('monitoring_replies'),
        ])->getMessageFlowGraph();

        self::assertSame([], $graph->nodesOfKind(FlowNodeKind::CHANNEL));
        self::assertSame([], $graph->nodesOfKind(FlowNodeKind::DISTRIBUTED_BUS));
    }

    public function test_the_reply_channel_named_after_the_pulse_service_is_left_out_of_the_flow_graph(): void
    {
        $graph = $this->orders([SimpleMessageChannelBuilder::createQueueChannel('monitoring'), PulseConfiguration::createWithDefaults('monitoring')])->getMessageFlowGraph();

        self::assertSame([], $graph->nodesOfKind(FlowNodeKind::CHANNEL));
        self::assertSame([], $graph->nodesOfKind(FlowNodeKind::DISTRIBUTED_BUS));
    }

    public function test_a_service_map_naming_the_pulse_service_keeps_its_bus_without_the_way_to_pulse(): void
    {
        $graph = $this->orders([
            SimpleMessageChannelBuilder::createQueueChannel('billing_channel'),
            SimpleMessageChannelBuilder::createQueueChannel('monitoring_replies'),
            DistributedServiceMap::initialize()->withCommandMapping('billing', 'billing_channel')->withCommandMapping('monitoring', 'monitoring_replies'),
            PulseConfiguration::createWithDefaults('monitoring'),
        ])->getMessageFlowGraph();

        $bus = 'distributed:' . DistributedBus::class;
        self::assertSame(['billing_channel'], array_map(fn (FlowNode $node) => $node->label, $graph->nodesOfKind(FlowNodeKind::CHANNEL)));
        self::assertSame(['billing' => 'billing_channel'], $graph->node($bus)->attributes['commandMapping']);
        self::assertSame(['channel:billing_channel'], array_map(fn (FlowEdge $edge) => $edge->to, $graph->edgesOfKind(FlowEdgeKind::SENDS_TO, $bus)));
    }

    public function test_a_service_map_holding_only_the_way_to_pulse_draws_no_bus(): void
    {
        $graph = $this->orders([
            SimpleMessageChannelBuilder::createQueueChannel('monitoring_replies'),
            DistributedServiceMap::initialize()->withCommandMapping('monitoring', 'monitoring_replies'),
            PulseConfiguration::createWithDefaults('monitoring'),
        ])->getMessageFlowGraph();

        self::assertSame([], $graph->nodesOfKind(FlowNodeKind::CHANNEL, FlowNodeKind::DISTRIBUTED_BUS));
    }

    public function test_the_flow_dump_does_not_mention_the_way_to_pulse(): void
    {
        $ecotone = $this->orders([
            SimpleMessageChannelBuilder::createQueueChannel('monitoring_replies'),
            PulseConfiguration::createWithDefaults('monitoring')->withReplyChannel('monitoring_replies'),
        ]);

        $ecotone->runConsoleCommand('ecotone:flow:dump');

        $dump = $ecotone->getInMemoryConsoleWriter()->getWrittenContent();
        self::assertStringContainsString('order.place', $dump);
        self::assertStringNotContainsString('monitoring', $dump);
        self::assertStringNotContainsString('ecotone.pulse', $dump);
    }

    public function test_the_mcp_catalogue_does_not_list_the_way_to_pulse(): void
    {
        $ecotone = $this->orders([
            SimpleMessageChannelBuilder::createQueueChannel('monitoring_replies'),
            PulseConfiguration::createWithDefaults('monitoring')->withReplyChannel('monitoring_replies'),
        ]);

        $ecotone->runConsoleCommand('ecotone:mcp', ['singleJsonRpcMessage' => json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'ecotone_catalogue', 'arguments' => (object) []]], JSON_THROW_ON_ERROR)]);

        $catalogue = json_decode($ecotone->getInMemoryConsoleWriter()->getWrittenContent(), true, flags: JSON_THROW_ON_ERROR)['result']['content'][0]['text'];
        self::assertStringContainsString('order.place', $catalogue);
        self::assertStringNotContainsString('monitoring_replies [', $catalogue);
        self::assertStringNotContainsString('ecotone.pulse', $catalogue);
    }

    /**
     * @param object[] $extensionObjects
     */
    private function orders(array $extensionObjects): FlowTestSupport
    {
        $handler = new class () {
            #[CommandHandler('order.place')]
            public function place(array $payload): void
            {
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            [$handler::class],
            [$handler],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName('orders'),
                SimpleMessageChannelBuilder::createQueueChannel('orders'),
                ...$extensionObjects,
            ],
        );
    }
}
