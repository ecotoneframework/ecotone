<?php

namespace Ecotone\Messaging\Config\Annotation\ModuleConfiguration;

use Ecotone\AnnotationFinder\AnnotationFinder;
use Ecotone\Api\Attribute\ModuleAnnotation;
use Ecotone\Api\Attribute\OnConsumerStop;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Messaging\Channel\ChannelInterceptorBuilder;
use Ecotone\Messaging\Channel\PollableChannel\Serialization\OutboundMessageConverter;
use Ecotone\Messaging\Config\Annotation\AnnotationModule;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\MessagingCommands\MessagingCommandsModule;
use Ecotone\Messaging\Config\Configuration;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Config\LicenceDecider;
use Ecotone\Messaging\Config\ModuleReferenceSearchService;
use Ecotone\Messaging\Conversion\ConversionService;
use Ecotone\Messaging\Conversion\EnumToScalar\EnumToScalarConverter;
use Ecotone\Messaging\Conversion\ObjectToSerialized\SerializingConverter;
use Ecotone\Messaging\Conversion\ScalarToEnum\ScalarToEnumConverter;
use Ecotone\Messaging\Conversion\SerializedToObject\DeserializingConverter;
use Ecotone\Messaging\Conversion\StringToUuid\StringToUuidConverter;
use Ecotone\Messaging\Conversion\UuidToString\UuidToStringConverter;
use Ecotone\Messaging\Endpoint\ChannelAdapterConsumerBuilder;
use Ecotone\Messaging\Endpoint\EventDriven\EventDrivenConsumerBuilder;
use Ecotone\Messaging\Endpoint\Interceptor\PcntlTerminationListener;
use Ecotone\Messaging\Endpoint\Interceptor\TerminationListener;
use Ecotone\Messaging\Endpoint\PollingConsumer\ConsumerCoroutines;
use Ecotone\Messaging\Endpoint\PollingConsumer\EnterpriseConsumerCoroutines;
use Ecotone\Messaging\Endpoint\PollingConsumer\OpenCoreConsumerCoroutines;
use Ecotone\Messaging\Endpoint\PollingConsumer\PollingConsumerBuilder;
use Ecotone\Messaging\Gateway\ConsoleCommandRunner;
use Ecotone\Messaging\Gateway\MessagingEntrypointService;
use Ecotone\Messaging\Handler\ChannelResolver;
use Ecotone\Messaging\Handler\Gateway\ErrorChannelService;
use Ecotone\Messaging\Handler\Gateway\GatewayProxyBuilder;
use Ecotone\Messaging\Handler\Gateway\ParameterToMessageConverter\GatewayHeaderBuilder;
use Ecotone\Messaging\Handler\Gateway\ParameterToMessageConverter\GatewayPayloadBuilder;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;
use Ecotone\Messaging\Handler\Logger\LoggingGateway;
use Ecotone\Messaging\Handler\MessageHandlerBuilder;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\Converter\PollingMetadataConverter;
use Ecotone\Messaging\Handler\Recoverability\ReplayChannels;
use Ecotone\Messaging\Handler\Router\HeaderRouter;
use Ecotone\Messaging\Handler\Router\RouterBuilder;
use Ecotone\Messaging\MessageConverter\DefaultHeaderMapper;
use Ecotone\Messaging\NullableMessageChannel;
use Ecotone\Modelling\MessageHandling\MetadataPropagator\MessageHeadersPropagatorInterceptor;
use Ramsey\Uuid\UuidInterface;

#[ModuleAnnotation]
/**
 * licence Apache-2.0
 */
final class BasicMessagingModule extends NoExternalConfigurationModule implements AnnotationModule
{
    /**
     * @inheritDoc
     */
    public static function create(AnnotationFinder $annotationRegistrationService, InterfaceToCallRegistry $interfaceToCallRegistry): static
    {
        return new self();
    }

    /**
     * @inheritDoc
     */
    public function prepare(Configuration $messagingConfiguration, array $extensionObjects, ModuleReferenceSearchService $moduleReferenceSearchService, InterfaceToCallRegistry $interfaceToCallRegistry): void
    {
        $serviceConfiguration = ExtensionObjectResolver::resolveUnique(ServiceConfiguration::class, $extensionObjects, ServiceConfiguration::createWithDefaults());

        foreach ($extensionObjects as $extensionObject) {
            if ($extensionObject instanceof ChannelInterceptorBuilder) {
                $messagingConfiguration->registerChannelInterceptor($extensionObject);
            } elseif ($extensionObject instanceof MessageHandlerBuilder) {
                $messagingConfiguration->registerMessageHandler($extensionObject);
            } elseif ($extensionObject instanceof MessageChannelBuilder) {
                $messagingConfiguration->registerMessageChannel($extensionObject);
            } elseif ($extensionObject instanceof GatewayProxyBuilder) {
                $messagingConfiguration->registerGatewayBuilder($extensionObject);
            } elseif ($extensionObject instanceof ChannelAdapterConsumerBuilder) {
                $messagingConfiguration->registerConsumer($extensionObject);
            } elseif ($extensionObject instanceof PollingMetadata) {
                $messagingConfiguration->registerPollingMetadata($extensionObject);
            }
        }

        $messagingConfiguration->registerConsumerFactory(new EventDrivenConsumerBuilder());
        $messagingConfiguration->registerConsumerFactory(new PollingConsumerBuilder());

        $messagingConfiguration->registerMessageChannel(SimpleMessageChannelBuilder::createPublishSubscribeChannel(MessageHeaders::ERROR_CHANNEL));
        $messagingConfiguration->registerMessageChannel(SimpleMessageChannelBuilder::createPublishSubscribeChannel(OnConsumerStop::CONSUMER_STOP_CHANNEL_NAME));
        $messagingConfiguration->registerMessageChannel(SimpleMessageChannelBuilder::create(NullableMessageChannel::CHANNEL_NAME, NullableMessageChannel::create()));
        if (interface_exists(UuidInterface::class)) {
            $messagingConfiguration->registerConverter(new Definition(UuidToStringConverter::class));
            $messagingConfiguration->registerConverter(new Definition(StringToUuidConverter::class));
        }
        $messagingConfiguration->registerConverter(new Definition(SerializingConverter::class));
        $messagingConfiguration->registerConverter(new Definition(DeserializingConverter::class));
        $messagingConfiguration->registerConverter(new Definition(EnumToScalarConverter::class));
        $messagingConfiguration->registerConverter(new Definition(ScalarToEnumConverter::class));

        $messagingConfiguration
            ->registerMessageHandler(
                RouterBuilder::create(
                    new Definition(HeaderRouter::class, [MessagingEntrypointService::ENTRYPOINT]),
                    $interfaceToCallRegistry->getFor(HeaderRouter::class, 'route')
                )
                ->withInputChannelName(MessagingEntrypointService::ENTRYPOINT)
            );

        $messagingConfiguration->registerGatewayBuilder(
            GatewayProxyBuilder::create(
                ConsoleCommandRunner::class,
                ConsoleCommandRunner::class,
                'execute',
                MessagingCommandsModule::ECOTONE_EXECUTE_CONSOLE_COMMAND_EXECUTOR
            )->withParameterConverters([
                GatewayHeaderBuilder::create('commandName', MessagingCommandsModule::ECOTONE_CONSOLE_COMMAND_NAME),
                GatewayPayloadBuilder::create('parameters'),
            ])
        );

        $messagingConfiguration->registerServiceDefinition(
            ErrorChannelService::class,
            Definition::createFor(ErrorChannelService::class, [
                Reference::to(LoggingGateway::class),
                new Definition(OutboundMessageConverter::class, [
                    DefaultHeaderMapper::createAllHeadersMapping()->getDefinition(),
                    Reference::to(MessageBuilder::class),
                    MediaType::parseMediaType($serviceConfiguration->defaultSerializationMediaType),
                ]),
                Reference::to(ConversionService::REFERENCE_NAME),
                Reference::to(MessageHeadersPropagatorInterceptor::class),
                Reference::to(MessageBuilder::class),
            ])
        );

        $messagingConfiguration->registerServiceDefinition(PollingMetadataConverter::class, new Definition(PollingMetadataConverter::class));

        $messagingConfiguration->registerServiceDefinition(
            PcntlTerminationListener::class,
            new Definition(PcntlTerminationListener::class)
        );
        $messagingConfiguration->registerServiceDefinition(TerminationListener::class, new Reference(PcntlTerminationListener::class));

        $messagingConfiguration->registerServiceDefinition(LicenceDecider::class, new Definition(LicenceDecider::class, [$messagingConfiguration->isRunningForEnterpriseLicence()]));
        $messagingConfiguration->registerServiceDefinition(OpenCoreConsumerCoroutines::class, new Definition(OpenCoreConsumerCoroutines::class));
        $messagingConfiguration->registerServiceDefinition(EnterpriseConsumerCoroutines::class, new Definition(EnterpriseConsumerCoroutines::class));
        $messagingConfiguration->registerServiceDefinition(ConsumerCoroutines::class, LicenceDecider::prepareDefinition(className: ConsumerCoroutines::class, openCoreServiceReference: OpenCoreConsumerCoroutines::class, enterpriseServiceReference: EnterpriseConsumerCoroutines::class));

        $messagingConfiguration->registerServiceDefinition(ReplayChannels::class, new Definition(ReplayChannels::class, [ReplayChannels::declaredBy($extensionObjects)]));
        $messagingConfiguration->registerServiceDefinition(
            MessagingEntrypointService::class,
            new Definition(MessagingEntrypointService::class, [
                new Reference(ChannelResolver::class),
                Reference::to(MessageHeadersPropagatorInterceptor::class),
                Reference::to(MessageBuilder::class),
            ])
        );
    }

    /**
     * @inheritDoc
     */
    public function getModulePackageName(): string
    {
        return ModulePackageList::CORE_PACKAGE;
    }
}
