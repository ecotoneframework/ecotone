<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Handler\Gateway\ParameterToMessageConverter;

use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Messaging\Handler\Gateway\GatewayParameterConverter;
use Ecotone\Messaging\Handler\InterfaceParameter;
use Ecotone\Messaging\Handler\Type;

/**
 * Class PayloadMessageParameter
 * @package Ecotone\Messaging\Handler\Gateway\Gateway\MethodParameterConverter
 * @author Dariusz Gafka <support@simplycodedsoftware.com>
 */
/**
 * licence Apache-2.0
 */
class GatewayPayloadConverter implements GatewayParameterConverter
{
    public function __construct(private ?Type $parameterType, private MessageBuilder $messageBuilder)
    {
    }

    public static function getParameterTypeDescriptor(InterfaceParameter $parameter): ?Type
    {
        $type = $parameter->getTypeDescriptor();
        if ($type->isUnionType() || $type->isCompoundObjectType() || $type->isAnything()) {
            return null;
        } else {
            /** @var Type $type */
            return $type;
        }
    }

    /**
     * @inheritDoc
     */
    public function convertToMessage(mixed $argument, MessageBuilder $messageBuilder): MessageBuilder
    {
        $type = $this->parameterType
            ? $this->parameterType->getTypeHint()
            : Type::createFromVariable($argument)->getTypeHint();

        $messageBuilder->setContentTypeIfAbsent(MediaType::createApplicationXPHPWithTypeParameter($type));

        return $argument instanceof Message ? $this->messageBuilder->fromMessage($argument) : $messageBuilder->setPayload($argument);
    }
}
