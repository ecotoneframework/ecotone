<?php

namespace Ecotone\Messaging\Handler\Processor\MethodInvoker;

use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Messaging\Support\Assert;

/**
 * @licence Apache-2.0
 */
class HeaderResultMessageConverter implements ResultToMessageConverter
{
    public function __construct(private string $interfaceToCallName, private MessageBuilder $messageBuilder)
    {
    }

    public function convertToMessage(Message $requestMessage, mixed $result): ?Message
    {
        if (is_null($result)) {
            return $requestMessage;
        }

        Assert::isFalse($result instanceof Message, 'Message should not be returned when changing headers in ' . $this->interfaceToCallName);
        Assert::isTrue(is_array($result), 'Result should be an array when changing headers in ' . $this->interfaceToCallName);

        if ($result === $requestMessage->getHeaders()->headers()) {
            return $requestMessage;
        }

        return $this->messageBuilder->fromMessage($requestMessage)
            ->setMultipleHeaders($result)
            ->build();
    }
}
