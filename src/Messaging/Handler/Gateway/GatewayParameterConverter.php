<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Handler\Gateway;

use Ecotone\Api\Messaging\MessageBuilder;

/**
 * Interface ParameterDefinition
 * @package Ecotone\Messaging\Handler\Gateway\Gateway
 * @author Dariusz Gafka <support@simplycodedsoftware.com>
 */
/**
 * licence Apache-2.0
 */
interface GatewayParameterConverter
{
    public function convertToMessage(mixed $argument, MessageBuilder $messageBuilder): MessageBuilder;
}
