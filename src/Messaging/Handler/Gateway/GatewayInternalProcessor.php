<?php

namespace Ecotone\Messaging\Handler\Gateway;

use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\Messaging\ErrorMessage;
use Ecotone\Api\Messaging\Future;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\MessageChannel;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Messaging\PollableChannel;
use Ecotone\Messaging\Channel\QueueChannel;
use Ecotone\Messaging\Handler\MessageHandlingException;
use Ecotone\Messaging\Handler\MessageProcessor;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\AroundInterceptable;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Messaging\MessagingException;
use Ecotone\Messaging\Support\InvalidArgumentException;

/**
 * Class GatewayInternalHandler
 * @package Ecotone\Messaging\Handler\Gateway
 * @author Dariusz Gafka <support@simplycodedsoftware.com>
 */
/**
 * licence Apache-2.0
 */
class GatewayInternalProcessor implements MessageProcessor, AroundInterceptable
{
    private readonly bool $canReturnValue;
    private readonly bool $returnsFuture;

    /**
     * @param string[] $routingSlipChannels
     */
    public function __construct(
        private string $interfaceToCallName,
        ?Type $returnType,
        private bool $returnTypeAllowsNull,
        private MessageChannel $requestChannel,
        private array $routingSlipChannels,
        private ?PollableChannel $replyChannel,
        private int $replyMilliSecondsTimeout,
        private MessageBuilder $messageBuilder,
    ) {
        $this->canReturnValue = $returnType?->isVoid() === false;
        $this->returnsFuture = $returnType?->isClassOfType(Future::class) === true;
    }

    public function getInterfaceToCallName(): string
    {
        return $this->interfaceToCallName;
    }

    /**
     * @param Message $requestMessage
     * @throws MessagingException
     */
    public function process(Message $requestMessage): ?Message
    {
        //      Gateway can be called inside service activator. So it means, we need to preserve reply channel in order to reply with it
        $previousReplyChannel = $requestMessage->getHeaders()->containsKey(MessageHeaders::REPLY_CHANNEL) ? $requestMessage->getHeaders()->getReplyChannel() : null;

        $requestMessage = $this->messageBuilder->fromMessage($requestMessage);
        $replyChannel = $this->replyChannel ?: ($this->canReturnValue ? QueueChannel::create('replyChannel') : null);
        if ($replyChannel) {
            $requestMessage = $requestMessage
                ->setReplyChannel($replyChannel);
        } else {
            $requestMessage = $requestMessage->removeHeader(MessageHeaders::REPLY_CHANNEL);
        }

        $requestMessage = $requestMessage
            ->setRoutingSlip(array_merge($this->routingSlipChannels, $requestMessage->getRoutingSlip()))
            ->build();

        $this->requestChannel->send($requestMessage);

        $replyMessage = null;
        if ($this->canReturnValue && $requestMessage->getHeaders()->containsKey(MessageHeaders::REPLY_CHANNEL)) {
            $replyCallable = $this->getReply($requestMessage->getHeaders()->getReplyChannel());

            if ($this->returnsFuture) {
                return $this->messageBuilder->fromMessage($requestMessage)
                    ->setPayload(FutureReplyReceiver::create($replyCallable))
                    ->build();
            }

            $replyMessage = $replyCallable();
        }

        if ($replyMessage instanceof Message && $previousReplyChannel) {
            $replyMessage = $this->messageBuilder->fromMessage($replyMessage)
                ->setReplyChannel($previousReplyChannel)
                ->build();
        }

        return $replyMessage;
    }

    /**
     * @param PollableChannel $replyChannel
     * @return callable
     */
    private function getReply(PollableChannel $replyChannel): callable
    {
        return function () use ($replyChannel) {
            $replyMessage = $this->replyMilliSecondsTimeout > 0 ? $replyChannel->receiveWithTimeout(PollingMetadata::create('gateway_reply')->withFixedRateInMilliseconds($this->replyMilliSecondsTimeout)) : $replyChannel->receive();

            if (is_null($replyMessage) && ! $this->returnTypeAllowsNull) {
                throw InvalidArgumentException::create("{$this->interfaceToCallName} expects value, but null was returned. Have you consider changing return value to nullable?");
            }
            if ($replyMessage instanceof ErrorMessage) {
                throw MessageHandlingException::create(
                    $replyMessage->getExceptionMessage(),
                    $replyMessage->getExceptionCode(),
                );
            }

            return $replyMessage;
        };
    }

    public function getObjectToInvokeOn(Message $message): string|object
    {
        return $this;
    }

    public function getMethodName(): string
    {
        return 'process';
    }

    public function getArguments(Message $message): array
    {
        return [$message];
    }
}
