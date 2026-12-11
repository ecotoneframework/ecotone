<?php

declare(strict_types=1);

namespace Ecotone\Mcp;

use Ecotone\Api\Messaging\Flow\FlowEdge;
use Ecotone\Api\Messaging\Flow\FlowEdgeKind;
use Ecotone\Api\Messaging\Flow\FlowNode;
use Ecotone\Api\Messaging\Flow\FlowNodeKind;
use InvalidArgumentException;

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
final class McpFlowTool implements McpTool
{
    private const DEFAULT_DEPTH = 12;
    private const MAX_LINES = 900;
    private const MAX_CODE_LEVEL = 3;

    public function __construct(private McpFlowGraph $flowGraph, private string $serviceName)
    {
    }

    public function name(): string
    {
        return 'ecotone_flow';
    }

    public function description(): string
    {
        return "Explains one business flow of Ecotone service `{$this->serviceName}` in one call: starting from a message or handler it follows downstream what it triggers (handlers, the events and commands they send, asynchronous channels, projections, orchestrator steps) "
            . 'and upstream what triggers it (as an outline), and prints the source code of every downstream handler (with its attributes and the public methods of the application services it uses) and the fields of every message, so you do not need to open those files. '
            . 'Where the flow leaves for another service over the Distributed Bus it names the routing key to continue with on that service\'s Ecotone MCP. '
            . 'Given an aggregate, saga or projection name it lists its state and everything that can happen to it. '
            . 'Use it first for "what happens when X", "how does X work", "who sends X", "what can happen to an X", "where do I hook in a change to X".';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'of' => ['type' => 'string', 'description' => 'A message class or short name, a routing key, a handler (Class::method, endpointId), an aggregate, saga or projection name, or a channel name'],
                'direction' => ['type' => 'string', 'enum' => ['downstream', 'upstream', 'both'], 'description' => 'downstream: what it triggers; upstream: what triggers it; both is the default'],
                'depth' => ['type' => 'integer', 'description' => 'How many steps to follow, default ' . self::DEFAULT_DEPTH],
                'code' => ['type' => 'boolean', 'description' => 'Include the source of every handler on the way and the fields of every message (default true); false for the outline only'],
            ],
            'required' => ['of'],
        ];
    }

    public function call(array $arguments): string
    {
        $of = $arguments['of'] ?? null;
        if (! is_string($of) || $of === '') {
            throw new InvalidArgumentException('Pass `of`: a message class, routing key, handler (Class::method or endpointId) or channel name.');
        }
        $direction = $arguments['direction'] ?? 'both';
        $depth = is_int($arguments['depth'] ?? null) && $arguments['depth'] > 0 ? $arguments['depth'] : self::DEFAULT_DEPTH;
        $rendering = new McpFlowRendering(withCode: ($arguments['code'] ?? true) !== false);

        $candidates = $this->flowGraph->resolve($of);
        if ($candidates === []) {
            $closest = $this->flowGraph->closestNames($of);

            return "Nothing in service `{$this->serviceName}` is named `{$of}`: no message, routing key or handler of that name exists here, so a message sent with that routing key is not handled by this service."
                . ($closest === [] ? ' Call ecotone_catalogue to see every name.' : ' Closest names here: `' . implode('`, `', $closest) . '`. Routing keys must match exactly (a subscription may use * wildcards).')
                . $this->droppedDistributedEvent($of);
        }
        if (count($candidates) > 1) {
            $start = $this->preferred($candidates);
            if ($start === null) {
                return "`{$of}` matches several parts of the flow; call again with one of these ids as `of`:\n" . implode("\n", array_map(fn (FlowNode $node): string => "- {$node->id} — " . $this->flowGraph->describe($node), array_slice($candidates, 0, 30)));
            }
        } else {
            $start = $candidates[0];
        }

        if (in_array($start->kind, [FlowNodeKind::AGGREGATE, FlowNodeKind::SAGA, FlowNodeKind::PROJECTION], true)) {
            return $this->overviewOf($start);
        }
        $lines = [$this->flowGraph->describe($start)];
        $startSource = $rendering->withCode ? $this->codeOf(node: $start, level: 0, rendering: $rendering) : null;
        if ($startSource !== null) {
            $lines[] = $startSource;
        }
        if ($direction === 'upstream' || $direction === 'both') {
            $lines[] = '';
            $lines[] = 'Triggered by (upstream):';
            $visited = [$start->id => true];
            $before = count($lines);
            $this->upstream(node: $start, level: 1, depth: $depth, visited: $visited, lines: $lines, rendering: $rendering);
            if (count($lines) === $before) {
                $lines[] = '  nothing in this service sends it: it comes from a controller, console command or test calling a bus or gateway directly' . ($start->kind === FlowNodeKind::EVENT ? ', or an event-sourced aggregate recording it' : '');
            }
        }
        if ($direction === 'downstream' || $direction === 'both') {
            $lines[] = '';
            $lines[] = 'Triggers (downstream):';
            $visited = [$start->id => true];
            $before = count($lines);
            $this->downstream(node: $start, level: 1, depth: $depth, visited: $visited, lines: $lines, rendering: $rendering, from: $start);
            if (count($lines) === $before) {
                $lines[] = '  nothing further';
            }
        }
        if ($rendering->codeCutBelowMaxLevel) {
            $lines[] = '';
            $lines[] = 'Code is shown for the first ' . self::MAX_CODE_LEVEL . ' steps; call ecotone_flow(of: <a later step>) for the code of a later step.';
        }
        if (count($lines) > self::MAX_LINES) {
            $lines = [...array_slice($lines, 0, self::MAX_LINES), '... cut at ' . self::MAX_LINES . ' lines; ask with a smaller `depth` or start from a later step.'];
        }

        return implode("\n", $lines);
    }

    private function codeOf(FlowNode $node, int $level, McpFlowRendering $rendering): ?string
    {
        $wholeFile = $level <= 1 ? $this->flowGraph->wholeFileOf($node) : null;
        if ($wholeFile === null) {
            return $this->flowGraph->sourceOf($node);
        }
        [$file, $text] = $wholeFile;
        if (isset($rendering->shownFiles[$file])) {
            return "(its whole file {$file} is shown above)";
        }
        $rendering->shownFiles[$file] = true;

        return "whole file {$file}:\n" . $text;
    }

    private function overviewOf(FlowNode $owner): string
    {
        $graph = $this->flowGraph->graph();
        $lines = [$this->flowGraph->describe($owner)];
        $state = $this->flowGraph->stateOf($owner);
        if ($state !== null) {
            $lines[] = $state;
        }
        $handlers = array_filter($graph->nodes(), fn (FlowNode $node): bool => ($node->attributes['owner'] ?? null) === $owner->id);
        foreach ($graph->edgesOfKind(FlowEdgeKind::PROJECTS_INTO, to: $owner->id) as $edge) {
            $handlers[] = $graph->node($edge->from);
        }
        $lines[] = '';
        $lines[] = 'Everything that can happen to it (message → handler → what the handler sends):';
        foreach ($handlers as $handler) {
            $receives = array_map(fn (FlowEdge $edge): string => $graph->node($edge->from)->kind->value . ' ' . $graph->node($edge->from)->label, $graph->edgesOfKind(FlowEdgeKind::ROUTED_TO, to: $handler->id));
            $sends = array_map(fn (FlowEdge $edge): string => $graph->node($edge->to)->kind->value . ' ' . $graph->node($edge->to)->label, array_filter($graph->edgesFrom($handler->id), fn (FlowEdge $edge): bool => in_array($edge->kind, [FlowEdgeKind::EMITS, FlowEdgeKind::SENDS_TO, FlowEdgeKind::CALLS], true)));
            $senders = [];
            foreach ($graph->edgesOfKind(FlowEdgeKind::ROUTED_TO, to: $handler->id) as $edge) {
                foreach ($graph->edgesTo($edge->from) as $incoming) {
                    if ($incoming->kind === FlowEdgeKind::EMITS) {
                        $senders[] = $graph->node($incoming->from)->label;
                    } elseif ($incoming->kind === FlowEdgeKind::DISTRIBUTES) {
                        $senders[] = 'another service';
                    }
                }
            }
            $lines[] = '- ' . (implode(', ', $receives) ?: '?') . ' → ' . $handler->label . ($senders === [] ? '' : ' (sent by ' . implode(', ', array_unique($senders)) . ')') . ($sends === [] ? '' : ' → ' . implode(', ', $sends));
            $signature = $this->flowGraph->signatureOf($handler);
            $location = $this->flowGraph->locationOf($handler);
            if ($signature !== '' || $location !== null) {
                $lines[] = '    ' . $handler->label . $signature . ($location === null ? '' : " @ {$location}");
            }
        }
        $lines[] = '';
        $lines[] = 'Call ecotone_flow(of: <Class::method>) for the code of one of these handlers, or ecotone_flow(of: <message>) to follow a message further.';

        return implode("\n", $lines);
    }

    private function droppedDistributedEvent(string $routingKey): string
    {
        $graph = $this->flowGraph->graph();
        foreach ($graph->nodesOfKind(FlowNodeKind::DISTRIBUTED_BUS) as $bus) {
            if ($graph->edgesOfKind(FlowEdgeKind::DISTRIBUTES, from: $bus->id) !== []) {
                return "\n\nThis service receives events from other services over the Distributed Bus. If another service publishes `{$routingKey}` to it (that service's ecotone_flow of `{$routingKey}` shows where it goes), each such event arrives, finds no handler, and is acknowledged: it does not fail, it is not kept in the dead letter, and it will not be delivered again after a fix. "
                    . 'Whatever those events should have changed here is missing for good: to find it, compare the data of the sending service with this one.';
            }
        }

        return '';
    }

    /**
     * @param list<FlowNode> $candidates
     */
    private function preferred(array $candidates): ?FlowNode
    {
        foreach ([[FlowNodeKind::COMMAND, FlowNodeKind::EVENT, FlowNodeKind::QUERY], [FlowNodeKind::AGGREGATE, FlowNodeKind::SAGA, FlowNodeKind::PROJECTION]] as $kinds) {
            $matching = array_values(array_filter($candidates, fn (FlowNode $node): bool => in_array($node->kind, $kinds, true)));
            if (count($matching) === 1) {
                return $matching[0];
            }
        }

        return null;
    }

    /**
     * @param array<string, true> $visited
     * @param list<string> $lines
     */
    private function downstream(FlowNode $node, int $level, int $depth, array &$visited, array &$lines, McpFlowRendering $rendering, ?FlowNode $from = null): void
    {
        if ($level > $depth) {
            return;
        }
        $graph = $this->flowGraph->graph();
        if ($node->kind === FlowNodeKind::DISTRIBUTED_BUS) {
            $this->leavingService(bus: $node, from: $from, level: $level, lines: $lines);

            return;
        }
        $arrivesFromOtherServices = $graph->edgesOfKind(FlowEdgeKind::DISTRIBUTES, to: $node->id) !== [];
        foreach ($graph->edgesFrom($node->id) as $edge) {
            if ($edge->kind === FlowEdgeKind::ASYNCHRONOUS || $edge->kind === FlowEdgeKind::DISTRIBUTES) {
                continue;
            }
            $target = $graph->node($edge->to);
            if ($arrivesFromOtherServices && $edge->kind === FlowEdgeKind::ROUTED_TO && ($target->attributes['distributed'] ?? false) !== true) {
                $lines[] = str_repeat('  ', $level + 1) . "⚠ {$target->label} below is not #[Distributed]: it runs only when this service publishes `{$node->label}` itself, never for the `{$node->label}` other services send. Add #[Distributed] to it to receive those.";
            }
            $this->step(edge: $edge, next: $target, level: $level, depth: $depth, visited: $visited, lines: $lines, rendering: $rendering, downstream: true, from: $node);
        }
    }

    /**
     * @param list<string> $lines
     */
    private function leavingService(FlowNode $bus, ?FlowNode $from, int $level, array &$lines): void
    {
        $indent = str_repeat('  ', $level);
        $keys = [];
        if ($from !== null && in_array($from->kind, [FlowNodeKind::EVENT, FlowNodeKind::COMMAND], true) && is_string($from->attributes['routingKey'] ?? null)) {
            $keys[] = [null, $from->attributes['routingKey']];
        }
        if ($from !== null) {
            $keys = [...$keys, ...self::distributedCallsIn($this->flowGraph->sourceOf($from, PHP_INT_MAX) ?? '')];
        }
        $replies = [];
        if ($from !== null) {
            preg_match_all('/replyRoutingKey:\s*[\'"]([^\'"]+)[\'"]/', $this->flowGraph->sourceOf($from, PHP_INT_MAX) ?? '', $replyKeys);
            $replies = array_unique($replyKeys[1]);
        }
        foreach ($replies as $replyKey) {
            $lines[] = "{$indent}⇐ the other service answers with its handler's return value, delivered back here as `{$replyKey}`: continue with ecotone_flow(of: \"{$replyKey}\", direction: \"downstream\") on this service";
        }
        $subscriptions = (array) ($bus->attributes['eventSubscriptions'] ?? []);
        $commandMapping = (array) ($bus->attributes['commandMapping'] ?? []);
        $continued = false;
        foreach ($keys as [$targetService, $key]) {
            $services = $targetService !== null ? [$targetService] : array_keys(array_filter($subscriptions, fn ($patterns): bool => array_filter((array) $patterns, fn ($pattern): bool => fnmatch((string) $pattern, $key)) !== []));
            if ($services === [] && count($commandMapping) === 1) {
                $services = [array_key_first($commandMapping)];
            }
            foreach ($services as $service) {
                $lines[] = "{$indent}⇒ leaves this service as `{$key}` to service `{$service}`: continue with ecotone_flow(of: \"{$key}\", direction: \"downstream\") on the `{$service}` Ecotone MCP";
                $continued = true;
            }
        }
        if (! $continued) {
            foreach ($subscriptions as $service => $patterns) {
                $lines[] = "{$indent}⇒ service `{$service}` receives events matching " . implode(', ', (array) $patterns) . "; continue with ecotone_flow on the `{$service}` Ecotone MCP";
            }
            foreach ($commandMapping as $service => $channel) {
                $lines[] = "{$indent}⇒ commands for service `{$service}` leave over channel `{$channel}`; the routing key is in the handler code above";
            }
        }
    }

    /**
     * @return list<array{0: ?string, 1: string}>
     */
    private static function distributedCallsIn(string $source): array
    {
        $calls = [];
        $source = preg_replace('/^.{0,7}\| /m', '', $source) ?? $source;
        preg_match_all('/->(?:sendCommand|convertAndSendCommand|sendMessage)\(\s*(?:targetServiceName:\s*)?[\'"]([^\'"]+)[\'"]\s*,\s*(?:routingKey:\s*)?[\'"]([^\'"]+)[\'"]/', $source, $commands, PREG_SET_ORDER);
        foreach ($commands as [, $service, $key]) {
            $calls[] = [$service, $key];
        }
        if ($calls === []) {
            preg_match_all('/routingKey:\\s*[\'"]([^\'"]+)[\'"]/', $source, $named);
            foreach ($named[1] as $key) {
                $calls[] = [null, $key];
            }
        }

        return $calls;
    }

    /**
     * @param array<string, true> $visited
     * @param list<string> $lines
     */
    private function upstream(FlowNode $node, int $level, int $depth, array &$visited, array &$lines, McpFlowRendering $rendering): void
    {
        if ($level > $depth) {
            return;
        }
        $graph = $this->flowGraph->graph();
        foreach ($graph->edgesTo($node->id) as $edge) {
            if ($edge->kind === FlowEdgeKind::ASYNCHRONOUS) {
                continue;
            }
            $from = $graph->node($edge->from);
            if ($edge->kind === FlowEdgeKind::DISTRIBUTES) {
                $routingKey = $node->attributes['routingKey'] ?? $node->label;
                $lines[] = str_repeat('  ', $level) . "⇐ arrives from another service over the Distributed Bus only when that service sends exactly the routing key `{$routingKey}`: call ecotone_flow(of: \"{$routingKey}\", direction: \"upstream\") on the other service's Ecotone MCP to see who sends it there";
                continue;
            }
            $this->step(edge: $edge, next: $from, level: $level, depth: $depth, visited: $visited, lines: $lines, rendering: $rendering, downstream: false, from: $node);
        }
    }

    /**
     * @param array<string, true> $visited
     * @param list<string> $lines
     */
    private function step(FlowEdge $edge, FlowNode $next, int $level, int $depth, array &$visited, array &$lines, McpFlowRendering $rendering, bool $downstream, FlowNode $from): void
    {
        $arrow = $downstream ? '→' : '←';
        $inferred = $edge->isInferred() ? ' (found in the handler code)' : '';
        $line = str_repeat('  ', $level) . "{$arrow} {$edge->kind->value}{$inferred}: " . $this->flowGraph->describe($next);
        if (isset($visited[$next->id])) {
            $lines[] = $line . ' (shown above)';

            return;
        }
        $lines[] = $line;
        $visited[$next->id] = true;
        if ($rendering->withCode && $downstream && $level > self::MAX_CODE_LEVEL) {
            $rendering->codeCutBelowMaxLevel = true;
        }
        if ($rendering->withCode && $downstream && $level <= self::MAX_CODE_LEVEL) {
            $source = $this->codeOf(node: $next, level: $level, rendering: $rendering);
            if ($source !== null) {
                foreach (explode("\n", $source) as $sourceLine) {
                    $lines[] = str_repeat('  ', $level + 1) . $sourceLine;
                }
            }
        }
        if ($downstream) {
            $this->downstream(node: $next, level: $level + 1, depth: $depth, visited: $visited, lines: $lines, rendering: $rendering, from: $next->kind === FlowNodeKind::DISTRIBUTED_BUS ? $from : $next);
        } else {
            $this->upstream(node: $next, level: $level + 1, depth: $depth, visited: $visited, lines: $lines, rendering: $rendering);
        }
    }
}
