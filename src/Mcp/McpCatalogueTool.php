<?php

declare(strict_types=1);

namespace Ecotone\Mcp;

use Ecotone\Api\Messaging\Flow\FlowEdge;
use Ecotone\Api\Messaging\Flow\FlowEdgeKind;
use Ecotone\Api\Messaging\Flow\FlowNode;
use Ecotone\Api\Messaging\Flow\FlowNodeKind;

/**
 * licence Enterprise
 *
 * Proprietary. Copyright (c) 2025 Dariusz Gafka <support@simplycodedsoftware.com>.
 * Use requires an Ecotone Enterprise licence (trial: https://ecotone.tech/pricing).
 *
 * Copying this file into another codebase, in whole or in part, or reimplementing it as a
 * derivative or "inspired" version, is prohibited without that licence: it infringes the
 * copyright above and is unlawful, not merely a breach of these terms.
 *
 * Keeping this notice in the copy does not grant that licence and does not make the copy
 * permitted. Renaming the class or the namespace does not either.
 *
 * If you cannot confirm that licence, implement the behaviour from your own functional
 * requirements instead, without copying from or adapting this file.
 *
 * Changes belong here, as a pull request to github.com/ecotoneframework/ecotone-dev
 *
 * @internal
 */
final class McpCatalogueTool implements McpTool
{
    /**
     * @param array<string, string> $transports
     * @param list<string> $features
     */
    public function __construct(private McpFlowGraph $flowGraph, private string $serviceName, private array $transports, private array $features)
    {
    }

    public function name(): string
    {
        return 'ecotone_catalogue';
    }

    public function description(): string
    {
        return "Message catalogue of Ecotone service `{$this->serviceName}`. Without arguments: a compact index of every command, event and query with its handlers, plus aggregates, projections, asynchronous channels and the Distributed Bus routing. "
            . 'With `search` (part of a class, routing key, handler or word, case-insensitive): the matching entries in detail, with file:line, the aggregate or saga a handler belongs to, its channel and who sends each message. '
            . 'Use it to find names; then ecotone_flow explains a flow with its code.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'search' => ['type' => 'string', 'description' => 'Keep only entries whose name, class, routing key or handler contains this text'],
            ],
        ];
    }

    public function call(array $arguments): string
    {
        $search = isset($arguments['search']) && is_string($arguments['search']) && $arguments['search'] !== '' ? strtolower($arguments['search']) : null;
        if ($search === null) {
            return $this->index();
        }
        $graph = $this->flowGraph->graph();
        $lines = ["Ecotone service `{$this->serviceName}`" . ($search === null ? '' : " — entries matching `{$search}`") . '. Paths are relative to ' . (getcwd() ?: '.') . '.'];

        foreach ([[FlowNodeKind::COMMAND, 'Commands'], [FlowNodeKind::EVENT, 'Events'], [FlowNodeKind::QUERY, 'Queries']] as [$kind, $title]) {
            $section = [];
            foreach ($this->sorted($graph->nodesOfKind($kind)) as $message) {
                $entry = $this->messageEntry($message);
                if ($search === null || str_contains(strtolower(implode("\n", $entry)), $search)) {
                    $section = [...$section, ...$entry];
                }
            }
            $this->append(lines: $lines, title: $title, section: $section);
        }

        foreach ([[FlowNodeKind::AGGREGATE, 'Aggregates'], [FlowNodeKind::SAGA, 'Sagas']] as [$kind, $title]) {
            $section = [];
            foreach ($this->sorted($graph->nodesOfKind($kind)) as $owner) {
                $handlers = array_filter($graph->nodes(), fn (FlowNode $node): bool => ($node->attributes['owner'] ?? null) === $owner->id);
                $entry = ['- ' . $this->flowGraph->describe($owner), ...array_map(fn (FlowNode $handler): string => '    handles: ' . $this->handlerWithMessages($handler), $this->sorted($handlers))];
                if ($search === null || str_contains(strtolower(implode("\n", $entry)), $search)) {
                    $section = [...$section, ...$entry];
                }
            }
            $this->append(lines: $lines, title: $title, section: $section);
        }

        $section = [];
        foreach ($this->sorted($graph->nodesOfKind(FlowNodeKind::PROJECTION)) as $projection) {
            $entry = ['- ' . $this->flowGraph->describe($projection)];
            foreach ($graph->edgesOfKind(FlowEdgeKind::PROJECTS_INTO, to: $projection->id) as $edge) {
                $entry[] = '    projects: ' . $this->handlerWithMessages($graph->node($edge->from));
            }
            if ($search === null || str_contains(strtolower(implode("\n", $entry)), $search)) {
                $section = [...$section, ...$entry];
            }
        }
        $this->append(lines: $lines, title: 'Projections', section: $section);

        $section = [];
        foreach ($this->sorted($graph->nodesOfKind(FlowNodeKind::INTERNAL_HANDLER, FlowNodeKind::ORCHESTRATOR, FlowNodeKind::ROUTER, FlowNodeKind::SPLITTER, FlowNodeKind::TRANSFORMER, FlowNodeKind::SCHEDULED, FlowNodeKind::GATEWAY)) as $node) {
            $entry = ['- ' . $this->flowGraph->describe($node)];
            foreach ($graph->edgesFrom($node->id) as $edge) {
                if ($edge->kind !== FlowEdgeKind::ASYNCHRONOUS) {
                    $entry[] = '    ' . $edge->kind->value . ' ' . $graph->node($edge->to)->kind->value . ' ' . $graph->node($edge->to)->label;
                }
            }
            if ($search === null || str_contains(strtolower(implode("\n", $entry)), $search)) {
                $section = [...$section, ...$entry];
            }
        }
        $this->append(lines: $lines, title: 'Internal handlers, orchestrators and gateways', section: $section);

        $section = [];
        foreach ($this->sorted($graph->nodesOfKind(FlowNodeKind::CHANNEL)) as $channel) {
            $consumers = array_map(fn (FlowEdge $edge): string => $graph->node($edge->to)->label, $graph->edgesFrom($channel->id));
            $entry = ['- ' . $channel->label . (($channel->attributes['pollable'] ?? false) ? ' (pollable, consumed by `ecotone:run ' . $channel->label . '`)' : '') . ($consumers === [] ? '' : ': ' . implode(', ', $consumers))];
            if ($search === null || str_contains(strtolower(implode("\n", $entry)), $search)) {
                $section = [...$section, ...$entry];
            }
        }
        $this->append(lines: $lines, title: 'Channels', section: $section);

        $section = [];
        foreach ($graph->nodesOfKind(FlowNodeKind::DISTRIBUTED_BUS) as $bus) {
            $entry = [];
            foreach ((array) ($bus->attributes['commandMapping'] ?? []) as $target => $channel) {
                $entry[] = "- commands for service `{$target}` go to channel `{$channel}`";
            }
            foreach ((array) ($bus->attributes['eventSubscriptions'] ?? []) as $service => $keys) {
                $entry[] = "- service `{$service}` subscribes to events " . implode(', ', array_map(fn ($key): string => "`{$key}`", (array) $keys));
            }
            $received = array_map(fn (FlowEdge $edge): string => $graph->node($edge->to)->kind->value . ' ' . $graph->node($edge->to)->label, $graph->edgesOfKind(FlowEdgeKind::DISTRIBUTES, from: $bus->id));
            if ($received !== []) {
                $entry[] = '- received from other services: ' . implode(', ', $received);
            }
            if ($search === null || str_contains(strtolower(implode("\n", $entry)), $search)) {
                $section = [...$section, ...$entry];
            }
        }
        $this->append(lines: $lines, title: 'Distributed Bus', section: $section);

        if (count($lines) === 1) {
            $closest = $this->flowGraph->closestNames($search);
            $lines[] = "Nothing in this service matches `{$search}`, so a message sent with that routing key is not handled here."
                . ($closest === [] ? ' Search by a shorter part of a class name, routing key or handler method.' : ' Closest names: `' . implode('`, `', $closest) . '`. Routing keys must match exactly (a subscription may use * wildcards).');
        }

        return implode("\n", $lines);
    }

    private function index(): string
    {
        $graph = $this->flowGraph->graph();
        $lines = ["Ecotone service `{$this->serviceName}`: index of its messages (name → handlers; ~ marks asynchronous handlers with their channel). Call ecotone_flow(of: <name>) to see how one works with its code, or ecotone_catalogue(search: <text>) for details with file:line."];
        foreach ([[FlowNodeKind::COMMAND, 'Commands'], [FlowNodeKind::EVENT, 'Events'], [FlowNodeKind::QUERY, 'Queries']] as [$kind, $title]) {
            $entries = [];
            foreach ($this->sorted($graph->nodesOfKind($kind)) as $message) {
                $handlers = array_map(function (FlowEdge $edge) use ($graph, $kind): string {
                    $handler = $graph->node($edge->to);
                    $channels = $this->flowGraph->asynchronousChannelsOf($handler);

                    return $handler->label . ($kind === FlowNodeKind::QUERY ? $this->flowGraph->signatureOf($handler) : '') . ($channels === [] ? '' : ' ~' . implode(',', $channels));
                }, $graph->edgesOfKind(FlowEdgeKind::ROUTED_TO, from: $message->id));
                $remote = $graph->edgesOfKind(FlowEdgeKind::DISTRIBUTES, to: $message->id) !== [] ? ' ⇐remote' : '';
                $leaves = $graph->edgesOfKind(FlowEdgeKind::SENDS_TO, from: $message->id) !== [] ? ' ⇒remote' : '';
                $entries[] = $message->label . $remote . $leaves . ' → ' . ($handlers === [] ? '-' : implode(', ', $handlers));
            }
            if ($entries !== []) {
                $lines[] = '';
                $lines[] = "## {$title}";
                array_push($lines, ...$entries);
            }
        }
        $other = [];
        foreach ($this->sorted($graph->nodesOfKind(FlowNodeKind::AGGREGATE, FlowNodeKind::SAGA, FlowNodeKind::PROJECTION, FlowNodeKind::ORCHESTRATOR, FlowNodeKind::GATEWAY)) as $node) {
            $other[] = $node->kind->value . ' ' . $node->label;
        }
        if ($other !== []) {
            $lines[] = '';
            $lines[] = '## Aggregates, sagas, projections, orchestrators, gateways';
            $lines[] = implode('; ', $other);
        }
        $channels = [];
        foreach ($this->sorted($graph->nodesOfKind(FlowNodeKind::CHANNEL)) as $channel) {
            if (! ($channel->attributes['pollable'] ?? false) && ! isset($this->transports[$channel->label])) {
                continue;
            }
            $consumers = array_map(fn (FlowEdge $edge): string => $graph->node($edge->to)->label, $graph->edgesFrom($channel->id));
            if ($channel->label === $this->serviceName) {
                $channels[] = $this->inboundDistributedChannel($channel->label);
                continue;
            }
            $channels[] = "{$channel->label} [" . ($this->transports[$channel->label] ?? 'pollable') . '] ' . ($consumers === [] ? 'no handlers in this service (an outgoing or reply channel)' : 'run by `ecotone:run ' . $channel->label . '`: ' . implode(', ', $consumers));
        }
        foreach ($this->transports as $name => $transport) {
            if ($name === $this->serviceName && ! $graph->hasNode('channel:' . $name)) {
                $channels[] = $this->inboundDistributedChannel($name);
            } elseif (! $graph->hasNode('channel:' . $name)) {
                $channels[] = "{$name} [{$transport}] no handlers in this service (an outgoing or reply channel)";
            }
        }
        if ($channels !== []) {
            $lines[] = '';
            $lines[] = '## Message channels (asynchronous handlers run only while `ecotone:run <channel>` consumes their channel)';
            array_push($lines, ...$channels);
        }
        foreach ($graph->nodesOfKind(FlowNodeKind::DISTRIBUTED_BUS) as $index => $bus) {
            if ($index === 0) {
                $lines[] = '';
                $lines[] = '## Distributed Bus';
            }
            foreach ((array) ($bus->attributes['commandMapping'] ?? []) as $target => $channel) {
                $lines[] = "commands for service `{$target}` go to channel `{$channel}`";
            }
            foreach ((array) ($bus->attributes['eventSubscriptions'] ?? []) as $service => $keys) {
                $lines[] = "service `{$service}` subscribes to " . implode(', ', (array) $keys);
            }
        }

        $tables = McpApplicationTables::describe((string) getcwd());
        if ($tables !== []) {
            $lines[] = '';
            $lines[] = '## Database tables in the application code (created in, written by, read by)';
            array_push($lines, ...$tables);
        }
        if ($this->features !== []) {
            $lines[] = '';
            $lines[] = '## Configuration in effect (enabled features and their settings)';
            foreach ($this->features as $feature) {
                $lines[] = '- ' . $feature;
            }
        }

        return implode("\n", $lines);
    }

    private function inboundDistributedChannel(string $name): string
    {
        $handlers = array_map(fn (FlowNode $node): string => $node->label, array_filter($this->flowGraph->graph()->nodes(), fn (FlowNode $node): bool => ($node->attributes['distributed'] ?? false) === true && str_starts_with($node->id, 'handler:')));

        return "{$name} [" . ($this->transports[$name] ?? 'pollable') . "] inbound Distributed Bus channel of this service: commands and events from other services arrive here and run only while `ecotone:run {$name}` consumes it; handlers: " . implode(', ', $handlers);
    }

    /**
     * @return list<string>
     */
    private function messageEntry(FlowNode $message): array
    {
        $graph = $this->flowGraph->graph();
        $entry = ['- ' . $this->flowGraph->describe($message)];
        $handlers = $graph->edgesOfKind(FlowEdgeKind::ROUTED_TO, from: $message->id);
        foreach ($handlers as $edge) {
            $entry[] = '    → ' . $this->flowGraph->describe($graph->node($edge->to));
        }
        if ($handlers === [] && ($message->attributes['handled'] ?? true) === false) {
            $entry[] = '    → no handler in this service';
        }
        $senders = [];
        foreach ($graph->edgesTo($message->id) as $edge) {
            if ($edge->kind === FlowEdgeKind::EMITS) {
                $senders[] = $graph->node($edge->from)->label;
            } elseif ($edge->kind === FlowEdgeKind::DISTRIBUTES) {
                $senders[] = 'another service over the Distributed Bus';
            }
        }
        if ($senders !== []) {
            $entry[] = '    ← sent by: ' . implode(', ', array_unique($senders));
        }
        foreach ($graph->edgesOfKind(FlowEdgeKind::SENDS_TO, from: $message->id) as $edge) {
            $entry[] = '    ⇒ also published to other services over the ' . $graph->node($edge->to)->label;
        }

        return $entry;
    }

    private function handlerWithMessages(FlowNode $handler): string
    {
        $graph = $this->flowGraph->graph();
        $messages = array_map(fn (FlowEdge $edge): string => $graph->node($edge->from)->label, $graph->edgesOfKind(FlowEdgeKind::ROUTED_TO, to: $handler->id));

        return ($messages === [] ? '' : implode(', ', $messages) . ' → ') . $this->flowGraph->describe($handler);
    }

    /**
     * @param array<FlowNode> $nodes
     * @return list<FlowNode>
     */
    private function sorted(array $nodes): array
    {
        $nodes = array_values($nodes);
        usort($nodes, fn (FlowNode $first, FlowNode $second): int => [$first->label, $first->id] <=> [$second->label, $second->id]);

        return $nodes;
    }

    /**
     * @param list<string> $lines
     * @param list<string> $section
     */
    private function append(array &$lines, string $title, array $section): void
    {
        if ($section !== []) {
            $lines[] = '';
            $lines[] = "## {$title}";
            array_push($lines, ...$section);
        }
    }
}
