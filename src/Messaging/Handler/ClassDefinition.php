<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Handler;

use Attribute;
use Ecotone\AnnotationFinder\AnnotationResolver;
use Ecotone\AnnotationFinder\InMemory\InMemoryAnnotationFinder;
use Ecotone\Messaging\Handler\Type\ObjectType;
use Ecotone\Messaging\Support\Assert;
use Ecotone\Messaging\Support\InvalidArgumentException;
use ReflectionClass;
use ReflectionMethod;

/**
 * Class ClassDefinition
 * @package Ecotone\Messaging\Handler
 * @author Dariusz Gafka <support@simplycodedsoftware.com>
 */
/**
 * licence Apache-2.0
 */
class ClassDefinition
{
    private Type $classDescriptor;
    /**
     * @var ClassPropertyDefinition[]
     */
    private array $properties;
    /**
     * @var object[]
     */
    private array $classAnnotations;
    /**
     * @var string[]
     */
    private array $publicMethodNames;
    private bool $isAnnotation;
    private bool $isReadonly;
    /**
     * @var string[]
     */
    private array $nonPublicMethodNames;

    private function __construct(Type $classDescriptor, array $properties, array $annotations, array $publicMethodNames, bool $isAnnotation, bool $isReadonly, array $nonPublicMethodNames)
    {
        Assert::isTrue($classDescriptor->isClassOrInterface(), 'Cannot create class definition from non class ' . $classDescriptor->toString());

        $this->classDescriptor = $classDescriptor;
        $this->properties = $properties;
        $this->classAnnotations = $annotations;
        $this->publicMethodNames = $publicMethodNames;
        $this->isAnnotation = $isAnnotation;
        $this->isReadonly = $isReadonly;
        $this->nonPublicMethodNames = $nonPublicMethodNames;
    }

    public static function createFor(Type $classType): self
    {
        $annotationParser = InMemoryAnnotationFinder::createFrom([$classType->toString()]);
        $typeResolver = TypeResolver::create();

        $reflectionClass = new ReflectionClass($classType->toString());

        return new self(
            $classType,
            $typeResolver->getClassProperties($classType->toString()),
            $annotationParser->getAnnotationsForClass($classType->toString()),
            array_map(function (ReflectionMethod $method) {
                return $method->getName();
            }, $reflectionClass->getMethods(ReflectionMethod::IS_PUBLIC)),
            (bool)! empty($reflectionClass->getAttributes(Attribute::class)),
            $reflectionClass->isReadOnly(),
            array_map(function (ReflectionMethod $method) {
                return $method->getName();
            }, $reflectionClass->getMethods(ReflectionMethod::IS_PROTECTED | ReflectionMethod::IS_PRIVATE)),
        );
    }

    public static function createUsingAnnotationParser(Type $classType, AnnotationResolver $annotationParser, ?TypeResolver $typeResolver = null): ClassDefinition
    {
        $typeResolver ??= TypeResolver::createWithAnnotationParser($annotationParser);

        $reflectionClass = new ReflectionClass($classType->toString());

        return new self(
            $classType,
            $typeResolver->getClassProperties($classType->toString()),
            $annotationParser->getAnnotationsForClass($classType->toString()),
            array_map(function (ReflectionMethod $method) {
                return $method->getName();
            }, $reflectionClass->getMethods(ReflectionMethod::IS_PUBLIC)),
            (bool)! empty($reflectionClass->getAttributes(Attribute::class)),
            $reflectionClass->isReadOnly(),
            array_map(function (ReflectionMethod $method) {
                return $method->getName();
            }, $reflectionClass->getMethods(ReflectionMethod::IS_PROTECTED | ReflectionMethod::IS_PRIVATE)),
        );
    }

    /**
     * @return ClassPropertyDefinition[]
     */
    public function getProperties(): array
    {
        return $this->properties;
    }

    /**
     * @return string[]
     */
    public function getPublicMethodNames(): array
    {
        return $this->publicMethodNames;
    }

    /**
     * @param string $name
     *
     * @return ClassPropertyDefinition
     * @throws \Ecotone\Messaging\MessagingException
     */
    public function getProperty(string $name): ClassPropertyDefinition
    {
        foreach ($this->properties as $property) {
            if ($property->hasName($name)) {
                return $property;
            }
        }

        throw InvalidArgumentException::create("There is no property with name {$name} in {$this->classDescriptor->toString()}");
    }

    public function getClassType(): Type
    {
        return $this->classDescriptor;
    }

    public function hasProperty(string $name): bool
    {
        foreach ($this->properties as $property) {
            if ($property->getName() === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return ClassPropertyDefinition[]
     */
    public function getPropertiesWithAnnotation(Type $annotationClass): array
    {
        $propertiesWithAnnotation = [];
        foreach ($this->properties as $property) {
            if ($property->hasAnnotation($annotationClass)) {
                $propertiesWithAnnotation[] = $property;
            }
        }

        return $propertiesWithAnnotation;
    }

    /**
     * @return object[]
     */
    public function getClassAnnotations(?ObjectType $annotationType = null): array
    {
        if ($annotationType === null) {
            return $this->classAnnotations;
        }

        $foundAnnotations = [];
        foreach ($this->classAnnotations as $classAnnotation) {
            if ($annotationType->accepts($classAnnotation)) {
                $foundAnnotations[] = $classAnnotation;
            }
        }

        return $foundAnnotations;
    }

    public function getSingleClassAnnotation(ObjectType $annotationType): object
    {
        $foundAnnotations = $this->getClassAnnotations($annotationType);

        if (count($foundAnnotations) < 1) {
            throw InvalidArgumentException::create("Attribute {$annotationType} was not found for {$this}");
        }
        if (count($foundAnnotations) > 1) {
            throw InvalidArgumentException::create("Looking for single attribute {$annotationType}, however found more than one");
        }

        return $foundAnnotations[0];
    }

    public function findSingleClassAnnotation(ObjectType $annotationType): ?object
    {
        $foundAnnotations = $this->getClassAnnotations($annotationType);

        return $foundAnnotations[0] ?? null;
    }

    /**
     * @return string[]
     */
    public function getNonPublicMethodNames(): array
    {
        return $this->nonPublicMethodNames;
    }

    public function isReadonly(): bool
    {
        return $this->isReadonly;
    }

    public function isAnnotation(): bool
    {
        return $this->isAnnotation;
    }

    public function hasClassAnnotation(Type $type): bool
    {
        foreach ($this->getClassAnnotations() as $classAnnotation) {
            if (Type::createFromVariable($classAnnotation)->isCompatibleWith($type)) {
                return true;
            }
        }

        return false;
    }

    public function hasClassAnnotationOfPreciseType(Type $type): bool
    {
        foreach ($this->getClassAnnotations() as $classAnnotation) {
            if (Type::createFromVariable($classAnnotation)->equals($type)) {
                return true;
            }
        }

        return false;
    }

    public function __toString()
    {
        return $this->getClassType()->toString();
    }

    public function getMethodWithAnnotation(Type $annotation, InterfaceToCallRegistry $interfaceToCallRegistry): ?string
    {
        foreach ($this->getPublicMethodNames() as $method) {
            $methodToCheck = $interfaceToCallRegistry->getFor($this->getClassType()->toString(), $method);
            if ($methodToCheck->hasMethodAnnotation($annotation)) {
                return $method;
            }
        }

        return null;
    }
}
