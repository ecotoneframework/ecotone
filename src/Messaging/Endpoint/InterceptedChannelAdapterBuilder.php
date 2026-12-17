<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Endpoint;

use Ecotone\Api\Gateway\EcotoneClockInterface;
use Ecotone\Api\Interceptor\Precedence;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Messaging\Config\Container\CompilableBuilder;
use Ecotone\Messaging\Config\Container\DefinedObject;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\InterfaceToCallReference;
use Ecotone\Messaging\Config\Container\MessagingContainerBuilder;
use Ecotone\Messaging\Config\Container\PollingMetadataReference;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Endpoint\Interceptor\PcntlTerminationListener;
use Ecotone\Messaging\Endpoint\PollingConsumer\AsyncEndpointAnnotationContext;
use Ecotone\Messaging\Endpoint\PollingConsumer\AsyncHandlerAnnotationRegistry;
use Ecotone\Messaging\Endpoint\PollingConsumer\ConsumerCoroutines;
use Ecotone\Messaging\Endpoint\PollingConsumer\InterceptedConsumerRunner;
use Ecotone\Messaging\Endpoint\PollingConsumer\PolledMessageFailureAnswer;
use Ecotone\Messaging\Endpoint\PollingConsumer\PollingConsumerErrorChannelInterceptor;
use Ecotone\Messaging\Gateway\MessagingEntrypointService;
use Ecotone\Messaging\Handler\ChannelResolver;
use Ecotone\Messaging\Handler\ExpressionEvaluationService;
use Ecotone\Messaging\Handler\Gateway\ErrorChannelService;
use Ecotone\Messaging\Handler\Gateway\GatewayProxyBuilder;
use Ecotone\Messaging\Handler\InterfaceToCall;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;
use Ecotone\Messaging\Handler\Logger\LoggingGateway;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\AroundInterceptorBuilder;
use Ecotone\Messaging\Handler\Recoverability\RetryRunner;
use Ecotone\Modelling\MessageHandling\MetadataPropagator\MessageHeadersPropagatorInterceptor;

/**
 * Class InterceptedConsumerBuilder
 * @package Ecotone\Messaging\Endpoint
 * @author Dariusz Gafka <support@simplycodedsoftware.com>
 */
/**
 * licence Apache-2.0
 */
abstract class InterceptedChannelAdapterBuilder implements ChannelAdapterConsumerBuilder, CompilableBuilder
{
    protected ?string $endpointId = null;
    protected InboundChannelAdapterEntrypoint|GatewayProxyBuilder $inboundGateway;

    protected function withContinuesPolling(): bool
    {
        return false;
    }

    protected function drainsAQueue(): bool
    {
        return true;
    }

    /**
     * @return string[]
     */
    protected function streamsConsumed(): array
    {
        return [];
    }

    /**
     * @return list<array{reason: string, wayToHandleMoreAtOnce: string}>
     */
    protected function handlersHandlingOneMessageAtATime(): array
    {
        return [];
    }

    abstract protected function getInterceptedInterface(InterfaceToCallRegistry $interfaceToCallRegistry): InterfaceToCall;

    protected function compileGateway(MessagingContainerBuilder $builder): Definition|Reference|DefinedObject
    {
        $gatewayBuilder = (clone $this->inboundGateway)
            ->addAroundInterceptor($this->getAcknowledgeInterceptorReference($builder))
            ->addAroundInterceptor($this->getErrorInterceptorReference($builder))
        ;

        return $gatewayBuilder
            ->compile($builder);
    }

    public function registerConsumer(MessagingContainerBuilder $builder): void
    {
        $messagePoller = $this->compile($builder);
        $gateway = $this->compileGateway($builder);
        $consumerRunner = new Definition(InterceptedConsumerRunner::class, [
            $gateway,
            $messagePoller,
            new PollingMetadataReference($this->endpointId),
            new Reference(EcotoneClockInterface::class),
            new Reference(PcntlTerminationListener::class),
            new Reference(LoggingGateway::class),
            new Reference(MessagingEntrypointService::class),
            new Reference(ExpressionEvaluationService::REFERENCE),
            new Reference(AsyncHandlerAnnotationRegistry::class),
            new Reference(AsyncEndpointAnnotationContext::class),
            new Reference(MessageBuilder::class),
            new Reference(MessageHeadersPropagatorInterceptor::class),
            new Reference(ConsumerCoroutines::class),
            $this->drainsAQueue(),
            $this->streamsConsumed(),
            $this->handlersHandlingOneMessageAtATime(),
            false,
            $this->withContinuesPolling(),
        ]);
        $builder->registerPollingEndpoint(
            endpointId: $this->endpointId,
            definition: $consumerRunner,
            withContinuousPolling: $this->withContinuesPolling(),
            drainsAQueue: $this->drainsAQueue(),
            streamsConsumed: $this->streamsConsumed(),
            handlersHandlingOneMessageAtATime: $this->handlersHandlingOneMessageAtATime(),
        );
    }

    private function getErrorInterceptorReference(MessagingContainerBuilder $builder): AroundInterceptorBuilder
    {
        if (! $builder->has(PollingConsumerErrorChannelInterceptor::class)) {
            $builder->register(PollingConsumerErrorChannelInterceptor::class, new Definition(PollingConsumerErrorChannelInterceptor::class, [
                Reference::to(ErrorChannelService::class),
                Reference::to(ChannelResolver::class),
                Reference::to(AsyncEndpointAnnotationContext::class),
                Reference::to(PolledMessageFailureAnswer::class),
            ]));
        }
        return AroundInterceptorBuilder::create(
            PollingConsumerErrorChannelInterceptor::class,
            $builder->getInterfaceToCall(new InterfaceToCallReference(PollingConsumerErrorChannelInterceptor::class, 'handle')),
            Precedence::ERROR_CHANNEL_PRECEDENCE,
        );
    }

    private function getAcknowledgeInterceptorReference(MessagingContainerBuilder $builder): AroundInterceptorBuilder
    {
        if (! $builder->has(AcknowledgeConfirmationInterceptor::class)) {
            $builder->register(AcknowledgeConfirmationInterceptor::class, new Definition(AcknowledgeConfirmationInterceptor::class, [
                Reference::to(RetryRunner::class),
                Reference::to(LoggingGateway::class),
            ]));
        }
        return AroundInterceptorBuilder::create(
            AcknowledgeConfirmationInterceptor::class,
            $builder->getInterfaceToCall(new InterfaceToCallReference(AcknowledgeConfirmationInterceptor::class, 'ack')),
            Precedence::MESSAGE_ACKNOWLEDGE_PRECEDENCE,
        );
    }
}
