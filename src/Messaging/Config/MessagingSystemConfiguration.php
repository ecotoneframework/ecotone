<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Config;

use function array_map;

use Ecotone\AnnotationFinder\AnnotationFinder;
use Ecotone\AnnotationFinder\AnnotationFinderFactory;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\AsynchronousEndpointAttribute;
use Ecotone\Api\Attribute\AsynchronousRunningEndpoint;
use Ecotone\Api\Attribute\ConsoleCommand;
use Ecotone\Api\ExtensionObject\CombinedMessageChannel;
use Ecotone\Api\ExtensionObject\DynamicMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\ExtensionObject\RetryTemplateBuilder;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Messaging\ConfiguredMessagingSystem;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\PollableChannel;
use Ecotone\Messaging\Channel\ChannelConsumedOneMessageAtATime;
use Ecotone\Messaging\Channel\ChannelInterceptorBuilder;
use Ecotone\Messaging\Channel\DynamicChannel\StreamsReceivedByDynamicChannel;
use Ecotone\Messaging\Channel\EventDrivenChannelInterceptorAdapter;
use Ecotone\Messaging\Channel\OutboxForwardingChannel;
use Ecotone\Messaging\Channel\PollableChannelInterceptorAdapter;
use Ecotone\Messaging\Channel\StreamPartitionedBetweenConsumers;
use Ecotone\Messaging\Channel\WrongHandlerAmountException;
use Ecotone\Messaging\Config\Annotation\AnnotationModuleRetrievingService;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\AsynchronousModule;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ExtensionObjectResolver;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\MethodInterceptor\BeforeSendChannelInterceptorBuilder;
use Ecotone\Messaging\Config\Container\AttributeDefinition;
use Ecotone\Messaging\Config\Container\ChannelReference;
use Ecotone\Messaging\Config\Container\CompilableBuilder;
use Ecotone\Messaging\Config\Container\Compiler\CompilerPass;
use Ecotone\Messaging\Config\Container\Compiler\ContainerImplementation;
use Ecotone\Messaging\Config\Container\Compiler\ModuleConfigurationCompilerPass;
use Ecotone\Messaging\Config\Container\Compiler\RegisterSingletonMessagingServices;
use Ecotone\Messaging\Config\Container\ContainerBuilder;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\GatewayProxyReference;
use Ecotone\Messaging\Config\Container\InterfaceToCallReference;
use Ecotone\Messaging\Config\Container\MessagingContainerBuilder;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Config\Licence\LicenceService;
use Ecotone\Messaging\ConfigurationVariableService;
use Ecotone\Messaging\Conversion\AutoCollectionConversionService;
use Ecotone\Messaging\Conversion\ConversionService;
use Ecotone\Messaging\Endpoint\ChannelAdapterConsumerBuilder;
use Ecotone\Messaging\Endpoint\MessageHandlerConsumerBuilder;
use Ecotone\Messaging\Endpoint\PollingConsumer\AsyncEndpointAnnotationContext;
use Ecotone\Messaging\Endpoint\PollingConsumer\AsyncHandlerAnnotationRegistry;
use Ecotone\Messaging\Gateway\MessagingEntrypointService;
use Ecotone\Messaging\Handler\Bridge\BridgeBuilder;
use Ecotone\Messaging\Handler\Gateway\GatewayProxyBuilder;
use Ecotone\Messaging\Handler\Gathering\NullPartCompletion;
use Ecotone\Messaging\Handler\Gathering\PartCompletion;
use Ecotone\Messaging\Handler\InterceptedEndpoint;
use Ecotone\Messaging\Handler\InterfaceToCall;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;
use Ecotone\Messaging\Handler\Logger\LoggingGateway;
use Ecotone\Messaging\Handler\Logger\LoggingService;
use Ecotone\Messaging\Handler\MessageHandlerBuilder;
use Ecotone\Messaging\Handler\MessageHandlerBuilderWithOutputChannel;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\AroundInterceptorBuilder;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\InterceptorWithPointCut;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\MethodInterceptorBuilder;
use Ecotone\Messaging\Handler\ServiceActivator\UninterruptibleServiceActivator;
use Ecotone\Messaging\Handler\Transformer\RoutingSlipPrepender;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Messaging\InMemoryConfigurationVariableService;
use Ecotone\Messaging\MessagingException;
use Ecotone\Messaging\NullableMessageChannel;
use Ecotone\Messaging\Support\Assert;
use Ecotone\Messaging\Support\AtomicFile;
use Ecotone\Messaging\Support\LicensingException;
use Ecotone\Modelling\Config\DatabaseTransaction\ManagesOwnTransaction;
use Ecotone\Modelling\Config\MessageBusChannel;
use Exception;

use function is_a;

use Psr\Container\ContainerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Class Configuration
 * @package Ecotone\Messaging\Config
 * @author  Dariusz Gafka <support@simplycodedsoftware.com>
 */
/**
 * licence Apache-2.0
 */
final class MessagingSystemConfiguration implements Configuration
{
    /**
     * @var MessageChannelBuilder[]
     */
    private array $channelBuilders = [];
    /**
     * @var MessageChannelBuilder[]
     */
    private array $defaultChannelBuilders = [];
    /**
     * @var ChannelInterceptorBuilder[]
     */
    private array $channelInterceptorBuilders = [];
    /**
     * @var MessageHandlerBuilder[]
     */
    private array $messageHandlerBuilders = [];
    /**
     * @var PollingMetadata[]
     */
    private array $pollingMetadata = [];
    /** @var GatewayProxyBuilder[] */
    private array $gatewayBuilders = [];
    /**
     * @var MessageHandlerConsumerBuilder[]
     */
    private array $consumerFactories = [];
    /**
     * @var ChannelAdapterConsumerBuilder[]
     */
    private array $channelAdapters = [];
    /**
     * @var MethodInterceptorBuilder[]
     */
    private array $beforeSendInterceptors = [];
    /**
     * @var MethodInterceptorBuilder[]
     */
    private array $beforeCallMethodInterceptors = [];
    /**
     * @var AroundInterceptorBuilder[]
     */
    private array $aroundMethodInterceptors = [];
    /**
     * @var MethodInterceptorBuilder[]
     */
    private array $afterCallMethodInterceptors = [];
    /**
     * @var CompilableBuilder[]
     */
    private array $converterBuilders = [];
    private ?Definition $conversionServiceDecoratorBuilder = null;
    private ?ModuleReferenceSearchService $moduleReferenceSearchService;
    private array $asynchronousEndpoints = [];
    /** @var array<string, list<array{reason: string, wayToHandleMoreAtOnce: string}>> */
    private array $handlersHandlingOneMessageAtATime = [];
    /**
     * @var array<string, AsynchronousEndpointAttribute[]>
     */
    private array $asynchronousExecutionAttributes = [];
    /**
     * @var array<string, bool>
     */
    private array $batchForwardingSourceChannels = [];
    /**
     * @var string[]
     */
    private array $declaredBatchForwardingChannels = [];
    /**
     * @var array<string, string[]>
     */
    private array $plainCombinedChannelUsages = [];
    private ServiceConfiguration $applicationConfiguration;
    private BootstrapConfiguration $bootstrapConfiguration;
    /**
     * @var string[]
     */
    private array $requiredConsumerEndpointIds = [];
    /**
     * @var ConsoleCommandConfiguration[]
     */
    private array $consoleCommands = [];

    /**
     * @var array<string, Definition|Reference> $serviceDefinitions
     */
    private array $serviceDefinitions = [];

    private InterfaceToCallRegistry $interfaceToCallRegistry;

    private bool $isRunningForEnterpriseLicence = false;
    /**
     * @var CompilerPass[] $compilerPasses
     */
    private array $compilerPasses = [];

    private ModuleConfigurationCompilerPass $moduleConfigurationCompilerPass;

    private bool $isRunningForTest = false;

    /**
     * @var array<string, string> $requiredReferences Map of referenceId => errorMessage
     */
    private array $requiredReferences = [];

    private ?ContainerInterface $externalContainer = null;

    private string $registeringModule = self::REGISTERED_OUTSIDE_A_MODULE;

    /**
     * @var array<string, string>
     */
    private array $registeringModules = [];

    /**
     * @param object[] $extensionObjects
     */
    private function __construct(ModuleRetrievingService $moduleConfigurationRetrievingService, array $extensionObjects, InterfaceToCallRegistry $preparationInterfaceRegistry, BootstrapConfiguration $bootstrapConfiguration)
    {
        $serviceConfiguration = self::resolveServiceConfiguration($extensionObjects, $bootstrapConfiguration->extensionObjects);
        $extensionObjects = array_merge(
            array_filter($extensionObjects, fn (?object $extensionObject): bool => ! $extensionObject instanceof ServiceConfigurationFromServiceContext),
            $bootstrapConfiguration->extensionObjects,
        );

        if (! $serviceConfiguration->connectionRetryTemplate) {
            if ($bootstrapConfiguration->isProductionConfiguration()) {
                $serviceConfiguration = $serviceConfiguration->withConnectionRetryTemplate(
                    RetryTemplateBuilder::exponentialBackOff(1000, 3)
                        ->maxRetries(5)
                );
            } else {
                $serviceConfiguration = $serviceConfiguration->withConnectionRetryTemplate(
                    RetryTemplateBuilder::exponentialBackOff(100, 3)
                        ->maxRetries(3)
                );
            }
        }

        $this->applicationConfiguration = $serviceConfiguration;
        $this->bootstrapConfiguration = $bootstrapConfiguration;
        $this->interfaceToCallRegistry = $preparationInterfaceRegistry;

        $extensionObjects = array_filter(
            $extensionObjects,
            function ($extensionObject) {
                if (is_null($extensionObject)) {
                    return false;
                }

                return ! ($extensionObject instanceof ServiceConfiguration);
            }
        );

        $this->isRunningForTest = ExtensionObjectResolver::contains(TestConfiguration::class, $extensionObjects);

        foreach (ExtensionObjectResolver::resolve(CombinedMessageChannel::class, $extensionObjects) as $combinedMessageChannel) {
            if ($combinedMessageChannel instanceof OutboxForwardingChannel) {
                $this->declaredBatchForwardingChannels[] = $combinedMessageChannel->getSourceChannelName();
                if ($combinedMessageChannel->getEmbeddedSourceChannelBuilder() !== null) {
                    $extensionObjects[] = $combinedMessageChannel->getEmbeddedSourceChannelBuilder();
                }
            } else {
                $this->plainCombinedChannelUsages[$combinedMessageChannel->getReferenceName()] = $combinedMessageChannel->combinedChannels;
            }
        }

        $extensionObjects[] = $serviceConfiguration;
        $extensionObjects[] = $bootstrapConfiguration;

        if ($bootstrapConfiguration->licenceKey !== null) {
            (new LicenceService())->validate($bootstrapConfiguration->licenceKey);
            $this->isRunningForEnterpriseLicence = true;
        }

        $this->initialize($moduleConfigurationRetrievingService, $extensionObjects, $serviceConfiguration, $bootstrapConfiguration);
    }

    /**
     * @param object[] $serviceContextExtensionObjects
     * @param object[] $bootstrapExtensionObjects
     */
    private static function resolveServiceConfiguration(array $serviceContextExtensionObjects, array $bootstrapExtensionObjects): ServiceConfiguration
    {
        $fromServiceContext = ExtensionObjectResolver::resolve(ServiceConfigurationFromServiceContext::class, $serviceContextExtensionObjects);
        $fromBootstrap = ExtensionObjectResolver::resolve(ServiceConfiguration::class, $bootstrapExtensionObjects);

        if (count($fromBootstrap) > 1) {
            throw ConfigurationException::create(
                'Ecotone was given more than one ServiceConfiguration in the extensionObjects passed to EcotoneLite. '
                . ServiceConfigurationFromServiceContext::ONLY_ONE_IS_READ
                . 'Keep one of them and move every with*() call onto it.'
            );
        }
        if ($fromBootstrap !== [] && $fromServiceContext !== []) {
            throw ConfigurationException::create(
                'Ecotone was given more than one ServiceConfiguration: one in the extensionObjects passed to EcotoneLite and one returned from ' . $fromServiceContext[0]->origin() . '. '
                . ServiceConfigurationFromServiceContext::ONLY_ONE_IS_READ
                . 'Keep one of them and move every with*() call onto it.'
            );
        }

        return $fromBootstrap[0] ?? ($fromServiceContext === [] ? ServiceConfiguration::createWithDefaults() : $fromServiceContext[0]->serviceConfiguration);
    }

    private function initialize(ModuleRetrievingService $moduleConfigurationRetrievingService, array $serviceExtensions, ServiceConfiguration $serviceConfiguration, BootstrapConfiguration $bootstrapConfiguration): void
    {
        $moduleReferenceSearchService = ModuleReferenceSearchService::createEmpty();

        $modules = $moduleConfigurationRetrievingService->findAllModuleConfigurations(array_diff(ModuleClassList::packageNames(), $bootstrapConfiguration->getEnabledModulePackageNames()));

        /** This will allow to delay all configuration when everything is already added to the MessagingConfiguration */
        $this->moduleConfigurationCompilerPass = new ModuleConfigurationCompilerPass($modules, $serviceExtensions, $serviceConfiguration, $bootstrapConfiguration, $this, $moduleReferenceSearchService);
        $this->moduleReferenceSearchService = $moduleReferenceSearchService;
    }

    public function getInterfaceToCallRegistry(): InterfaceToCallRegistry
    {
        return $this->interfaceToCallRegistry;
    }

    public function replaceServiceConfiguration(ServiceConfiguration $serviceConfiguration): void
    {
        $this->applicationConfiguration = $serviceConfiguration;
    }

    public static function getModuleClassesFor(BootstrapConfiguration $bootstrapConfiguration): array
    {
        $modulesClasses = [];
        foreach (array_intersect(ModuleClassList::packageNames(), $bootstrapConfiguration->getEnabledModulePackageNames()) as $availablePackage) {
            $modulesClasses = array_merge($modulesClasses, ModuleClassList::forPackage($availablePackage));
        }

        return array_filter($modulesClasses, fn (string $moduleClassName): bool => class_exists($moduleClassName) || interface_exists($moduleClassName));
    }

    public static function addCorePackage(BootstrapConfiguration $bootstrapConfiguration, bool $enableTestPackage): BootstrapConfiguration
    {
        $enabledModulePackageNames = array_diff($bootstrapConfiguration->getEnabledModulePackageNames(), [ModulePackageList::TEST_PACKAGE]);
        if ($enableTestPackage) {
            $enabledModulePackageNames[] = ModulePackageList::TEST_PACKAGE;
        }

        return $bootstrapConfiguration->withEnabledModulePackageNames($enabledModulePackageNames);
    }

    private function prepareAndOptimizeConfiguration(InterfaceToCallRegistry $interfaceToCallRegistry): void
    {
        $this->verifyEndpointAndChannelNameUniqueness();
        $this->beforeSendInterceptors = $this->orderMethodInterceptors($this->beforeSendInterceptors);
        $this->beforeCallMethodInterceptors = $this->orderMethodInterceptors($this->beforeCallMethodInterceptors);
        $this->aroundMethodInterceptors = $this->orderMethodInterceptors($this->aroundMethodInterceptors);
        $this->afterCallMethodInterceptors = $this->orderMethodInterceptors($this->afterCallMethodInterceptors);

        $this->registerServiceDefinition(
            AsyncEndpointAnnotationContext::class,
            new Definition(AsyncEndpointAnnotationContext::class)
        );

        foreach ($this->channelAdapters as $channelAdapter) {
            $channelAdapter->withEndpointAnnotations(array_merge($channelAdapter->getEndpointAnnotations(), [new AttributeDefinition(AsynchronousRunningEndpoint::class, [$channelAdapter->getEndpointId()])]));
        }
        $this->markConsoleCommandHandlers($interfaceToCallRegistry);

        if ($this->beforeSendInterceptors) {
            /** @var array<string, MethodInterceptorBuilder[]> $beforeSendInterceptorsByChannel */
            $beforeSendInterceptorsByChannel = [];
            foreach ($this->messageHandlerBuilders as $messageHandlerBuilder) {
                if ($messageHandlerBuilder instanceof MessageHandlerBuilderWithOutputChannel) {
                    $interceptorWithPointCuts = $this->getRelatedInterceptors($this->beforeSendInterceptors, $messageHandlerBuilder->getInterceptedInterface($interfaceToCallRegistry), $messageHandlerBuilder->getEndpointAnnotations(), $messageHandlerBuilder->getRequiredInterceptorNames());
                    foreach ($interceptorWithPointCuts as $interceptorReference) {
                        if (isset($beforeSendInterceptorsByChannel[$messageHandlerBuilder->getInputMessageChannelName()])) {
                            if (in_array($interceptorReference, $beforeSendInterceptorsByChannel[$messageHandlerBuilder->getInputMessageChannelName()], true)) {
                                continue;
                            }
                        }
                        $beforeSendInterceptorsByChannel[$messageHandlerBuilder->getInputMessageChannelName()][] = $interceptorReference;
                        $this->registerChannelInterceptor(new BeforeSendChannelInterceptorBuilder(
                            $interceptorReference,
                            $messageHandlerBuilder->getInputMessageChannelName(),
                            InterfaceToCallReference::fromInstance($messageHandlerBuilder->getInterceptedInterface($interfaceToCallRegistry)),
                            $messageHandlerBuilder->getEndpointAnnotations()
                        ));
                    }
                }
            }
        }

        krsort($this->channelInterceptorBuilders);

        $this->configureDefaultMessageChannels();
        $this->configureAsynchronousEndpoints($interfaceToCallRegistry);
        $this->refuseHandlersSharingADirectChannel();

        foreach ($this->requiredConsumerEndpointIds as $requiredConsumerEndpointId) {
            if (! array_key_exists($requiredConsumerEndpointId, $this->messageHandlerBuilders) && ! array_key_exists($requiredConsumerEndpointId, $this->channelAdapters)) {
                throw ConfigurationException::create("Consumer with id {$requiredConsumerEndpointId} has no configuration defined. Define consumer configuration and retry.");
            }
        }
        foreach ($this->pollingMetadata as $pollingMetadata) {
            if (! $this->hasMessageHandlerWithName($pollingMetadata) && ! $this->hasChannelAdapterWithName($pollingMetadata)) {
                throw ConfigurationException::create("Trying to register polling meta data for non existing endpoint {$pollingMetadata->getEndpointId()}. Verify if there is any asynchronous endpoint with such name.");
            }
            if ($pollingMetadata->getErrorChannelName() && ! isset($this->channelBuilders[$pollingMetadata->getErrorChannelName()])) {
                throw ConfigurationException::create("Trying to register polling meta data for non existing error channel `{$pollingMetadata->getErrorChannelName()}` for endpoint `{$pollingMetadata->getEndpointId()}`");
            }
        }
    }

    /**
     * @template T of MethodInterceptorBuilder|AroundInterceptorBuilder
     * @param array<T> $interceptors
     * @param InterfaceToCall $interceptedInterface
     * @param AttributeDefinition[] $endpointAnnotations
     * @param string[] $requiredInterceptorNames
     *
     * @return array<T>
     * @throws MessagingException
     */
    private function getRelatedInterceptors(array $interceptors, InterfaceToCall $interceptedInterface, iterable $endpointAnnotations, iterable $requiredInterceptorNames): iterable
    {
        Assert::allInstanceOfType($endpointAnnotations, AttributeDefinition::class);

        $relatedInterceptors = [];
        foreach ($requiredInterceptorNames as $requiredInterceptorName) {
            if (! $this->doesInterceptorWithNameExists($requiredInterceptorName)) {
                throw ConfigurationException::create("Can't find interceptor with name {$requiredInterceptorName} for {$interceptedInterface}");
            }
        }

        $endpointAnnotationsInstances = array_map(
            fn (AttributeDefinition $attributeDefinition) => $attributeDefinition->instance(),
            $endpointAnnotations
        );
        foreach ($interceptors as $interceptor) {
            foreach ($requiredInterceptorNames as $requiredInterceptorName) {
                if ($interceptor->hasName($requiredInterceptorName)) {
                    $relatedInterceptors[] = $interceptor;
                    break;
                }
            }

            if ($interceptor->doesItCutWith($interceptedInterface, $endpointAnnotationsInstances)) {
                $relatedInterceptors[] = $interceptor;
            }
        }

        return $relatedInterceptors;
    }

    /**
     *
     * @return bool
     */
    private function doesInterceptorWithNameExists(string $name): bool
    {
        /** @var InterceptorWithPointCut $interceptor */
        foreach (array_merge($this->aroundMethodInterceptors, $this->beforeCallMethodInterceptors, $this->afterCallMethodInterceptors) as $interceptor) {
            if ($interceptor->hasName($name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @inheritDoc
     */
    public function registerChannelInterceptor(ChannelInterceptorBuilder $channelInterceptorBuilder): Configuration
    {
        $this->channelInterceptorBuilders[$channelInterceptorBuilder->getPrecedence()][] = $channelInterceptorBuilder;

        return $this;
    }

    private function configureAsynchronousEndpoints(InterfaceToCallRegistry $interfaceToCallRegistry): void
    {
        /** @var array<string, AttributeDefinition[]> $asyncHandlerAnnotations */
        $asyncHandlerAnnotations = [];

        if ($this->batchForwardingSourceChannels !== [] && ! $this->isRunningForEnterpriseLicence) {
            throw LicensingException::create(sprintf('Batch forwarding for Message Channel `%s` is available only with Ecotone Enterprise licence. See https://docs.ecotone.tech/enterprise for details.', array_key_first($this->batchForwardingSourceChannels)));
        }
        foreach ($this->declaredBatchForwardingChannels as $declaredBatchForwardingChannel) {
            if (! isset($this->batchForwardingSourceChannels[$declaredBatchForwardingChannel])) {
                throw ConfigurationException::create("Outbox forwarding was configured with source Message Channel `{$declaredBatchForwardingChannel}`, yet no module enabled it for that channel. Outbox forwarding requires a Dbal backed Message Channel as the source and the Dbal package enabled.");
            }
            foreach ($this->plainCombinedChannelUsages as $combinedChannelReferenceName => $referencedChannels) {
                if (in_array($declaredBatchForwardingChannel, $referencedChannels, true)) {
                    throw ConfigurationException::create("Message Channel `{$declaredBatchForwardingChannel}` is the outbox source of an Outbox forwarding Message Channel and can not be reused inside Combined Message Channel `{$combinedChannelReferenceName}`. Define that flow with OutboxForwardingMessageChannel as well.");
                }
            }
        }
        $this->verifyBatchForwardingSourceChannelsAreNotUsedForExecution($this->batchForwardingSourceChannels);

        foreach ($this->asynchronousEndpoints as $targetEndpointId => $asynchronousMessageChannels) {
            $this->registerOnBehalfOf($this->getRegisteringModule(self::ASYNCHRONOUS_ENDPOINT, $targetEndpointId));
            $asynchronousMessageChannel = array_shift($asynchronousMessageChannels);
            if (! isset($this->channelBuilders[$asynchronousMessageChannel]) && ! isset($this->defaultChannelBuilders[$asynchronousMessageChannel])) {
                throw ConfigurationException::create("Registered asynchronous endpoint `{$targetEndpointId}`, however channel configuration for `{$asynchronousMessageChannel}` was not provided. Register it with SimpleMessageChannelBuilder::createQueueChannel('{$asynchronousMessageChannel}') from a #[ServiceContext] method, or in the extensionObjects: argument of EcotoneLite::bootstrap().");
            }

            $foundEndpoint = false;
            foreach ($this->messageHandlerBuilders as $key => $messageHandlerBuilder) {
                if ($messageHandlerBuilder->getEndpointId() === $targetEndpointId) {
                    $busRoutingChannel = $messageHandlerBuilder->getInputMessageChannelName();
                    $handlerExecutionChannel        = AsynchronousModule::getHandlerExecutionChannel($busRoutingChannel);
                    $this->messageHandlerBuilders[$key] = $messageHandlerBuilder->withInputChannelName($handlerExecutionChannel);
                    $this->registerMessageChannel(SimpleMessageChannelBuilder::createDirectMessageChannel($handlerExecutionChannel));

                    $handlerInterface = $messageHandlerBuilder->getInterceptedInterface($interfaceToCallRegistry);
                    /** @var Asynchronous|null $asyncAttribute */
                    $asyncAttribute = $handlerInterface->findSingleAnnotation(Type::object(Asynchronous::class));
                    if ($asyncAttribute === null) {
                        foreach ($messageHandlerBuilder->getEndpointAnnotations() as $annotation) {
                            if ($annotation->getClassName() === Asynchronous::class) {
                                $asyncAttribute = $annotation->instance();
                                break;
                            }
                        }
                    }
                    $endpointAnnotations = $asyncAttribute ? $asyncAttribute->asynchronousExecution : [];
                    $applicationEndpointAnnotations = array_filter($endpointAnnotations, static fn (object $annotation): bool => ! $annotation instanceof ManagesOwnTransaction);
                    if ($applicationEndpointAnnotations && ! $this->isRunningForEnterpriseLicence) {
                        throw LicensingException::create(Annotation\ModuleConfiguration\ErrorChannelExceptionMessages::asynchronousExecutionRequiresEnterprise($targetEndpointId));
                    }

                    $hasErrorChannel = false;
                    $hasDelayedRetry = false;
                    foreach ($endpointAnnotations as $endpointAnnotation) {
                        if ($endpointAnnotation instanceof \Ecotone\Api\Attribute\ErrorChannel) {
                            $hasErrorChannel = true;
                        } elseif ($endpointAnnotation instanceof \Ecotone\Api\Attribute\DelayedRetry) {
                            $hasDelayedRetry = true;
                        }
                    }
                    if ($hasErrorChannel && $hasDelayedRetry) {
                        throw ConfigurationException::create(
                            Annotation\ModuleConfiguration\ErrorChannelExceptionMessages::errorChannelAndDelayedRetryMutuallyExclusiveOnHandler($targetEndpointId)
                        );
                    }

                    foreach ($handlerInterface->getMethodAnnotations() as $methodAnnotation) {
                        if ($methodAnnotation instanceof \Ecotone\Api\Attribute\ErrorChannel) {
                            throw ConfigurationException::create(
                                Annotation\ModuleConfiguration\ErrorChannelExceptionMessages::errorChannelDirectlyOnAsyncHandlerMethod($targetEndpointId)
                            );
                        }
                        if ($methodAnnotation instanceof \Ecotone\Api\Attribute\DelayedRetry) {
                            throw ConfigurationException::create(
                                Annotation\ModuleConfiguration\ErrorChannelExceptionMessages::delayedRetryDirectlyOnAsyncHandlerMethod($targetEndpointId)
                            );
                        }
                    }

                    $contextAnnotations = [...$endpointAnnotations, ...($this->asynchronousExecutionAttributes[$targetEndpointId] ?? [])];
                    if ($hasDelayedRetry) {
                        $contextAnnotations[] = new AsynchronousRunningEndpoint($targetEndpointId);
                    }
                    $asyncHandlerAnnotations[$handlerExecutionChannel] = array_map(
                        fn ($a) => AttributeDefinition::fromObject($a),
                        $contextAnnotations
                    );

                    $consequentialChannels = $asynchronousMessageChannels;
                    $consequentialChannels[] = $handlerExecutionChannel;
                    /**
                     * This provides endpoint that is called by gateway (bus).
                     * Then it outputs message to asynchronous message channel.
                     * Then when message is consumed it's routed by routing slip
                     * to target handler
                     */
                    $generatedEndpointId = Uuid::v7()->toRfc4122();
                    $this->registerMessageHandler(
                        UninterruptibleServiceActivator::create(
                            new Definition(RoutingSlipPrepender::class, [
                                $consequentialChannels,
                                [
                                    MessageBusChannel::COMMAND_CHANNEL_NAME_BY_NAME,
                                    MessageBusChannel::EVENT_CHANNEL_NAME_BY_NAME,
                                ],
                                Reference::to(MessageBuilder::class),
                                MessageBusChannel::ROUTING_KEY_HEADER,
                            ]),
                            'transform',
                        )
                            ->withEndpointId($generatedEndpointId)
                            ->withInputChannelName($busRoutingChannel)
                            ->withOutputMessageChannel($asynchronousMessageChannel)
                    );

                    if (array_key_exists($messageHandlerBuilder->getEndpointId(), $this->pollingMetadata)) {
                        $this->pollingMetadata[$generatedEndpointId] = $this->pollingMetadata[$messageHandlerBuilder->getEndpointId()];
                        unset($this->pollingMetadata[$messageHandlerBuilder->getEndpointId()]);
                    }
                    $foundEndpoint = true;
                    break;
                }
            }

            if (! $foundEndpoint) {
                throw ConfigurationException::create("Registered asynchronous endpoint for not existing id {$targetEndpointId}");
            }
        }

        $this->registerOnBehalfOf(self::REGISTERED_OUTSIDE_A_MODULE);
        $this->registerServiceDefinition(
            AsyncHandlerAnnotationRegistry::class,
            new Definition(AsyncHandlerAnnotationRegistry::class, [$asyncHandlerAnnotations])
        );

        $asynchronousChannels = array_map(
            fn (MessageChannelBuilder $channel) => $channel->getMessageChannelName(),
            array_filter(
                $this->channelBuilders,
                fn (MessageChannelBuilder $channel) => $channel->isPollable()
                    && $channel->getMessageChannelName() !== NullableMessageChannel::CHANNEL_NAME
            )
        );

        foreach ($asynchronousChannels as $asynchronousChannel) {
            Assert::isTrue($this->channelBuilders[$asynchronousChannel]->isPollable(), "Asynchronous Message Channel {$asynchronousChannel} must be Pollable");
            //        needed for correct around intercepting, otherwise requestReply is outside of around interceptor scope
            /**
             * This is Bridge that will fetch the message and make use of routing_slip to target it
             * message handler.
             */
            if (isset($this->batchForwardingSourceChannels[$asynchronousChannel])) {
                if (! isset($this->channelAdapters[$asynchronousChannel])) {
                    unset($this->pollingMetadata[$asynchronousChannel]);
                }

                continue;
            }

            $this->messageHandlerBuilders[$asynchronousChannel] = BridgeBuilder::create()
                ->withInputChannelName($asynchronousChannel)
                ->withEndpointId($asynchronousChannel);
            $this->registeringModules[self::HANDLER . ':' . $asynchronousChannel] ??= $this->getRegisteringModule(self::CHANNEL, $asynchronousChannel);
        }

        $this->asynchronousEndpoints = [];
    }

    /**
     * @param array<string, bool> $batchForwardingSourceChannels
     */
    private function verifyBatchForwardingSourceChannelsAreNotUsedForExecution(array $batchForwardingSourceChannels): void
    {
        if ($batchForwardingSourceChannels === []) {
            return;
        }

        foreach ($this->asynchronousEndpoints as $targetEndpointId => $asynchronousMessageChannels) {
            $executionChannel = $asynchronousMessageChannels[array_key_last($asynchronousMessageChannels)];
            if (isset($batchForwardingSourceChannels[$executionChannel])) {
                throw ConfigurationException::create("Channel `{$executionChannel}` is a batched forwarding outbox, which only pushes messages forward to the next channel. It can not be used as execution channel for endpoint `{$targetEndpointId}`. Point the endpoint at the Combined Message Channel instead.");
            }
        }

        foreach ($this->messageHandlerBuilders as $messageHandlerBuilder) {
            if ($messageHandlerBuilder instanceof MessageHandlerBuilderWithOutputChannel && isset($batchForwardingSourceChannels[$messageHandlerBuilder->getOutputMessageChannelName()])) {
                throw ConfigurationException::create("Channel `{$messageHandlerBuilder->getOutputMessageChannelName()}` is a batched forwarding outbox, which only pushes messages forward to the next channel. It can not be used as output channel of {$messageHandlerBuilder}. Point the output at the Combined Message Channel instead.");
            }
        }
    }

    private function refuseHandlersSharingADirectChannel(): void
    {
        $subscribedHandlers = [];
        foreach ($this->messageHandlerBuilders as $messageHandlerBuilder) {
            $channelName = $messageHandlerBuilder->getInputMessageChannelName();
            $channelBuilder = $this->channelBuilders[$channelName] ?? null;
            if (! $channelBuilder instanceof SimpleMessageChannelBuilder || ! $channelBuilder->isDirect()) {
                continue;
            }

            if (isset($subscribedHandlers[$channelName])) {
                throw WrongHandlerAmountException::forDirectChannelSharedBy($channelName, (string) $subscribedHandlers[$channelName], (string) $messageHandlerBuilder);
            }

            $subscribedHandlers[$channelName] = $messageHandlerBuilder;
        }
    }

    /**
     * @return void
     */
    private function configureDefaultMessageChannels(): void
    {
        foreach ($this->messageHandlerBuilders as $messageHandlerBuilder) {
            if (! array_key_exists($messageHandlerBuilder->getInputMessageChannelName(), $this->channelBuilders)) {
                if (array_key_exists($messageHandlerBuilder->getInputMessageChannelName(), $this->defaultChannelBuilders)) {
                    $this->channelBuilders[$messageHandlerBuilder->getInputMessageChannelName()] = $this->defaultChannelBuilders[$messageHandlerBuilder->getInputMessageChannelName()];
                } else {
                    $this->channelBuilders[$messageHandlerBuilder->getInputMessageChannelName()] = SimpleMessageChannelBuilder::createDirectMessageChannel($messageHandlerBuilder->getInputMessageChannelName());
                    $this->registeringModules[self::CHANNEL . ':' . $messageHandlerBuilder->getInputMessageChannelName()] ??= $this->getRegisteringModule(self::HANDLER, (string) $messageHandlerBuilder->getEndpointId());
                }
            }
        }

        foreach ($this->defaultChannelBuilders as $name => $defaultChannelBuilder) {
            if (! array_key_exists($name, $this->channelBuilders)) {
                $this->channelBuilders[$name] = $defaultChannelBuilder;
            }
        }
    }

    private function hasMessageHandlerWithName(PollingMetadata $pollingMetadata): bool
    {
        foreach ($this->messageHandlerBuilders as $messageHandlerBuilder) {
            if ($messageHandlerBuilder->getEndpointId() == $pollingMetadata->getEndpointId()) {
                return true;
            }
        }

        return false;
    }

    private function hasChannelAdapterWithName(PollingMetadata $pollingMetadata): bool
    {
        foreach ($this->channelAdapters as $channelAdapter) {
            if ($channelAdapter->getEndpointId() == $pollingMetadata->getEndpointId()) {
                return true;
            }
        }

        return false;
    }

    public static function prepareWithDefaultsForTesting(
        array $extensionObjects = [],
        ?BootstrapConfiguration $bootstrapConfiguration = null
    ): Configuration {
        return self::prepare(
            __DIR__ .'/../../../',
            InMemoryConfigurationVariableService::createEmpty(),
            $bootstrapConfiguration ?? BootstrapConfiguration::createWithDefaults()->withEnabledModulePackageNames([]),
            $extensionObjects,
            true,
        );
    }

    public static function prepare(
        string $rootPathToSearchConfigurationFor,
        ConfigurationVariableService $configurationVariableService,
        BootstrapConfiguration $bootstrapConfiguration,
        array $userLandClassesToRegister = [],
        bool $enableTestPackage = false,
    ): Configuration {
        $bootstrapConfiguration = self::addCorePackage($bootstrapConfiguration, $enableTestPackage);

        return self::prepareWithAnnotationFinder(
            AnnotationFinderFactory::createForAttributes(
                realpath($rootPathToSearchConfigurationFor),
                $bootstrapConfiguration->namespaces,
                $bootstrapConfiguration->environment,
                $bootstrapConfiguration->loadCatalog,
                self::getModuleClassesFor($bootstrapConfiguration),
                $userLandClassesToRegister,
                $enableTestPackage
            ),
            $configurationVariableService,
            $bootstrapConfiguration,
            $enableTestPackage,
        );
    }

    public static function prepareWithAnnotationFinder(
        AnnotationFinder $annotationFinder,
        ConfigurationVariableService $configurationVariableService,
        BootstrapConfiguration $bootstrapConfiguration,
        bool $enableTestPackage = false,
    ): Configuration {
        $bootstrapConfiguration = self::addCorePackage($bootstrapConfiguration, $enableTestPackage);

        $preparationInterfaceRegistry = InterfaceToCallRegistry::createWith($annotationFinder);
        return self::prepareWithModuleRetrievingService(
            new AnnotationModuleRetrievingService(
                $annotationFinder,
                $preparationInterfaceRegistry,
                $configurationVariableService
            ),
            $preparationInterfaceRegistry,
            $bootstrapConfiguration,
        );
    }

    public static function prepareWithModuleRetrievingService(
        ModuleRetrievingService $moduleConfigurationRetrievingService,
        InterfaceToCallRegistry $preparationInterfaceRegistry,
        BootstrapConfiguration $bootstrapConfiguration,
    ): MessagingSystemConfiguration {
        return new self(
            $moduleConfigurationRetrievingService,
            $moduleConfigurationRetrievingService->findAllExtensionObjects(),
            $preparationInterfaceRegistry,
            $bootstrapConfiguration,
        );
    }

    public function registerOnBehalfOf(string $moduleClass): void
    {
        $this->registeringModule = $moduleClass;
    }

    public function getRegisteringModule(string $kind, string $name): string
    {
        return $this->registeringModules[$kind . ':' . $name] ?? self::REGISTERED_OUTSIDE_A_MODULE;
    }

    private function registeredNow(string $kind, string $name): void
    {
        $this->registeringModules[$kind . ':' . $name] ??= $this->registeringModule;
    }

    public function requireConsumer(string $endpointId): Configuration
    {
        $this->requiredConsumerEndpointIds[] = $endpointId;

        return $this;
    }

    public function requireReference(string $referenceId, string $errorMessage): Configuration
    {
        $this->requiredReferences[$referenceId] = $errorMessage;

        return $this;
    }

    public function withExternalContainer(?ContainerInterface $externalContainer): Configuration
    {
        $this->externalContainer = $externalContainer;

        return $this;
    }

    public function getExternalContainer(): ?ContainerInterface
    {
        return $this->externalContainer;
    }

    /**
     * @param PollingMetadata $pollingMetadata
     *
     * @return Configuration
     */
    public function registerPollingMetadata(PollingMetadata $pollingMetadata): Configuration
    {
        $this->pollingMetadata[$pollingMetadata->getEndpointId()] = $pollingMetadata;

        return $this;
    }

    public function registerBeforeSendInterceptor(MethodInterceptorBuilder $methodInterceptor): Configuration
    {
        $this->beforeSendInterceptors[] = $methodInterceptor;
        $this->registeredNow(self::INTERCEPTOR, (string) spl_object_id($methodInterceptor));

        return $this;
    }

    /**
     * @param array<MethodInterceptorBuilder|AroundInterceptorBuilder> $methodInterceptors
     *
     * @return array
     */
    private function orderMethodInterceptors(array $methodInterceptors): array
    {
        usort(
            $methodInterceptors,
            function (MethodInterceptorBuilder|AroundInterceptorBuilder $methodInterceptor, MethodInterceptorBuilder|AroundInterceptorBuilder $toCompare) {
                if ($methodInterceptor->getPrecedence() === $toCompare->getPrecedence()) {
                    return 0;
                }

                if ($methodInterceptor->getPrecedence() > $toCompare->getPrecedence()) {
                    return 1;
                }

                return -1;
            }
        );

        return $methodInterceptors;
    }

    public function registerBeforeMethodInterceptor(MethodInterceptorBuilder $methodInterceptor): Configuration
    {
        $this->beforeCallMethodInterceptors[] = $methodInterceptor;
        $this->registeredNow(self::INTERCEPTOR, (string) spl_object_id($methodInterceptor));

        return $this;
    }

    public function registerAfterMethodInterceptor(MethodInterceptorBuilder $methodInterceptor): Configuration
    {
        $this->afterCallMethodInterceptors[] = $methodInterceptor;
        $this->registeredNow(self::INTERCEPTOR, (string) spl_object_id($methodInterceptor));

        return $this;
    }

    /**
     * @param AroundInterceptorBuilder $aroundInterceptorReference
     *
     * @return Configuration
     */
    public function registerAroundMethodInterceptor(AroundInterceptorBuilder $aroundInterceptorReference): Configuration
    {
        $this->aroundMethodInterceptors[] = $aroundInterceptorReference;
        $this->registeredNow(self::INTERCEPTOR, (string) spl_object_id($aroundInterceptorReference));

        return $this;
    }

    /**
     * @inheritDoc
     */
    public function registerBatchForwardingSourceChannel(string $channelName): Configuration
    {
        Assert::isTrue(! isset($this->batchForwardingSourceChannels[$channelName]), "Batch forwarding for Message Channel `{$channelName}` is already registered.");
        $this->batchForwardingSourceChannels[$channelName] = true;

        return $this;
    }

    public function registerHandlerHandlingOneMessageAtATime(string $consumerEndpointId, string $reason, string $wayToHandleMoreAtOnce): Configuration
    {
        $this->handlersHandlingOneMessageAtATime[$consumerEndpointId][] = ['reason' => $reason, 'wayToHandleMoreAtOnce' => $wayToHandleMoreAtOnce];

        return $this;
    }

    public function registerAsynchronousExecutionAttribute(string $handlerEndpointId, AsynchronousEndpointAttribute $attribute): Configuration
    {
        $this->asynchronousExecutionAttributes[$handlerEndpointId][] = $attribute;

        return $this;
    }

    public function registerAsynchronousEndpoint(array|string $asynchronousChannelNames, string $targetEndpointId): Configuration
    {
        $this->asynchronousEndpoints[$targetEndpointId] = is_string($asynchronousChannelNames) ? [$asynchronousChannelNames] : $asynchronousChannelNames;
        $this->registeredNow(self::ASYNCHRONOUS_ENDPOINT, $targetEndpointId);

        return $this;
    }

    /**
     * @param MessageHandlerBuilder $messageHandlerBuilder
     *
     * @return Configuration
     * @throws ConfigurationException
     * @throws Exception
     * @throws MessagingException
     */
    public function registerMessageHandler(MessageHandlerBuilder $messageHandlerBuilder): Configuration
    {
        Assert::notNullAndEmpty($messageHandlerBuilder->getInputMessageChannelName(), "Lack information about input message channel for {$messageHandlerBuilder}");
        if (is_null($messageHandlerBuilder->getEndpointId()) || $messageHandlerBuilder->getEndpointId() === '') {
            $messageHandlerBuilder->withEndpointId(Uuid::v7()->toRfc4122());
        }
        if (array_key_exists($messageHandlerBuilder->getEndpointId(), $this->messageHandlerBuilders)) {
            throw ConfigurationException::create("Trying to register endpoints with same id {$messageHandlerBuilder->getEndpointId()}. {$messageHandlerBuilder} and {$this->messageHandlerBuilders[$messageHandlerBuilder->getEndpointId()]}");
        }
        if ($messageHandlerBuilder->getInputMessageChannelName() === $messageHandlerBuilder->getEndpointId()) {
            throw ConfigurationException::create("Can't register message handler {$messageHandlerBuilder} with same endpointId as inputChannelName.");
        }

        $this->messageHandlerBuilders[$messageHandlerBuilder->getEndpointId()] = $messageHandlerBuilder;
        $this->registeredNow(self::HANDLER, $messageHandlerBuilder->getEndpointId());

        return $this;
    }

    /**
     * @throws MessagingException
     */
    private function verifyEndpointAndChannelNameUniqueness(): void
    {
        foreach ($this->messageHandlerBuilders as $messageHandlerBuilder) {
            foreach ($this->channelBuilders as $channelBuilder) {
                if ($messageHandlerBuilder->getEndpointId() === $channelBuilder->getMessageChannelName()) {
                    throw ConfigurationException::create("Endpoint id should not be the same as existing channel name. Got {$messageHandlerBuilder} which use endpoint id same as existing channel name {$channelBuilder->getMessageChannelName()}");
                }
            }
            foreach ($this->defaultChannelBuilders as $channelBuilder) {
                if ($messageHandlerBuilder->getEndpointId() === $channelBuilder->getMessageChannelName()) {
                    throw ConfigurationException::create("Endpoint id should not be the same as existing channel name. Got {$messageHandlerBuilder} which use endpoint id same as existing channel name {$channelBuilder->getMessageChannelName()}");
                }
            }
        }
    }

    /**
     * @param MessageChannelBuilder $messageChannelBuilder
     *
     * @return Configuration
     * @throws ConfigurationException
     * @throws MessagingException
     */
    public function registerMessageChannel(MessageChannelBuilder $messageChannelBuilder): Configuration
    {
        Assert::notNullAndEmpty($messageChannelBuilder->getMessageChannelName(), "Message channel name can't be empty");
        if (array_key_exists($messageChannelBuilder->getMessageChannelName(), $this->channelBuilders)) {
            throw ConfigurationException::create("Trying to register message channel with name `{$messageChannelBuilder->getMessageChannelName()}` twice.");
        }

        $this->channelBuilders[$messageChannelBuilder->getMessageChannelName()] = $messageChannelBuilder;
        $this->registeredNow(self::CHANNEL, $messageChannelBuilder->getMessageChannelName());

        return $this;
    }

    /**
     * @inheritDoc
     */
    public function registerDefaultChannelFor(MessageChannelBuilder $messageChannelBuilder): Configuration
    {
        $this->defaultChannelBuilders[$messageChannelBuilder->getMessageChannelName()] = $messageChannelBuilder;
        $this->registeredNow(self::CHANNEL, $messageChannelBuilder->getMessageChannelName());

        return $this;
    }

    /**
     * @inheritDoc
     */
    public function registerConsumer(ChannelAdapterConsumerBuilder $consumerBuilder): Configuration
    {
        if (array_key_exists($consumerBuilder->getEndpointId(), $this->channelAdapters)) {
            throw ConfigurationException::create("Trying to register consumers under same endpoint id {$consumerBuilder->getEndpointId()}. Change the name of one of them.");
        }

        $this->channelAdapters[$consumerBuilder->getEndpointId()] = $consumerBuilder;
        $this->registeredNow(self::CONSUMER, $consumerBuilder->getEndpointId());

        return $this;
    }

    /**
     * @param GatewayProxyBuilder $gatewayBuilder
     *
     * @return Configuration
     */
    public function registerGatewayBuilder(GatewayProxyBuilder $gatewayBuilder): Configuration
    {
        foreach ($this->gatewayBuilders as $registeredGatewayBuilder) {
            if (
                $registeredGatewayBuilder->getReferenceName() === $gatewayBuilder->getReferenceName()
                && $registeredGatewayBuilder->getRelatedMethodName() === $gatewayBuilder->getRelatedMethodName()
            ) {
                throw ConfigurationException::create(sprintf('Registering Gateway for the same class and method twice: %s::%s', $gatewayBuilder->getReferenceName(), $gatewayBuilder->getRelatedMethodName()));
            }
        }

        $this->gatewayBuilders[] = $gatewayBuilder;
        $this->registeredNow(self::GATEWAY, $gatewayBuilder->getInterfaceName() . '::' . $gatewayBuilder->getRelatedMethodName());

        return $this;
    }

    /**
     * @inheritDoc
     */
    public function registerConsumerFactory(MessageHandlerConsumerBuilder $consumerFactory): Configuration
    {
        $this->consumerFactories[] = $consumerFactory;

        return $this;
    }

    /**
     * @inheritDoc
     */
    public function getRegisteredGateways(): array
    {
        return $this->gatewayBuilders;
    }

    /**
     * @inheritDoc
     */
    public function registerConverter(CompilableBuilder $converterBuilder): Configuration
    {
        $this->converterBuilders[] = $converterBuilder;

        return $this;
    }

    public function registerConversionServiceDecorator(Definition $conversionServiceDecoratorBuilder): Configuration
    {
        $this->conversionServiceDecoratorBuilder = $conversionServiceDecoratorBuilder;

        return $this;
    }

    public function registerServiceDefinition(string|Reference $id, Definition|Reference|array $definition = []): Configuration
    {
        if (! isset($this->serviceDefinitions[(string) $id])) {
            if (is_array($definition)) {
                $definition = new Definition((string) $id, $definition);
            }
            $this->serviceDefinitions[(string) $id] = $definition;
            $this->registeredNow(self::SERVICE, (string) $id);
        }
        return $this;
    }

    public function isRunningForEnterpriseLicence(): bool
    {
        return $this->isRunningForEnterpriseLicence;
    }

    public function isRunningForTest(): bool
    {
        return $this->isRunningForTest;
    }

    public function addCompilerPass(CompilerPass $compilerPass): self
    {
        $this->compilerPasses[] = $compilerPass;

        return $this;
    }

    /**
     * @inheritDoc
     */
    public function process(ContainerBuilder $builder): void
    {
        $this->moduleConfigurationCompilerPass->process($builder);
        $this->prepareAndOptimizeConfiguration($this->interfaceToCallRegistry);

        $messagingBuilder = new MessagingContainerBuilder(
            $builder,
            $this->interfaceToCallRegistry,
            $this->applicationConfiguration,
            $this->bootstrapConfiguration,
            $this->pollingMetadata,
            $this->beforeCallMethodInterceptors,
            $this->aroundMethodInterceptors,
            $this->afterCallMethodInterceptors,
        );

        foreach ($this->gatewayBuilders as $gatewayBuilder) {
            if (! isset($this->channelBuilders[$gatewayBuilder->getRequestChannelName()])) {
                throw ConfigurationException::create("Gateway {$gatewayBuilder->getInterfaceName()}:{$gatewayBuilder->getRelatedMethodName()} has not existing request channel {$gatewayBuilder->getRequestChannelName()}. Have you forgot to declare some Message Handler for it?");
            }
        }
        foreach ($this->messageHandlerBuilders as $messageHandlerBuilder) {
            if ($messageHandlerBuilder instanceof MessageHandlerBuilderWithOutputChannel) {
                if (! $this->isChannelDefinedFor($messageHandlerBuilder)) {
                    throw ConfigurationException::create("Message handler {$messageHandlerBuilder} has not existing output channel {$messageHandlerBuilder->getInputMessageChannelName()}. Have you forgot to declare some Message Handler for it?");
                }
            }
        }

        $this->registerServiceDefinition(PartCompletion::class, new Definition(NullPartCompletion::class));

        foreach ($this->serviceDefinitions as $id => $definition) {
            $messagingBuilder->register($id, $definition);
        }

        $loggingService = (new Definition(LoggingService::class))
            ->addMethodCall('registerLogger', [new Reference('logger', ContainerImplementation::NULL_ON_INVALID_REFERENCE)]);
        foreach ($this->applicationConfiguration->headersInLogContext as $headerName) {
            $loggingService->addMethodCall('includeHeaderInLogContext', [$headerName]);
        }
        $messagingBuilder->register(LoggingGateway::class, $loggingService);

        $converters = [];
        foreach ($this->converterBuilders as $converterBuilder) {
            $converters[] = $converterBuilder->compile($messagingBuilder);
        }

        $messagingBuilder->register(ConversionService::REFERENCE_NAME, $conversionService = new Definition(AutoCollectionConversionService::class, ['converters' => $converters]));
        if ($this->conversionServiceDecoratorBuilder !== null) {
            $this->conversionServiceDecoratorBuilder->addMethodCall('decorate', [$conversionService]);

            $messagingBuilder->replace(ConversionService::REFERENCE_NAME, $this->conversionServiceDecoratorBuilder);
        }


        $channelInterceptorsByImportance = $this->channelInterceptorBuilders;
        $channelInterceptorsByChannelName = [];
        foreach ($channelInterceptorsByImportance as $channelInterceptors) {
            /** @var ChannelInterceptorBuilder $channelInterceptor */
            foreach ($channelInterceptors as $channelInterceptor) {
                $channelInterceptorsByChannelName[$channelInterceptor->relatedChannelName()][] = $channelInterceptor;
            }
        }

        foreach ($this->channelBuilders as $channelsBuilder) {
            $channelReference = new ChannelReference($channelsBuilder->getMessageChannelName());
            $channelDefinition = $channelsBuilder->compile($messagingBuilder);
            $interceptorsForChannel = [];
            foreach ($channelInterceptorsByChannelName as $channelName => $interceptors) {
                $regexChannel = str_replace('*', '.*', $channelName);
                $regexChannel = str_replace('\\', '\\\\', $regexChannel);
                if (preg_match("#^{$regexChannel}$#", $channelsBuilder->getMessageChannelName())) {
                    foreach ($interceptors as $interceptor) {
                        $interceptorsForChannel[] = $interceptor->compile($messagingBuilder);
                    }
                }
            }
            if ($interceptorsForChannel) {
                $isPollable = is_a($channelDefinition->getClassName(), PollableChannel::class, true);
                $channelDefinition = new Definition($isPollable ? PollableChannelInterceptorAdapter::class : EventDrivenChannelInterceptorAdapter::class, [
                    $channelDefinition,
                    $interceptorsForChannel,
                ]);
            }
            $messagingBuilder->register($channelReference, $channelDefinition);
        }

        foreach ($this->moduleReferenceSearchService->getAllRegisteredReferences() as $id => $object) {
            if (! $object instanceof CompilableBuilder) {
                throw ConfigurationException::create("Reference {$id} is not compilable");
            }
            $messagingBuilder->register($id, $object->compile($messagingBuilder));
        }

        foreach ($this->channelAdapters as $channelAdapter) {
            $channelAdapter->registerConsumer($messagingBuilder);
        }

        foreach ($this->getMessageHandlersBasedOnPriority() as $messageHandlerBuilder) {
            $inputChannelBuilder = $this->channelBuilders[$messageHandlerBuilder->getInputMessageChannelName()] ?? throw ConfigurationException::create("Missing channel with name {$messageHandlerBuilder->getInputMessageChannelName()} for {$messageHandlerBuilder}");
            foreach ($this->consumerFactories as $consumerFactory) {
                if ($consumerFactory->isSupporting($messageHandlerBuilder, $inputChannelBuilder)) {
                    $consumerFactory->registerConsumer(
                        $messagingBuilder,
                        $messageHandlerBuilder,
                        match (true) {
                            $inputChannelBuilder instanceof DynamicMessageChannelBuilder => StreamsReceivedByDynamicChannel::of($inputChannelBuilder, $this->channelBuilders),
                            $inputChannelBuilder instanceof StreamPartitionedBetweenConsumers => [],
                            $inputChannelBuilder->isStreamingChannel() => [$inputChannelBuilder->getMessageChannelName()],
                            default => [],
                        },
                        [
                            ...($this->handlersHandlingOneMessageAtATime[$messageHandlerBuilder->getEndpointId()] ?? []),
                            ...match (true) {
                                $inputChannelBuilder instanceof DynamicMessageChannelBuilder => StreamsReceivedByDynamicChannel::consumedOneMessageAtATime($inputChannelBuilder, $this->channelBuilders),
                                $inputChannelBuilder instanceof ChannelConsumedOneMessageAtATime => [$inputChannelBuilder->whyItsConsumerHandlesOneMessageAtATime()],
                                default => [],
                            },
                        ],
                        waitsWhenIdle: ! $inputChannelBuilder instanceof DynamicMessageChannelBuilder,
                    );
                    break;
                }
            }
        }
        $gatewayList = [];
        foreach ($this->gatewayBuilders as $gatewayBuilder) {
            $gatewayBuilder->registerProxy($messagingBuilder);
            $gatewayList[$gatewayBuilder->getReferenceName()] = $gatewayBuilder->getInterfaceName();
        }
        $gatewayListReferences = [];
        foreach ($gatewayList as $referenceName => $interfaceName) {
            $gatewayListReferences[] = new Definition(GatewayProxyReference::class, [$referenceName, $interfaceName]);
        }

        foreach ($this->consoleCommands as $consoleCommandConfiguration) {
            $builder->register("console.{$consoleCommandConfiguration->getName()}", new Definition(ConsoleCommandRunner::class, [
                Reference::to(MessagingEntrypointService::class),
                $consoleCommandConfiguration,
            ]));
        }

        $messagingBuilder->register(ConfiguredMessagingSystem::class, new Definition(MessagingSystemContainer::class, [new Reference(ContainerInterface::class), $messagingBuilder->getPollingEndpoints(), $gatewayListReferences, array_values($this->consoleCommands)]));
        (new RegisterSingletonMessagingServices($this->bootstrapConfiguration))->process($builder);
        foreach ($this->compilerPasses as $compilerPass) {
            $compilerPass->process($builder);
        }
        (new Container\Compiler\VerifyEnterpriseLicenceForFetchedAggregates($this->isRunningForEnterpriseLicence))->process($builder);
        (new Container\Compiler\VerifyEnterpriseLicenceForClosureExpressions($this->isRunningForEnterpriseLicence))->process($builder);

        (new Container\Compiler\ValidateRequiredReferencesPass(
            $this->requiredReferences,
            $this->bootstrapConfiguration->isModulePackageEnabled(ModulePackageList::TEST_PACKAGE),
            $this->externalContainer
        ))->process($builder);
    }

    /**
     * @return array<string, string>
     */
    public function getRequiredReferencesForValidation(): array
    {
        if ($this->bootstrapConfiguration->isModulePackageEnabled(ModulePackageList::TEST_PACKAGE)) {
            return [];
        }

        return $this->requiredReferences;
    }

    public static function prepareCacheDirectory(ServiceCacheConfiguration $serviceCacheConfiguration): void
    {
        if (! $serviceCacheConfiguration->shouldUseCache()) {
            return;
        }

        AtomicFile::createDirectory($serviceCacheConfiguration->getPath());
    }

    public function getRegisteredConsoleCommands(): array
    {
        return $this->consoleCommands;
    }

    public function getRegisteredMessageHandlers(): array
    {
        return $this->messageHandlerBuilders;
    }

    public function getRegisteredMessageChannels(): array
    {
        return $this->channelBuilders;
    }

    public function getRegisteredConsumers(): array
    {
        return $this->channelAdapters;
    }

    public function getRegisteredMessageHandlersInConsumerOrder(): array
    {
        return $this->getMessageHandlersBasedOnPriority();
    }

    public function getRegisteredServiceDefinitions(): array
    {
        return $this->serviceDefinitions;
    }

    public function getRegisteredMethodInterceptors(): array
    {
        return ['before' => $this->beforeCallMethodInterceptors, 'around' => $this->aroundMethodInterceptors, 'after' => $this->afterCallMethodInterceptors];
    }

    public function registerConsoleCommand(ConsoleCommandConfiguration $consoleCommandConfiguration): Configuration
    {
        $this->consoleCommands[] = $consoleCommandConfiguration;
        $this->registeredNow(self::CONSOLE_COMMAND, $consoleCommandConfiguration->getName());

        return $this;
    }

    private function markConsoleCommandHandlers(InterfaceToCallRegistry $interfaceToCallRegistry): void
    {
        $commandNameByChannel = [];
        foreach ($this->consoleCommands as $consoleCommand) {
            if ($consoleCommand->isInterceptedAsConsoleCommand()) {
                $commandNameByChannel[$consoleCommand->getChannelName()] = $consoleCommand->getName();
            }
        }
        foreach ($this->messageHandlerBuilders as $key => $messageHandlerBuilder) {
            $commandName = $commandNameByChannel[$messageHandlerBuilder->getInputMessageChannelName()] ?? null;
            if ($commandName === null || ! $messageHandlerBuilder instanceof InterceptedEndpoint || $this->alreadyRunsAsConsoleCommand($messageHandlerBuilder, $interfaceToCallRegistry)) {
                continue;
            }
            $this->messageHandlerBuilders[$key] = $messageHandlerBuilder->withEndpointAnnotations([...$messageHandlerBuilder->getEndpointAnnotations(), new AttributeDefinition(ConsoleCommand::class, [$commandName])]);
        }
    }

    private function alreadyRunsAsConsoleCommand(InterceptedEndpoint $messageHandlerBuilder, InterfaceToCallRegistry $interfaceToCallRegistry): bool
    {
        foreach ($messageHandlerBuilder->getEndpointAnnotations() as $endpointAnnotation) {
            if ($endpointAnnotation->getClassName() === ConsoleCommand::class) {
                return true;
            }
        }

        return $messageHandlerBuilder->getInterceptedInterface($interfaceToCallRegistry)->hasMethodAnnotation(ConsoleCommand::class);
    }

    /**
     * @return MessageHandlerBuilder[]
     */
    private function getMessageHandlersBasedOnPriority(): array
    {
        $messageHandlerBuildersAccordinglyToPriority = [];
        $projectionHandlers = [];
        $aggregateHandlers = [];
        $otherHandlers = [];
        foreach ($this->messageHandlerBuilders as $messageHandlerBuilder) {
            $priority = PriorityBasedOnType::default();
            if ($messageHandlerBuilder instanceof MessageHandlerBuilderWithOutputChannel) {
                $interfaceToCall = $messageHandlerBuilder->getInterceptedInterface($this->interfaceToCallRegistry);
                if ($interfaceToCall->hasAnnotation(PriorityBasedOnType::class)) {
                    $priority = $interfaceToCall->getAnnotationsByImportanceOrder(PriorityBasedOnType::class)[0];
                }
            }
            if ($messageHandlerBuilder instanceof InterceptedEndpoint) {
                foreach ($messageHandlerBuilder->getEndpointAnnotations() as $endpointAnnotation) {
                    $endpointAnnotation = $endpointAnnotation->instance();
                    if ($endpointAnnotation instanceof PriorityBasedOnType) {
                        $priority = $endpointAnnotation;
                    }
                }
            }

            if ($priority->hasPriority(PriorityBasedOnType::PROJECTION_TYPE)) {
                $projectionHandlers[$priority->getNumber()][] = $messageHandlerBuilder;
            } elseif ($priority->hasPriority(PriorityBasedOnType::AGGREGATE_TYPE)) {
                $aggregateHandlers[$priority->getNumber()][] = $messageHandlerBuilder;
            } else {
                $otherHandlers[$priority->getNumber()][] = $messageHandlerBuilder;
            }
        }

        $minimumPriority = min(array_merge(array_keys($projectionHandlers), array_keys($aggregateHandlers), array_keys($otherHandlers), [1]));
        $maximumPriority = max(array_merge(array_keys($projectionHandlers), array_keys($aggregateHandlers), array_keys($otherHandlers), [1]));

        for ($priority = $maximumPriority; $priority >= $minimumPriority; $priority--) {
            if (isset($projectionHandlers[$priority])) {
                foreach ($projectionHandlers[$priority] as $messageHandlerBuilder) {
                    $messageHandlerBuildersAccordinglyToPriority[] = $messageHandlerBuilder;
                }
            }
            if (isset($aggregateHandlers[$priority])) {
                foreach ($aggregateHandlers[$priority] as $messageHandlerBuilder) {
                    $messageHandlerBuildersAccordinglyToPriority[] = $messageHandlerBuilder;
                }
            }
            if (isset($otherHandlers[$priority])) {
                foreach ($otherHandlers[$priority] as $messageHandlerBuilder) {
                    $messageHandlerBuildersAccordinglyToPriority[] = $messageHandlerBuilder;
                }
            }
        }

        return $messageHandlerBuildersAccordinglyToPriority;
    }

    public function isChannelDefinedFor(MessageHandlerBuilderWithOutputChannel|MessageHandlerBuilder $messageHandlerBuilder): bool
    {
        if (! $messageHandlerBuilder->getOutputMessageChannelName()) {
            return true;
        }

        if (isset($this->channelBuilders[$messageHandlerBuilder->getOutputMessageChannelName()])) {
            return true;
        }

        foreach ($this->messageHandlerBuilders as $comparableHandler) {
            if (
                $comparableHandler->getInputMessageChannelName() === $messageHandlerBuilder->getOutputMessageChannelName()
                && $comparableHandler->getEndpointId() !== $messageHandlerBuilder->getEndpointId()
            ) {
                return true;
            }
        }

        return false;
    }

    public function isPollableChannel(string $channelName): bool
    {
        return $this->channelBuilders[$channelName]?->isPollable();
    }
}
