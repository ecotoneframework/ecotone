<?php

declare(strict_types=1);

namespace Ecotone\Modelling\EventSourcingExecutor;

use function array_filter;
use function array_map;
use function array_values;
use function count;

use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\InitialState;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Handler\ClassDefinition;
use Ecotone\Messaging\Handler\InterfaceToCall;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Messaging\Support\LicensingException;
use Ecotone\Modelling\AggregateFlow\AggregateVersionProperty;

use function implode;
use function in_array;
use function ltrim;
use function sprintf;

/**
 * licence Apache-2.0
 */
final class ApplyStyle
{
    private function __construct(
        public readonly ?string $initialStateMethodName,
    ) {
    }

    public function returnsNextState(): bool
    {
        return $this->initialStateMethodName !== null;
    }

    public static function resolveFor(ClassDefinition $classDefinition, InterfaceToCallRegistry $interfaceToCallRegistry): self
    {
        $applyMethods = self::methodsWith(Apply::class, $classDefinition->getPublicMethodNames(), $classDefinition, $interfaceToCallRegistry);
        $initialStateMethods = self::methodsWith(InitialState::class, [...$classDefinition->getPublicMethodNames(), ...$classDefinition->getNonPublicMethodNames()], $classDefinition, $interfaceToCallRegistry);
        $returningNextState = array_values(array_filter($applyMethods, self::returnsItsOwnClass(...)));
        $changingTheObject = array_values(array_filter($applyMethods, static fn (InterfaceToCall $applyMethod): bool => $applyMethod->hasReturnTypeVoid()));

        self::assertEveryApplyReturnsVoidOrItsOwnClass($applyMethods);
        self::assertOneStyle($classDefinition, $returningNextState, $changingTheObject);
        self::assertSingleInitialState($classDefinition, $initialStateMethods);

        if ($returningNextState === []) {
            self::assertNoInitialStateWithoutApply($classDefinition, $initialStateMethods, $applyMethods);
            self::assertNoInitialStateBesideApplyChangingTheObject($classDefinition, $initialStateMethods, $changingTheObject);

            return new self(null);
        }

        self::assertStaticTakingTheState($returningNextState);
        self::assertReadonly($classDefinition);
        self::assertInitialStateDeclared($classDefinition, $initialStateMethods);
        self::assertNoVersionProperty($classDefinition);
        self::assertInitialStateIsAPublicParameterlessStaticMethodReturningItsOwnClass($initialStateMethods[0], $classDefinition);

        return new self($initialStateMethods[0]->getMethodName());
    }

    public static function assertNoMetadataReadWithoutLicenceByApplyReturningNextState(ClassDefinition $classDefinition, InterfaceToCallRegistry $interfaceToCallRegistry): void
    {
        foreach (array_filter(self::methodsWith(Apply::class, $classDefinition->getPublicMethodNames(), $classDefinition, $interfaceToCallRegistry), self::returnsItsOwnClass(...)) as $applyMethod) {
            if ($applyMethod->getInterfaceParameterAmount() <= 2) {
                continue;
            }

            throw LicensingException::create(sprintf(
                'Using more parameters than the event and the current state for #[Apply] method %s is available as part of Ecotone Enterprise, and this application runs without an Enterprise licence. Either obtain an Enterprise licence (see https://docs.ecotone.tech/enterprise), or keep the event and the current state as the only parameters and carry the value you need (for example the time of the change) in the event itself.',
                $applyMethod,
            ));
        }
    }

    /**
     * @param string[] $classAttributesCallingInitialState
     */
    public static function assertInitialStateIsDeclaredWhereItIsCalled(InterfaceToCall $initialStateMethod, ClassDefinition $classDefinition, array $classAttributesCallingInitialState): void
    {
        foreach ($classAttributesCallingInitialState as $classAttribute) {
            if ($classDefinition->hasClassAnnotation(Type::attribute($classAttribute))) {
                return;
            }
        }

        throw ConfigurationException::create(sprintf(
            '%s is an #[InitialState] method, but %s is neither an #[EventSourcingAggregate], an #[EventSourcingSaga] nor a #[DecisionModel], so nothing would ever call it. Remove #[InitialState], or mark the class with one of those attributes and give it static #[Apply] methods returning the next state.',
            $initialStateMethod,
            $classDefinition->getClassType()->toString(),
        ));
    }

    /**
     * @param class-string $attributeClass
     * @param string[] $methodNames
     * @return InterfaceToCall[]
     */
    private static function methodsWith(string $attributeClass, array $methodNames, ClassDefinition $classDefinition, InterfaceToCallRegistry $interfaceToCallRegistry): array
    {
        $methods = [];
        foreach ($methodNames as $methodName) {
            $method = $interfaceToCallRegistry->getFor($classDefinition->getClassType()->toString(), $methodName);
            if ($method->hasMethodAnnotation(Type::object($attributeClass))) {
                $methods[] = $method;
            }
        }

        return $methods;
    }

    private static function returnsItsOwnClass(InterfaceToCall $method): bool
    {
        return ! $method->hasReturnTypeVoid()
            && ! $method->canItReturnNull()
            && ltrim($method->getReturnType()->toString(), '\\') === ltrim($method->getInterfaceName(), '\\');
    }

    /**
     * @param InterfaceToCall[] $applyMethods
     */
    private static function assertEveryApplyReturnsVoidOrItsOwnClass(array $applyMethods): void
    {
        foreach ($applyMethods as $applyMethod) {
            if ($applyMethod->hasReturnTypeVoid() || self::returnsItsOwnClass($applyMethod) || ! self::takesAnEvent($applyMethod)) {
                continue;
            }

            throw ConfigurationException::create(sprintf(
                '%s is an #[Apply] method and must return either void, changing the object it is called on, or its own class (self, static or %s), returning the next state.',
                $applyMethod,
                $applyMethod->getInterfaceName(),
            ));
        }
    }

    private static function takesAnEvent(InterfaceToCall $applyMethod): bool
    {
        return $applyMethod->getInterfaceParameterAmount() > 0 && $applyMethod->getFirstParameter()->isClassOrInterface();
    }

    /**
     * @param InterfaceToCall[] $returningNextState
     * @param InterfaceToCall[] $changingTheObject
     */
    private static function assertOneStyle(ClassDefinition $classDefinition, array $returningNextState, array $changingTheObject): void
    {
        if ($returningNextState === [] || $changingTheObject === []) {
            return;
        }

        throw ConfigurationException::create(sprintf(
            '%s mixes #[Apply] methods returning the next state (%s) with #[Apply] methods returning void (%s). Use one style for the whole class: every #[Apply] static and returning the next state, or every #[Apply] non-static and void.',
            $classDefinition->getClassType()->toString(),
            self::namesOf($returningNextState),
            self::namesOf($changingTheObject),
        ));
    }

    /**
     * @param InterfaceToCall[] $initialStateMethods
     */
    private static function assertSingleInitialState(ClassDefinition $classDefinition, array $initialStateMethods): void
    {
        if (count($initialStateMethods) < 2) {
            return;
        }

        throw ConfigurationException::create(sprintf(
            '%s declares more than one #[InitialState] method (%s). Keep a single one: the state before the first event.',
            $classDefinition->getClassType()->toString(),
            self::namesOf($initialStateMethods),
        ));
    }

    /**
     * @param InterfaceToCall[] $initialStateMethods
     * @param InterfaceToCall[] $applyMethods
     */
    private static function assertNoInitialStateWithoutApply(ClassDefinition $classDefinition, array $initialStateMethods, array $applyMethods): void
    {
        if ($initialStateMethods === [] || $applyMethods !== []) {
            return;
        }

        throw ConfigurationException::create(sprintf(
            '%s is an #[InitialState] method, but %s has no #[Apply] method to continue from that state. Add static #[Apply] methods taking the event and the current state and returning the next state, or remove #[InitialState].',
            $initialStateMethods[0],
            $classDefinition->getClassType()->toString(),
        ));
    }

    /**
     * @param InterfaceToCall[] $initialStateMethods
     * @param InterfaceToCall[] $changingTheObject
     */
    private static function assertNoInitialStateBesideApplyChangingTheObject(ClassDefinition $classDefinition, array $initialStateMethods, array $changingTheObject): void
    {
        if ($initialStateMethods === [] || $changingTheObject === []) {
            return;
        }

        throw ConfigurationException::create(sprintf(
            '%s is an #[InitialState] method, but the #[Apply] methods of %s return void and change the object, which starts from its parameterless constructor. Remove #[InitialState], or make every #[Apply] static and return the next state.',
            $initialStateMethods[0],
            $classDefinition->getClassType()->toString(),
        ));
    }

    /**
     * @param InterfaceToCall[] $returningNextState
     */
    private static function assertStaticTakingTheState(array $returningNextState): void
    {
        foreach ($returningNextState as $applyMethod) {
            if ($applyMethod->isStaticallyCalled() && self::takesTheStateAsSecondParameter($applyMethod)) {
                continue;
            }

            throw ConfigurationException::create(sprintf(
                '%s is an #[Apply] method returning the next state, so it must be static and take the current state as its second parameter: public static function %s(%s $event, self $state): self.',
                $applyMethod,
                $applyMethod->getMethodName(),
                self::takesAnEvent($applyMethod) ? ltrim($applyMethod->getFirstParameter()->getTypeHint(), '\\') : 'Event',
            ));
        }
    }

    private static function takesTheStateAsSecondParameter(InterfaceToCall $applyMethod): bool
    {
        return $applyMethod->getInterfaceParameterAmount() >= 2
            && ltrim($applyMethod->getSecondParameter()->getTypeHint(), '\\') === ltrim($applyMethod->getInterfaceName(), '\\');
    }

    private static function assertReadonly(ClassDefinition $classDefinition): void
    {
        if ($classDefinition->isReadonly()) {
            return;
        }

        throw ConfigurationException::create(sprintf(
            '%s has #[Apply] methods returning the next state, so it must be declared as a readonly class. Add the readonly modifier to the class, or make its #[Apply] methods non-static and void so they change the object instead.',
            $classDefinition->getClassType()->toString(),
        ));
    }

    /**
     * @param InterfaceToCall[] $initialStateMethods
     */
    private static function assertInitialStateDeclared(ClassDefinition $classDefinition, array $initialStateMethods): void
    {
        if ($initialStateMethods !== []) {
            return;
        }

        throw ConfigurationException::create(sprintf(
            '%s has #[Apply] methods returning the next state, so it must declare the state before the first event: add #[InitialState] public static function initialState(): self.',
            $classDefinition->getClassType()->toString(),
        ));
    }

    private static function assertNoVersionProperty(ClassDefinition $classDefinition): void
    {
        $versionProperty = AggregateVersionProperty::resolveFor($classDefinition);
        if ($versionProperty === null) {
            return;
        }

        throw ConfigurationException::create(sprintf(
            '%s has #[Apply] methods returning the next state, so every state is a new readonly object that Ecotone cannot write a version into. Remove the #[Version] property $%s: Ecotone tracks the version of such an aggregate itself.',
            $classDefinition->getClassType()->toString(),
            $versionProperty->propertyName,
        ));
    }

    private static function assertInitialStateIsAPublicParameterlessStaticMethodReturningItsOwnClass(InterfaceToCall $initialStateMethod, ClassDefinition $classDefinition): void
    {
        if (in_array($initialStateMethod->getMethodName(), $classDefinition->getPublicMethodNames(), true) && $initialStateMethod->isStaticallyCalled() && $initialStateMethod->getInterfaceParameterAmount() === 0 && self::returnsItsOwnClass($initialStateMethod)) {
            return;
        }

        throw ConfigurationException::create(sprintf(
            '%s is an #[InitialState] method and must be public, static, take no parameters and return its own class: #[InitialState] public static function %s(): self.',
            $initialStateMethod,
            $initialStateMethod->getMethodName(),
        ));
    }

    /**
     * @param InterfaceToCall[] $methods
     */
    private static function namesOf(array $methods): string
    {
        return implode(', ', array_map(static fn (InterfaceToCall $method): string => $method->getMethodName(), $methods));
    }
}
