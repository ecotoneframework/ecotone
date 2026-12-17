<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Handler\Gateway\ParameterToMessageConverter;

use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Messaging\Handler\ExpressionEvaluationException;
use Ecotone\Messaging\Handler\ExpressionEvaluationService;
use Ecotone\Messaging\Handler\ExpressionLocation;
use Ecotone\Messaging\Handler\Gateway\GatewayParameterConverter;
use Throwable;

/**
 * Class GatewayExpressionConverter
 * @package Ecotone\Messaging\Handler\Gateway\ParameterToMessageConverter
 * @author Dariusz Gafka <support@simplycodedsoftware.com>
 */
/**
 * licence Apache-2.0
 */
class GatewayPayloadExpressionConverter implements GatewayParameterConverter
{
    public function __construct(private ExpressionEvaluationService $expressionEvaluationService, private string $expression, private ExpressionLocation $location)
    {
    }

    /**
     * @inheritDoc
     */
    public function convertToMessage(mixed $argument, MessageBuilder $messageBuilder): MessageBuilder
    {
        try {
            $evaluatedPayload = $this->expressionEvaluationService->evaluate(
                $this->expression,
                [
                    'value' => $argument,
                ],
            );
        } catch (Throwable $exception) {
            throw ExpressionEvaluationException::wrapping($this->location, $exception);
        }

        return $messageBuilder->setPayload($evaluatedPayload);
    }
}
