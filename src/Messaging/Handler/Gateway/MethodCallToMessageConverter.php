<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Handler\Gateway;

use Ecotone\Api\Messaging\MessageBuilder;

/**
 * Class MethodCallToMessageConverter
 * @package Ecotone\Messaging\Handler\Gateway\Gateway
 * @author Dariusz Gafka <support@simplycodedsoftware.com>
 */
/**
 * licence Apache-2.0
 */
class MethodCallToMessageConverter
{
    /**
     * @param array<int, GatewayParameterConverter> $convertersInOrder
     * @param array<int, int|null> $argumentPositionsOfConverters
     */
    public function __construct(private array $convertersInOrder, private array $argumentPositionsOfConverters, private MessageBuilder $messageBuilder)
    {
    }

    public function convert(array $methodArgumentValues): MessageBuilder
    {
        $messageBuilder = $this->messageBuilder->withPayload('');
        foreach ($this->convertersInOrder as $key => $converter) {
            $position = $this->argumentPositionsOfConverters[$key];
            if ($position === null) {
                $messageBuilder = $converter->convertToMessage(null, $messageBuilder);
            } elseif (array_key_exists($position, $methodArgumentValues)) {
                $messageBuilder = $converter->convertToMessage($methodArgumentValues[$position], $messageBuilder);
            }
        }

        return $messageBuilder;
    }
}
