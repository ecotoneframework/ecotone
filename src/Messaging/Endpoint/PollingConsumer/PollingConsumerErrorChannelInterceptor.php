<?php

namespace Ecotone\Messaging\Endpoint\PollingConsumer;

use Ecotone\Api\Attribute\AsynchronousRunningEndpoint;
use Ecotone\Api\Attribute\DelayedRetry;
use Ecotone\Api\Attribute\ErrorChannel;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\Interceptor\MethodInvocation;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Messaging\Config\CachedContainerDeletedException;
use Ecotone\Messaging\Handler\ChannelResolver;
use Ecotone\Messaging\Handler\Gateway\ErrorChannelService;
use Throwable;

/**
 * licence Apache-2.0
 */
class PollingConsumerErrorChannelInterceptor
{
    public function __construct(
        private ErrorChannelService $errorChannelService,
        private ChannelResolver $channelResolver,
        private AsyncEndpointAnnotationContext $asyncEndpointAnnotationContext,
        private PolledMessageFailureAnswer $failureAnswer,
    ) {
    }

    public function handle(MethodInvocation $methodInvocation, Message $requestMessage)
    {
        try {
            return $methodInvocation->proceed();
        } catch (Throwable $exception) {
            if (CachedContainerDeletedException::isReasonOf($exception) && $this->canBePutBack($requestMessage)) {
                throw $exception;
            }

            if ($this->failureAnswer->answered($requestMessage, $exception)) {
                return;
            }

            if (! $this->tryToSendToErrorChannel($exception, $requestMessage)) {
                throw $exception;
            }
        }
    }

    private function canBePutBack(Message $requestMessage): bool
    {
        return $requestMessage->getHeaders()->containsKey(MessageHeaders::CONSUMER_ACK_HEADER_LOCATION);
    }

    private function tryToSendToErrorChannel(Throwable $exception, Message $requestMessage): bool
    {
        if ($requestMessage->getHeaders()->containsKey(MessageHeaders::CONSUMER_POLLING_METADATA)) {
            /** @var PollingMetadata $pollingMetadata */
            $pollingMetadata = $requestMessage->getHeaders()->get(MessageHeaders::CONSUMER_POLLING_METADATA);

            if ($pollingMetadata->stopOnError) {
                return false;
            }

            $errorChannelName = $this->resolveHandlerScopedErrorChannelName()
                ?? $pollingMetadata->getErrorChannelName();

            if (! $errorChannelName) {
                return false;
            }

            if ($this->isInboundChannelAdapter($requestMessage)) {
                $this->errorChannelService->handle(
                    $requestMessage,
                    $exception,
                    $this->channelResolver->resolve($errorChannelName),
                    null,
                    $this->resolveInboundRequestChannelName($requestMessage, $pollingMetadata),
                );
            } else {
                $this->errorChannelService->handle(
                    $requestMessage,
                    $exception,
                    $this->channelResolver->resolve($errorChannelName),
                    $requestMessage->getHeaders()->get(MessageHeaders::POLLED_CHANNEL_NAME),
                    null,
                );
            }

            return true;
        }

        return false;
    }

    private function isInboundChannelAdapter(Message $requestMessage): bool
    {
        return ! $requestMessage->getHeaders()->containsKey(MessageHeaders::POLLED_CHANNEL_NAME);
    }

    private function resolveInboundRequestChannelName(Message $requestMessage, PollingMetadata $pollingMetadata): string
    {
        if ($requestMessage->getHeaders()->containsKey(MessageHeaders::INBOUND_REQUEST_CHANNEL)) {
            return $requestMessage->getHeaders()->get(MessageHeaders::INBOUND_REQUEST_CHANNEL);
        }

        return $pollingMetadata->getEndpointId();
    }

    private function resolveHandlerScopedErrorChannelName(): ?string
    {
        $handlerEndpointId = null;
        $hasDelayedRetry = false;

        foreach ($this->asyncEndpointAnnotationContext->getCurrentAnnotations() as $annotation) {
            if ($annotation instanceof ErrorChannel) {
                return $annotation->errorChannelName;
            }
            if ($annotation instanceof DelayedRetry) {
                $hasDelayedRetry = true;
            } elseif ($annotation instanceof AsynchronousRunningEndpoint) {
                $handlerEndpointId = $annotation->getEndpointId();
            }
        }

        if ($hasDelayedRetry && $handlerEndpointId !== null) {
            return DelayedRetry::generateChannelName($handlerEndpointId);
        }

        return null;
    }
}
