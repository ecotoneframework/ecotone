<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Handler\Gateway\ParameterToMessageConverter;

use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Messaging\Handler\Gateway\GatewayParameterConverter;

/**
 * Class HeaderMessageParameter
 * @package Ecotone\Messaging\Handler\Gateway\Gateway\MethodParameterConverter
 * @author Dariusz Gafka <support@simplycodedsoftware.com>
 * @internal
 */
/**
 * licence Apache-2.0
 */
class GatewayHeaderConverter implements GatewayParameterConverter
{
    public function __construct(private string $headerName)
    {
    }

    public function convertToMessage(mixed $argument, MessageBuilder $messageBuilder): MessageBuilder
    {
        return $messageBuilder->setHeader($this->headerName, $argument);
    }
}
