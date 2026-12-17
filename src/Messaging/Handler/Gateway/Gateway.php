<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Handler\Gateway;

use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Messaging\Handler\MessageProcessor;
use Ecotone\Messaging\Handler\NonProxyGateway;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Messaging\MessagingException;
use Throwable;

/**
 * Class GatewayProxy
 * @package Ecotone\Messaging\Handler\Gateway
 * @author Dariusz Gafka <support@simplycodedsoftware.com>
 * @internal
 */
/**
 * licence Apache-2.0
 */
class Gateway implements NonProxyGateway
{
    private readonly bool $canReturnValue;
    private readonly bool $returnsMessage;
    private readonly bool $returnsReplyUnconverted;

    public function __construct(
        private MethodCallToMessageConverter $methodCallToMessageConverter,
        ?Type $returnType,
        private GatewayReplyConverter $gatewayReplyConverter,
        private MessageProcessor $gatewayInternalProcessor,
        private MessageBuilder $messageBuilder,
    ) {
        $this->canReturnValue = $returnType?->isVoid() === false;
        $this->returnsMessage = $returnType?->isMessage() === true;
        $this->returnsReplyUnconverted = $this->returnsMessage || $returnType?->isAnything() === true;
    }

    /**
     * @param array $methodArgumentValues
     * @return mixed
     * @throws MessagingException
     * @throws Throwable
     */
    public function execute(array $methodArgumentValues)
    {
        if (count($methodArgumentValues) === 1 && ($methodArgumentValues[0] instanceof Message)) {
            $requestMessage = $this->messageBuilder->fromMessage($methodArgumentValues[0]);
        } else {
            $requestMessage = $this->methodCallToMessageConverter->convert($methodArgumentValues);
        }

        $previousReplyChannel = $requestMessage->containsKey(MessageHeaders::REPLY_CHANNEL) ? $requestMessage->getHeaderWithName(MessageHeaders::REPLY_CHANNEL) : null;
        $replyContentType = $requestMessage->containsKey(MessageHeaders::REPLY_CONTENT_TYPE) ? MediaType::parseMediaType($requestMessage->getHeaderWithName(MessageHeaders::REPLY_CONTENT_TYPE)) : null;
        if (! $this->canReturnValue) {
            $requestMessage = $requestMessage
                ->removeHeader(MessageHeaders::REPLY_CHANNEL);
        }
        $requestMessage = $requestMessage
            ->removeHeader(MessageHeaders::REPLY_CONTENT_TYPE)
            ->build();

        $replyMessage = $this->gatewayInternalProcessor->process($requestMessage);
        if (! is_null($replyMessage) && $this->canReturnValue) {
            if ($replyContentType !== null || ! $this->returnsReplyUnconverted) {
                $reply = $this->gatewayReplyConverter->convert($replyMessage, $replyContentType);
                if (! ($reply instanceof Message)) {
                    $replyMessage = $this->messageBuilder->fromMessage($replyMessage)
                                        ->setPayload($reply)
                                        ->build();
                } else {
                    $replyMessage = $reply;
                }
            }
        }

        if ($replyMessage) {
            if ($this->returnsMessage) {
                if ($previousReplyChannel) {
                    return $this->messageBuilder->fromMessage($replyMessage)
                        ->setReplyChannel($previousReplyChannel)
                        ->build();
                }

                return $replyMessage;
            }

            return $replyMessage->getPayload();
        }
    }
}
