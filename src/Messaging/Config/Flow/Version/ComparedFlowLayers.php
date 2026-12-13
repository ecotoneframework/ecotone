<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Config\Flow\Version;

use Ecotone\Api\Messaging\Flow\FlowComparison;
use Ecotone\Api\Messaging\Flow\FlowEdge;
use Ecotone\Api\Messaging\Flow\FlowEdgeKind;
use Ecotone\Api\Messaging\Flow\FlowNode;
use Ecotone\Api\Messaging\Flow\FlowNodeKind;
use Ecotone\Api\Messaging\Flow\MessageFlowGraph;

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
final class ComparedFlowLayers
{
    private const CHANNELS = [FlowNodeKind::CHANNEL, FlowNodeKind::DISTRIBUTED_BUS];
    private const QUERIES = [FlowNodeKind::QUERY, FlowNodeKind::QUERY_HANDLER];

    public function __construct(private readonly bool $showChannels, private readonly bool $showQueries)
    {
    }

    public function shownOf(MessageFlowGraph $graph): MessageFlowGraph
    {
        $nodes = [];
        foreach ($graph->nodes() as $node) {
            $nodes[$node->id] = $node;
        }
        $edges = $graph->edges();
        foreach ($graph->nodes() as $node) {
            if (! $this->hides($node)) {
                continue;
            }
            unset($nodes[$node->id]);
            [$into, $out, $edges] = $this->withoutEdgesOf($node, $edges);
            if (! in_array($node->kind, self::CHANNELS, true)) {
                continue;
            }
            foreach ($out as $leaving) {
                if ($leaving->kind === FlowEdgeKind::ASYNCHRONOUS && isset($nodes[$leaving->to])) {
                    $nodes[$leaving->to] = $nodes[$leaving->to]->withAttributes(['asynchronousChannels' => [...($nodes[$leaving->to]->attributes['asynchronousChannels'] ?? []), $node->label]]);
                }
                foreach ($into as $entering) {
                    if ($entering->from !== $leaving->to) {
                        $edges[] = new FlowEdge(from: $entering->from, to: $leaving->to, kind: $entering->kind, attributes: ['through' => [...($entering->attributes['through'] ?? []), $node->label, ...($leaving->attributes['through'] ?? [])]]);
                    }
                }
            }
        }

        return MessageFlowGraph::create(array_values($nodes), $edges);
    }

    /**
     * @return array{channels: int, queries: int}
     */
    public function notListedIn(FlowComparison $comparison, MessageFlowGraph $from, MessageFlowGraph $to): array
    {
        return [
            'channels' => $this->showChannels ? 0 : $this->changesIn(comparison: $comparison, from: $from, to: $to, kinds: self::CHANNELS),
            'queries' => $this->showQueries ? 0 : $this->changesIn(comparison: $comparison, from: $from, to: $to, kinds: self::QUERIES),
        ];
    }

    private function hides(FlowNode $node): bool
    {
        return (! $this->showChannels && in_array($node->kind, self::CHANNELS, true)) || (! $this->showQueries && in_array($node->kind, self::QUERIES, true));
    }

    /**
     * @param list<FlowEdge> $edges
     * @return array{list<FlowEdge>, list<FlowEdge>, list<FlowEdge>}
     */
    private function withoutEdgesOf(FlowNode $node, array $edges): array
    {
        $into = [];
        $out = [];
        $others = [];
        foreach ($edges as $edge) {
            match (true) {
                $edge->to === $node->id && $edge->from === $node->id => null,
                $edge->to === $node->id => $into[] = $edge,
                $edge->from === $node->id => $out[] = $edge,
                default => $others[] = $edge,
            };
        }

        return [$into, $out, $others];
    }

    /**
     * @param list<FlowNodeKind> $kinds
     */
    private function changesIn(FlowComparison $comparison, MessageFlowGraph $from, MessageFlowGraph $to, array $kinds): int
    {
        $ofKinds = [];
        foreach ([...$from->nodesOfKind(...$kinds), ...$to->nodesOfKind(...$kinds)] as $node) {
            $ofKinds[$node->id] = true;
        }
        $changes = 0;
        foreach ([...$comparison->addedNodes, ...$comparison->removedNodes, ...array_map(static fn ($change): FlowNode => $change->after, $comparison->changedNodes)] as $node) {
            $changes += isset($ofKinds[$node->id]) ? 1 : 0;
        }
        foreach ([...$comparison->addedEdges, ...$comparison->removedEdges, ...array_map(static fn ($change): FlowEdge => $change->after, $comparison->changedEdges)] as $edge) {
            $changes += isset($ofKinds[$edge->from]) || isset($ofKinds[$edge->to]) ? 1 : 0;
        }

        return $changes;
    }
}
