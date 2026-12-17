<?php

namespace Ecotone\Messaging\Config\Container;

use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Messaging\Config\BootstrapConfiguration;
use Ecotone\Messaging\Endpoint\EndpointRunner;
use Ecotone\Messaging\Endpoint\PollingConsumer\ConsumerCoroutinesGuard;
use Ecotone\Messaging\Endpoint\PollingConsumer\OpenCoreConsumerCoroutines;
use Ecotone\Messaging\Handler\InterfaceToCall;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\AroundInterceptorBuilder;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\InterceptorWithPointCut;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\MethodInterceptorBuilder;
use Ecotone\Messaging\Support\Assert;
use Ecotone\Messaging\Support\InvalidArgumentException;

/**
 * licence Apache-2.0
 */
class MessagingContainerBuilder
{
    public const CONTINUOUS_POLLING_FIXED_RATE_IN_MILLISECONDS = 1;

    /**
     * Map of endpointId => endpointRunnerReferenceName
     * @var array<string, string> $pollingEndpoints
     */
    private array $pollingEndpoints = [];

    /**
     * @param array<MethodInterceptorBuilder> $beforeInterceptors
     * @param array<AroundInterceptorBuilder> $aroundInterceptors
     * @param array<MethodInterceptorBuilder> $afterInterceptors
     */
    public function __construct(
        private ContainerBuilder $builder,
        private InterfaceToCallRegistry $interfaceToCallRegistry,
        private ServiceConfiguration $applicationConfiguration,
        private BootstrapConfiguration $bootstrapConfiguration,
        private array $pollingMetadata = [],
        private array $beforeInterceptors = [],
        private array $aroundInterceptors = [],
        private array $afterInterceptors = [],
    ) {
    }

    public function getInterfaceToCall(InterfaceToCallReference $interfaceToCallReference): InterfaceToCall
    {
        return $this->interfaceToCallRegistry->getFor($interfaceToCallReference->getClassName(), $interfaceToCallReference->getMethodName());
    }

    public function getInterfaceToCallRegistry(): InterfaceToCallRegistry
    {
        return $this->interfaceToCallRegistry;
    }

    public function getServiceConfiguration(): ServiceConfiguration
    {
        return $this->applicationConfiguration;
    }

    public function getBootstrapConfiguration(): BootstrapConfiguration
    {
        return $this->bootstrapConfiguration;
    }

    public function registerPollingEndpoint(string $endpointId, Definition $definition, bool $withContinuousPolling, bool $drainsAQueue, array $streamsConsumed, array $handlersHandlingOneMessageAtATime): void
    {
        if (isset($this->pollingEndpoints[$endpointId])) {
            throw InvalidArgumentException::create("Endpoint with id {$endpointId} already exists");
        }
        $runnerReference = new EndpointRunnerReference($endpointId);
        $className = $definition->getClassName();
        if (! is_a($className, EndpointRunner::class, true)) {
            throw InvalidArgumentException::create("Endpoint runner {$className} must implement " . EndpointRunner::class);
        }

        $pollingMetadata = $this->getPollingConfigurationForPolledEndpoint($endpointId, $withContinuousPolling);
        ConsumerCoroutinesGuard::refuseEndpointWhoseMessagesCannotBeHandledAtOnce(endpointId: $endpointId, coroutines: $pollingMetadata->coroutines, drainsAQueue: $drainsAQueue, streamsConsumed: $streamsConsumed, handlersHandlingOneMessageAtATime: $handlersHandlingOneMessageAtATime);
        if ($pollingMetadata->coroutines > 1 && $this->bootstrapConfiguration->licenceKey === null) {
            throw OpenCoreConsumerCoroutines::refusalWithoutEnterpriseLicence(endpointId: $endpointId, coroutines: $pollingMetadata->coroutines);
        }
        $this->registerPollingMetadata($pollingMetadata);
        $this->register($runnerReference, $definition);
        $this->pollingEndpoints[$endpointId] = $endpointId;
    }

    public function getPollingEndpoints(): array
    {
        return $this->pollingEndpoints;
    }

    public function register(string|Reference $id, DefinedObject|Definition|Reference $definition): Reference
    {
        return $this->builder->register($id, $definition);
    }

    public function replace(string|Reference $id, DefinedObject|Definition|Reference $definition): Reference
    {
        return $this->builder->replace($id, $definition);
    }

    public function getDefinition(string|Reference $id): Definition
    {
        return $this->builder->getDefinition($id);
    }

    private function registerPollingMetadata(PollingMetadata $pollingMetadata): Reference
    {
        $endpointId = $pollingMetadata->getEndpointId();
        $reference = new PollingMetadataReference($endpointId);
        $this->builder->replace($reference, $pollingMetadata);
        return $reference;
    }

    /**
     * @return array<string, Definition|Reference|DefinedObject>
     */
    public function getDefinitions(): array
    {
        return $this->builder->getDefinitions();
    }

    public function has(string|Reference $id): bool
    {
        return $this->builder->has($id);
    }

    private function getPollingConfigurationForPolledEndpoint(string $endpointId, bool $withContinuousPolling): PollingMetadata
    {
        if (array_key_exists($endpointId, $this->pollingMetadata)) {
            $pollingMetadata = $this->pollingMetadata[$endpointId];
        } else {
            $pollingMetadata = PollingMetadata::create($endpointId);
        }

        if ($this->applicationConfiguration->defaultErrorChannel && $pollingMetadata->isErrorChannelEnabled && ! $pollingMetadata->getErrorChannelName()) {
            $pollingMetadata = $pollingMetadata
                ->withErrorChannelName($this->applicationConfiguration->defaultErrorChannel);
        }
        if ($this->applicationConfiguration->defaultMemoryLimitInMegabytes && ! $pollingMetadata->memoryLimitInMegabytes) {
            $pollingMetadata = $pollingMetadata
                ->withMemoryLimitInMegaBytes($this->applicationConfiguration->defaultMemoryLimitInMegabytes);
        }
        if ($this->applicationConfiguration->connectionRetryTemplate && ! $pollingMetadata->connectionRetryTemplate) {
            $pollingMetadata = $pollingMetadata
                ->withConnectionRetryTemplate($this->applicationConfiguration->connectionRetryTemplate);
        }

        if ($withContinuousPolling) {
            $pollingMetadata = $pollingMetadata->withFixedRateInMilliseconds(self::CONTINUOUS_POLLING_FIXED_RATE_IN_MILLISECONDS);
        }

        return $pollingMetadata;
    }

    public function getRelatedInterceptors(
        InterfaceToCallReference $interceptedInterface,
        array $endpointAnnotations,
        array $requiredInterceptorNames = [],
        array $customAroundInterceptors = [],
    ): MethodInterceptorsConfiguration {
        Assert::allInstanceOfType($endpointAnnotations, AttributeDefinition::class);
        $interceptedInterfaceToCall = $this->getInterfaceToCall($interceptedInterface);
        $endpointAnnotationsInstances = array_map(
            fn (AttributeDefinition $attributeDefinition) => $attributeDefinition->instance(),
            $endpointAnnotations
        );

        return new MethodInterceptorsConfiguration(
            $this->getRelatedInterceptorsFor(interceptors: $this->beforeInterceptors, interceptedInterface: $interceptedInterface, interceptedInterfaceToCall: $interceptedInterfaceToCall, endpointAnnotations: $endpointAnnotations, endpointAnnotationsInstances: $endpointAnnotationsInstances, requiredInterceptorNames: $requiredInterceptorNames),
            $this->getRelatedInterceptorsFor(interceptors: $this->aroundInterceptors, interceptedInterface: $interceptedInterface, interceptedInterfaceToCall: $interceptedInterfaceToCall, endpointAnnotations: $endpointAnnotations, endpointAnnotationsInstances: $endpointAnnotationsInstances, requiredInterceptorNames: $requiredInterceptorNames, customInterceptors: $customAroundInterceptors),
            $this->getRelatedInterceptorsFor(interceptors: $this->afterInterceptors, interceptedInterface: $interceptedInterface, interceptedInterfaceToCall: $interceptedInterfaceToCall, endpointAnnotations: $endpointAnnotations, endpointAnnotationsInstances: $endpointAnnotationsInstances, requiredInterceptorNames: $requiredInterceptorNames),
        );
    }

    /**
     * @param array<InterceptorWithPointCut> $interceptors
     * @param array<AttributeDefinition> $endpointAnnotations
     * @param array<object> $endpointAnnotationsInstances
     * @param array<string> $requiredInterceptorNames
     * @return array<Definition|Reference>
     */
    private function getRelatedInterceptorsFor(array $interceptors, InterfaceToCallReference $interceptedInterface, InterfaceToCall $interceptedInterfaceToCall, array $endpointAnnotations, array $endpointAnnotationsInstances, array $requiredInterceptorNames, array $customInterceptors = []): iterable
    {
        $relatedInterceptors = [];

        foreach ($interceptors as $interceptor) {
            foreach ($requiredInterceptorNames as $requiredInterceptorName) {
                if ($interceptor->hasName($requiredInterceptorName)) {
                    $relatedInterceptors[] = $interceptor;
                    break;
                }
            }

            if ($interceptor->doesItCutWith($interceptedInterfaceToCall, $endpointAnnotationsInstances)) {
                $relatedInterceptors[] = $interceptor;
            }
        }

        if ($customInterceptors) {
            $relatedInterceptors = $this->getSortedInterceptors(array_merge($relatedInterceptors, $customInterceptors));
        }

        return array_map(
            fn ($interceptorBuilder) => $interceptorBuilder->compileForInterceptedInterface($this, $interceptedInterface, $endpointAnnotations),
            $relatedInterceptors
        );
    }

    /**
     * @template T of InterceptorWithPointCut
     * @param T[] $interceptors
     * @return T[]
     */
    private function getSortedInterceptors(array $interceptors): array
    {
        usort(
            $interceptors,
            function (InterceptorWithPointCut $a, InterceptorWithPointCut $b) {
                return $a->getPrecedence() <=> $b->getPrecedence();
            }
        );

        return $interceptors;
    }
}
