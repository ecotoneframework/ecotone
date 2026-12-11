<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Handler\Processor\MethodInvoker;

use Ecotone\Messaging\Handler\InterfaceToCall;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\Pointcut\PointcutParser;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Messaging\Handler\Type\UnionType;
use Ecotone\Messaging\Support\InvalidArgumentException;

use function is_null;

use WeakMap;

/**
 * Class Pointcut
 * @package Ecotone\Messaging\Handler\Processor\MethodInvoker
 * @author  Dariusz Gafka <support@simplycodedsoftware.com>
 */
/**
 * licence Apache-2.0
 */
class Pointcut
{
    /**
     * @var WeakMap<InterfaceToCall, array<string, array<string, bool>>>|null
     */
    private static ?WeakMap $cutsOfInterfaces = null;

    /**
     * @var array<string, PointcutExpression>
     */
    private static array $parsedExpressions = [];

    private function __construct(private ?PointcutExpression $parsedExpression, private string $expression)
    {
    }

    /**
     * @param string $expression
     *
     * @return Pointcut
     */
    public static function createWith(string $expression): self
    {
        if ($expression === '') {
            return new self(null, '');
        }

        return new self(self::$parsedExpressions[$expression] ??= (new PointcutParser($expression))->parse(), $expression);
    }

    public static function initializeFrom(InterfaceToCall $interfaceToCall, array $parameterConverters): self
    {
        $optionalAttributes = [];
        $requiredAttributes = [];
        foreach ($interfaceToCall->getInterfaceParameters() as $interfaceParameter) {
            if (self::hasConverter($parameterConverters, $interfaceParameter)) {
                continue;
            }

            $type = $interfaceParameter->getTypeDescriptor()->withoutNull();
            if ($type instanceof UnionType) {
                if (! self::doesContainAnnotation($type)) {
                    continue;
                }

                foreach ($type->withoutNull()->getUnionTypes() as $unionType) {
                    if ($interfaceParameter->doesAllowNulls()) {
                        throw InvalidArgumentException::create("Error during initialization of pointcut. Union types can only be non nullable for expressions in {$interfaceToCall} parameter: {$interfaceParameter}");
                    }
                    if (! $unionType->isAttribute()) {
                        throw InvalidArgumentException::create("Error during initialization of pointcut. Union types can only combined from attributes, non attribute type given {$unionType->toString()} in {$interfaceToCall} parameter: {$interfaceParameter}");
                    }

                    $optionalAttributes[] = $unionType->toString();
                }
            } else {
                if (! $type->isClassNotInterface()) {
                    continue;
                }
                if (! $type->isAttribute()) {
                    continue;
                }

                if ($interfaceParameter->doesAllowNulls()) {
                    $optionalAttributes[] = $type->toString();
                } else {
                    $requiredAttributes[] = $type->toString();
                }
            }
        }

        $pointcut = '';
        if ($optionalAttributes) {
            $pointcut = '(' .  implode('||', $optionalAttributes) . ')';
        }
        if ($requiredAttributes) {
            $pointcut .= $pointcut ? '&&' : '';
            $pointcut .= implode('&&', array_map(fn (string $attribute) => '(' . $attribute . ')', $requiredAttributes));
        }

        return Pointcut::createWith($pointcut);
    }

    /**
     * @return Pointcut
     */
    public static function createEmpty(): self
    {
        return new self(null, '');
    }

    public function isEmpty(): bool
    {
        return is_null($this->parsedExpression);
    }

    public function doesItCut(InterfaceToCall $interfaceToCall, array $endpointAnnotations): bool
    {
        if ($this->parsedExpression === null) {
            return false;
        }

        $endpointAttributeClasses = '';
        foreach ($endpointAnnotations as $endpointAnnotation) {
            $endpointAttributeClasses .= $endpointAnnotation::class . '|';
        }

        self::$cutsOfInterfaces ??= new WeakMap();
        $cutsOfInterface = self::$cutsOfInterfaces[$interfaceToCall] ?? [];
        if (isset($cutsOfInterface[$this->expression][$endpointAttributeClasses])) {
            return $cutsOfInterface[$this->expression][$endpointAttributeClasses];
        }

        $cutsOfInterface[$this->expression][$endpointAttributeClasses] = $this->parsedExpression->doesItCutWith($endpointAnnotations, $interfaceToCall);
        self::$cutsOfInterfaces[$interfaceToCall] = $cutsOfInterface;

        return $cutsOfInterface[$this->expression][$endpointAttributeClasses];
    }

    private static function hasConverter(array $parameterConverters, mixed $interfaceParameter): bool
    {
        foreach ($parameterConverters as $parameterConverter) {
            if ($parameterConverter->isHandling($interfaceParameter)) {
                return true;
            }
        }

        return false;
    }

    private static function doesContainAnnotation(Type|UnionType $type): bool
    {
        foreach ($type->getUnionTypes() as $unionType) {
            if ($unionType->isAttribute()) {
                return true;
            }
        }

        return false;
    }
}
