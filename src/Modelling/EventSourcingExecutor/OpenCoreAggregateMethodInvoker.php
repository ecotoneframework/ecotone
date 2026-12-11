<?php

declare(strict_types=1);

namespace Ecotone\Modelling\EventSourcingExecutor;

use function array_map;

use Ecotone\Api\Messaging\Message;
use Ecotone\Messaging\Handler\ParameterConverter;
use Ecotone\Messaging\Support\InvalidArgumentException;
use Ecotone\Modelling\ApplyMethod;

/**
 * licence Apache-2.0
 */
final class OpenCoreAggregateMethodInvoker implements AggregateMethodInvoker
{
    public function executeMethod(mixed $aggregate, ApplyMethod $applyMethod, Message $message): mixed
    {
        if ($applyMethod->metadataParametersCount() > 0) {
            throw InvalidArgumentException::create("Using multiple parameters for #[Apply] method: {$applyMethod} is part of Enterprise features. Without Enterprise, keep a single event parameter and carry the value you need (for example the time of the change) in the event itself. To read metadata here, obtain Enterprise: https://docs.ecotone.tech/enterprise");
        }

        return $aggregate->{$applyMethod->getMethodName()}(...array_map(
            static fn (ParameterConverter $parameterConverter): mixed => $parameterConverter->getArgumentFrom($message),
            $applyMethod->getParameterConverters(),
        ));
    }
}
