<?php

declare(strict_types=1);

namespace Ecotone\Mcp;

use Ecotone\Api\Messaging\Flow\FlowEdge;
use Ecotone\Api\Messaging\Flow\FlowEdgeKind;
use Ecotone\Api\Messaging\Flow\FlowNode;
use Ecotone\Api\Messaging\Flow\FlowNodeKind;
use Ecotone\Api\Messaging\Flow\MessageFlowGraph;
use Ecotone\Messaging\Config\Flow\MessageFlowGraphBuilder;
use Ecotone\Messaging\Handler\InterfaceParameter;
use Ecotone\Messaging\Handler\InterfaceToCall;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;
use Ecotone\Messaging\Handler\Type;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use Throwable;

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
final class McpFlowGraph
{
    private const MAX_SOURCE_LINES = 45;
    private const MAX_HELPER_LINES = 20;
    private const MAX_HELPERS = 4;
    private const MAX_COLLABORATOR_SOURCE_LINES = 40;
    private const MAX_WHOLE_FILE_LINES = 110;
    public const EXPRESSION_LANGUAGE_MISSING = 'symfony/expression-language is not installed in this application, so string expressions in Ecotone attributes fail at runtime with "Missing Symfony Expression Language": use a header (for example deduplicationHeaderName) or a Closure instead, or require that package.';

    public static function hasExpressionLanguage(): bool
    {
        return class_exists('Symfony\\Component\\ExpressionLanguage\\ExpressionLanguage');
    }

    public const ATTRIBUTE_SEMANTICS = [
        'Splitter' => 'the method returns a list, and each element continues as its own message to outputChannelName (to gatherChannelName when set). An empty list sends nothing.',
        'Gathered' => 'collects the messages a splitter produced back into one list before the method runs.',
        'Deduplicated' => 'a message with the same id is handled only once; repeats are skipped. With deduplicationHeaderName the key is that header of the message; with expression it is the result of the expression (needs symfony/expression-language for a string expression). trackingName separates the keys of handlers that share messages.',
        'Delayed' => 'the message is delivered only after the given delay.',
        'TimeToLive' => 'the message is dropped when not consumed within the given time.',
        'Priority' => 'messages with a higher priority are consumed first from the channel.',
        'InternalHandler' => 'reachable only through its input channel, not by the buses; its return value, when not null, goes to outputChannelName.',
        'Transformer' => 'its return value replaces the payload and continues to outputChannelName.',
        'Router' => 'its return value names the channel or channels the message is sent to.',
        'Orchestrator' => 'its return value is the list of channels the message passes through, in order (a routing slip); each step returns the payload for the next.',
        'Fetch' => 'the parameter is loaded by the given expression (an aggregate or decision model by id) before the method runs.',
        'InstantRetry' => 'failures of the method are retried at once, the given number of times, before the error goes to the error channel.',
        'DelayedRetry' => 'failures are retried later, on the given schedule, before the message goes to the dead letter.',
        'ErrorChannel' => 'failures go to the named error channel instead of the default one.',
        'WithoutDatabaseTransaction' => 'the method runs outside the database transaction Ecotone otherwise opens around handlers.',
    ];

    private MessageFlowGraph $graph;
    private InterfaceToCallRegistry $classMetadata;

    /**
     * @param array<string, array{returnsValue: bool, parameters: list<array{0: string, 1: string}>, returnType: ?string}> $handlerSignatures
     */
    public function __construct(MessageFlowGraphBuilder $builder, private array $handlerSignatures)
    {
        $this->graph = $builder->build();
        $this->classMetadata = InterfaceToCallRegistry::createEmpty();
    }

    public function graph(): MessageFlowGraph
    {
        return $this->graph;
    }

    public function describe(FlowNode $node): string
    {
        $attributes = $node->attributes;
        $text = $node->kind->value . ' ' . $node->label;
        if (isset($attributes['routingKey']) && is_string($attributes['routingKey']) && $attributes['routingKey'] !== ($attributes['class'] ?? null)) {
            $text .= " (routing key `{$attributes['routingKey']}`)";
        }
        if (isset($attributes['routingKeys']) && is_array($attributes['routingKeys']) && $attributes['routingKeys'] !== []) {
            $keys = array_filter($attributes['routingKeys'], fn ($key): bool => is_string($key) && ! class_exists($key));
            if ($keys !== []) {
                $text .= ' (routing key `' . implode('`, `', $keys) . '`)';
            }
        }
        if (isset($attributes['endpointId']) && is_string($attributes['endpointId'])) {
            $text .= " [endpointId {$attributes['endpointId']}]";
        }
        $channels = $this->asynchronousChannelsOf($node);
        if ($channels !== []) {
            $text .= ' [asynchronous on channel ' . implode(', ', $channels) . ']';
        }
        if (isset($attributes['inputChannel']) && is_string($attributes['inputChannel'])) {
            $text .= " [input channel {$attributes['inputChannel']}]";
        }
        if (isset($attributes['owner']) && is_string($attributes['owner']) && $this->graph()->hasNode($attributes['owner'])) {
            $owner = $this->graph()->node($attributes['owner']);
            $text .= " [on {$owner->kind->value} {$owner->label}]";
        }
        if (($attributes['distributed'] ?? false) === true) {
            $text .= $this->repliesWithReturnValue($node) ? ' [distributed: receives from other services and sends its return value back to the sender as the reply]' : ' [distributed: receives from other services]';
        }
        if (isset($attributes['requestChannel']) && is_string($attributes['requestChannel'])) {
            $text .= " [request channel {$attributes['requestChannel']}]";
        }
        $location = $this->locationOf($node);
        if ($location !== null) {
            $text .= ' @ ' . $location;
        }

        return $text;
    }

    private function repliesWithReturnValue(FlowNode $node): bool
    {
        if ($node->kind !== FlowNodeKind::COMMAND_HANDLER) {
            return false;
        }
        return $this->signatureFor($node)['returnsValue'] ?? false;
    }

    /**
     * @return list<string>
     */
    public function asynchronousChannelsOf(FlowNode $node): array
    {
        return array_values(array_map(
            fn (FlowEdge $edge): string => $this->graph()->node($edge->from)->label,
            array_filter($this->graph()->edgesTo($node->id), fn (FlowEdge $edge): bool => $edge->kind === FlowEdgeKind::ASYNCHRONOUS),
        ));
    }

    public function locationOf(FlowNode $node): ?string
    {
        $attributes = $node->attributes;
        $class = $attributes['class'] ?? $attributes['interface'] ?? null;
        if (! is_string($class) || $class === '') {
            return null;
        }
        try {
            $method = $attributes['method'] ?? null;
            $reflection = is_string($method) && method_exists($class, $method) ? new ReflectionMethod($class, $method) : new ReflectionClass($class);
            $file = $reflection->getFileName();
            if ($file === false) {
                return null;
            }

            return self::relative($file) . ':' . $reflection->getStartLine();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    public function wholeFileOf(FlowNode $node): ?array
    {
        $class = $node->attributes['class'] ?? null;
        $method = $node->attributes['method'] ?? null;
        if (! is_string($class) || ! is_string($method) || ! method_exists($class, $method)) {
            return null;
        }
        $reflection = new ReflectionMethod($class, $method);
        $file = $reflection->getFileName();
        $lines = $file === false ? false : @file($file, FILE_IGNORE_NEW_LINES);
        if ($lines === false || count($lines) > self::MAX_WHOLE_FILE_LINES) {
            return null;
        }
        $text = self::linesOf(file: $file, start: 1, end: count($lines), maxLines: self::MAX_WHOLE_FILE_LINES, withAttributesAbove: false);
        $notes = [...$this->semanticsOf(class: $class, method: $method), ...$this->collaboratorsOf(class: $class, method: $method)];

        return [self::relative($file), $text . ($notes === [] ? '' : "\n" . implode("\n", $notes))];
    }

    public function sourceOf(FlowNode $node, int $maxLines = self::MAX_SOURCE_LINES): ?string
    {
        $class = $node->attributes['class'] ?? null;
        $method = $node->attributes['method'] ?? null;
        if (! is_string($class) || ! class_exists($class)) {
            return null;
        }
        try {
            if (is_string($method) && method_exists($class, $method)) {
                $reflection = new ReflectionMethod($class, $method);
                $file = $reflection->getFileName();
                if ($file === false) {
                    return null;
                }

                $source = self::linesOf(file: $file, start: $reflection->getStartLine(), end: $reflection->getEndLine(), maxLines: $maxLines, withAttributesAbove: true);
                if ($source === null) {
                    return null;
                }
                foreach (self::helpersCalledBy($reflection) as $helper) {
                    $source .= "\n" . self::linesOf(file: $file, start: $helper->getStartLine(), end: $helper->getEndLine(), maxLines: self::MAX_HELPER_LINES, withAttributesAbove: false);
                }
                $collaborators = [...$this->semanticsOf(class: $class, method: $method), ...$this->collaboratorsOf(class: $class, method: $method)];

                return $source . ($collaborators === [] ? '' : "\n" . implode("\n", $collaborators));
            }
            if (in_array($node->kind, [FlowNodeKind::COMMAND, FlowNodeKind::EVENT, FlowNodeKind::QUERY], true)) {
                return $this->fieldsOf($class);
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    public static function methodAround(string $class, string $method, int $markedLine): ?string
    {
        if (! method_exists($class, $method)) {
            return null;
        }
        $reflection = new ReflectionMethod($class, $method);
        $file = $reflection->getFileName();
        if ($file === false || $markedLine < $reflection->getStartLine() || $markedLine > $reflection->getEndLine()) {
            return null;
        }

        return self::linesOf(file: $file, start: $reflection->getStartLine(), end: $reflection->getEndLine(), maxLines: self::MAX_SOURCE_LINES, withAttributesAbove: true, marked: $markedLine);
    }

    public function signatureOf(FlowNode $handler): string
    {
        $signature = $this->signatureFor($handler);
        if ($signature === null) {
            return '';
        }
        $parameters = array_map(fn (array $parameter): string => ($parameter[0] === 'mixed' ? '' : self::shortType($parameter[0]) . ' ') . '$' . $parameter[1], $signature['parameters']);

        return '(' . implode(', ', $parameters) . ')' . ($signature['returnType'] === null ? '' : ': ' . self::shortType($signature['returnType']));
    }

    /**
     * @return array{returnsValue: bool, parameters: list<array{0: string, 1: string}>, returnType: ?string}|null
     */
    private function signatureFor(FlowNode $handler): ?array
    {
        $class = $handler->attributes['class'] ?? null;
        $method = $handler->attributes['method'] ?? null;

        return is_string($class) && is_string($method) ? ($this->handlerSignatures["{$class}::{$method}"] ?? null) : null;
    }

    public function handlerOf(string $class, string $method): ?FlowNode
    {
        foreach ($this->graph()->nodes() as $node) {
            if (($node->attributes['class'] ?? null) === $class && ($node->attributes['method'] ?? null) === $method && ! in_array($node->kind, [FlowNodeKind::COMMAND, FlowNodeKind::EVENT, FlowNodeKind::QUERY, FlowNodeKind::CHANNEL], true)) {
                return $node;
            }
        }

        return null;
    }

    public static function snippetAround(string $file, int $line, int $context = 6): ?string
    {
        if (! is_file($file)) {
            return null;
        }

        return self::linesOf(file: $file, start: max(1, $line - $context), end: $line + $context, maxLines: 2 * $context + 1, withAttributesAbove: false, marked: $line);
    }

    private static function linesOf(string $file, int $start, int $end, int $maxLines, bool $withAttributesAbove, ?int $marked = null): ?string
    {
        $lines = @file($file, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            return null;
        }
        if ($withAttributesAbove) {
            while ($start > 1 && preg_match('/^\s*#\[/', $lines[$start - 2] ?? '') === 1) {
                $start--;
            }
        }
        $selected = array_slice($lines, $start - 1, $end - $start + 1, true);
        $indent = PHP_INT_MAX;
        foreach ($selected as $text) {
            if (trim($text) !== '') {
                $indent = min($indent, strlen($text) - strlen(ltrim($text)));
            }
        }
        $output = [];
        foreach ($selected as $index => $text) {
            if (count($output) >= $maxLines) {
                $output[] = '… (' . ($end - $start + 1 - $maxLines) . ' more lines)';
                break;
            }
            $output[] = ($marked === $index + 1 ? '>' : ' ') . str_pad((string) ($index + 1), 4, ' ', STR_PAD_LEFT) . '| ' . rtrim(substr($text, $indent === PHP_INT_MAX ? 0 : $indent));
        }

        return implode("\n", $output);
    }

    /**
     * @return list<string>
     */
    private function semanticsOf(string $class, string $method): array
    {
        try {
            $handler = $this->classMetadata->getFor($class, $method);
        } catch (Throwable) {
            return [];
        }
        $attributes = array_map(fn (object $attribute): string => $attribute::class, $handler->getMethodAnnotations());
        foreach ($handler->getInterfaceParameters() as $parameter) {
            foreach ($parameter->getAnnotations() as $attribute) {
                $attributes[] = $attribute::class;
            }
        }
        $lines = [];
        foreach (array_unique($attributes) as $attribute) {
            $shortName = substr($attribute, (int) strrpos($attribute, '\\') + 1);
            if (str_starts_with($attribute, 'Ecotone\\') && isset(self::ATTRIBUTE_SEMANTICS[$shortName])) {
                $lines[] = "      #[{$shortName}] means: " . self::ATTRIBUTE_SEMANTICS[$shortName];
            }
            if (str_starts_with($attribute, 'Ecotone\\') && is_subclass_of($attribute, \Ecotone\Messaging\Attribute\WithExpression::class) && ! self::hasExpressionLanguage()) {
                $lines[] = '      ' . self::EXPRESSION_LANGUAGE_MISSING;
            }
        }

        return $lines;
    }

    /**
     * @return list<ReflectionMethod>
     */
    private static function helpersCalledBy(ReflectionMethod $handler): array
    {
        $class = $handler->getDeclaringClass();
        $file = $handler->getFileName();
        if ($file === false) {
            return [];
        }
        $found = [];
        $pending = [$handler];
        while ($pending !== [] && count($found) < self::MAX_HELPERS) {
            $method = array_shift($pending);
            $body = implode("\n", array_slice(file($file, FILE_IGNORE_NEW_LINES) ?: [], $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
            preg_match_all('/(?:\$this->|self::|static::)(\w+)\(/', $body, $calls);
            foreach (array_unique($calls[1]) as $name) {
                if (isset($found[$name]) || $name === $handler->getName() || ! $class->hasMethod($name)) {
                    continue;
                }
                $helper = $class->getMethod($name);
                if ($helper->isPublic() || $helper->getFileName() !== $file) {
                    continue;
                }
                $found[$name] = $helper;
                $pending[] = $helper;
            }
        }
        usort($found, fn (ReflectionMethod $first, ReflectionMethod $second): int => $first->getStartLine() <=> $second->getStartLine());

        return array_values($found);
    }

    /**
     * @return list<string>
     */
    private function collaboratorsOf(string $class, string $method): array
    {
        try {
            $parameters = array_slice([...$this->classMetadata->getFor($class, $method)->getInterfaceParameters()], 1);
            if (method_exists($class, '__construct')) {
                array_push($parameters, ...$this->classMetadata->getFor($class, '__construct')->getInterfaceParameters());
            }
        } catch (Throwable) {
            return [];
        }
        $lines = [];
        $seen = [];
        foreach ($parameters as $parameter) {
            $type = $parameter->getTypeHint();
            if (isset($seen[$type]) || ! $parameter->isClassOrInterface()) {
                continue;
            }
            $seen[$type] = true;
            $collaborator = new ReflectionClass($type);
            $file = $collaborator->getFileName();
            if ($file === false || str_contains($file, '/vendor/') || str_contains($file, '/packages/')) {
                continue;
            }
            if ($collaborator->getEndLine() - $collaborator->getStartLine() <= self::MAX_COLLABORATOR_SOURCE_LINES) {
                $lines[] = '      uses ' . $collaborator->getShortName() . ' (' . self::relative($file) . '):';
                foreach (explode("\n", self::linesOf(file: $file, start: $collaborator->getStartLine(), end: $collaborator->getEndLine(), maxLines: self::MAX_COLLABORATOR_SOURCE_LINES + 1, withAttributesAbove: true) ?? '') as $sourceLine) {
                    $lines[] = '        ' . $sourceLine;
                }
                continue;
            }
            $methods = [];
            try {
                foreach ($this->classMetadata->getForAllPublicMethodOf($type) as $collaboratorMethod) {
                    if ($collaborator->getMethod($collaboratorMethod->getMethodName())->getDeclaringClass()->getName() === $collaborator->getName()) {
                        $methods[] = $collaboratorMethod->getMethodName() . self::parametersOf(method: $collaboratorMethod, withDefaults: false) . self::returnTypeOf($collaboratorMethod);
                    }
                }
            } catch (Throwable) {
                continue;
            }
            if ($methods !== []) {
                $lines[] = '      uses ' . $collaborator->getShortName() . ' (' . self::relative($file) . '): ' . implode('; ', $methods);
            }
        }

        return $lines;
    }

    public static function parametersOf(InterfaceToCall $method, bool $withDefaults): string
    {
        $variadic = array_map(fn (ReflectionParameter $parameter): string => $parameter->getName(), array_filter((new ReflectionMethod((string) $method->getInterfaceName(), (string) $method->getMethodName()))->getParameters(), fn (ReflectionParameter $parameter): bool => $parameter->isVariadic()));

        return '(' . implode(', ', array_map(function (InterfaceParameter $parameter) use ($withDefaults, $variadic): string {
            $text = self::typeText($parameter->getTypeDescriptor()) . ' ' . (in_array($parameter->getName(), $variadic, true) ? '...' : '') . '$' . $parameter->getName();
            if ($withDefaults && $parameter->hasDefaultValue()) {
                $text .= ' = ' . str_replace("\n", '', var_export($parameter->getDefaultValue(), true));
            }

            return $text;
        }, [...$method->getInterfaceParameters()])) . ')';
    }

    public static function returnTypeOf(InterfaceToCall $method): string
    {
        $returnType = $method->getReturnType();
        if ($returnType === null) {
            return '';
        }
        $text = self::typeText($returnType);

        return ': ' . ($method->canItReturnNull() && ! str_starts_with($text, '?') && ! in_array($text, ['mixed', 'null', 'void'], true) && ! str_contains($text, 'null') ? '?' : '') . $text;
    }

    private static function typeText(Type $type): string
    {
        $parts = explode('|', self::shortType($type->toString()));
        if (count($parts) === 2 && in_array('null', $parts, true)) {
            return '?' . implode('', array_diff($parts, ['null']));
        }

        return implode('|', $parts);
    }

    private static function shortType(string $type): string
    {
        return preg_replace('/\\\\?(?:\w+\\\\)+(\w+)/', '$1', $type) ?? $type;
    }

    /**
     * @return list<string>
     */
    public function closestNames(string $reference, int $limit = 5): array
    {
        $needle = strtolower($reference);
        $scored = [];
        foreach ($this->graph()->nodes() as $node) {
            foreach (array_filter([$node->label, $node->attributes['routingKey'] ?? null, $node->attributes['endpointId'] ?? null], 'is_string') as $name) {
                $distance = levenshtein($needle, strtolower($name));
                if ($distance <= max(2, intdiv(strlen($needle), 4))) {
                    $scored[$name] = min($scored[$name] ?? PHP_INT_MAX, $distance);
                }
            }
        }
        asort($scored);

        return array_slice(array_keys($scored), 0, $limit);
    }

    public function stateOf(FlowNode $node): ?string
    {
        $class = $node->attributes['class'] ?? null;
        if (! is_string($class) || ! class_exists($class)) {
            return null;
        }
        $reflection = new ReflectionClass($class);
        $lines = [];
        $enums = [];
        if ($reflection->hasProperty('casts') && $reflection->hasMethod('getCasts')) {
            $defaults = $reflection->getDefaultProperties();
            $casts = is_array($defaults['casts'] ?? null) ? $defaults['casts'] : [];
            $columns = array_unique([...(is_array($defaults['fillable'] ?? null) ? $defaults['fillable'] : []), ...array_keys($casts)]);
            $lines[] = 'state (Eloquent columns): ' . implode(', ', array_map(fn (string $column): string => $column . (isset($casts[$column]) ? ': ' . self::shortType((string) $casts[$column]) : ''), $columns));
            foreach ($casts as $column => $cast) {
                if (is_string($cast) && enum_exists($cast)) {
                    $enums[$column] = $cast;
                }
            }
        } else {
            $traitProperties = [];
            foreach ($reflection->getTraits() as $trait) {
                foreach ($trait->getProperties() as $property) {
                    $traitProperties[$property->getName()] = true;
                }
            }
            $fields = [];
            foreach ($reflection->getProperties() as $property) {
                if ($property->isStatic() || $property->getDeclaringClass()->getName() !== $class || isset($traitProperties[$property->getName()])) {
                    continue;
                }
                $type = $property->getType();
                $fields[] = $property->getName() . ($type === null ? '' : ': ' . self::shortType((string) $type));
                if ($type instanceof ReflectionNamedType && enum_exists($type->getName())) {
                    $enums[$property->getName()] = $type->getName();
                }
            }
            if ($fields !== []) {
                $lines[] = 'state: ' . implode(', ', $fields);
            }
        }
        foreach ($enums as $field => $enum) {
            $lines[] = "{$field} values: " . implode(', ', array_map(fn ($case): string => $case->name, $enum::cases()));
        }

        return $lines === [] ? null : implode("\n", $lines);
    }

    private function fieldsOf(string $class): ?string
    {
        $fields = [];
        foreach ($this->classMetadata->getClassDefinitionFor(Type::object($class))->getProperties() as $property) {
            if ($property->isStatic()) {
                continue;
            }
            $type = self::typeText($property->getType());
            $fields[] = $property->getName() . ': ' . ($property->isNullable() && ! str_starts_with($type, '?') && $type !== 'mixed' ? '?' : '') . $type;
        }

        return $fields === [] ? null : 'fields: ' . implode(', ', $fields);
    }

    public static function relative(string $file): string
    {
        $workingDirectory = getcwd();
        if ($workingDirectory !== false && str_starts_with($file, rtrim($workingDirectory, '/') . '/')) {
            return substr($file, strlen(rtrim($workingDirectory, '/')) + 1);
        }

        return $file;
    }

    /**
     * @return list<FlowNode>
     */
    public function resolve(string $reference): array
    {
        $graph = $this->graph();
        if ($graph->hasNode($reference)) {
            return [$graph->node($reference)];
        }
        $exact = [];
        $partial = [];
        $needle = strtolower(ltrim($reference, '\\'));
        foreach ($graph->nodes() as $node) {
            $names = array_map('strtolower', array_filter([
                $node->label,
                $node->attributes['class'] ?? null,
                $node->attributes['routingKey'] ?? null,
                $node->attributes['endpointId'] ?? null,
                $node->attributes['name'] ?? null,
                isset($node->attributes['class'], $node->attributes['method']) ? $node->attributes['class'] . '::' . $node->attributes['method'] : null,
                ...(is_array($node->attributes['routingKeys'] ?? null) ? $node->attributes['routingKeys'] : []),
            ], 'is_string'));
            if (in_array($needle, $names, true)) {
                $exact[] = $node;
            } elseif (array_filter($names, fn (string $name): bool => str_contains($name, $needle)) !== []) {
                $partial[] = $node;
            }
        }

        return $exact !== [] ? $exact : $partial;
    }
}
