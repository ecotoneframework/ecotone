<?php

declare(strict_types=1);

namespace Ecotone\Tracing\Execution;

use Ecotone\Api\Messaging\Message;
use Ecotone\Modelling\ApplyMethod;
use Ecotone\Modelling\EventSourcingExecutor\AggregateMethodInvoker;
use Throwable;

/**
 * licence Apache-2.0
 */
final class RecordedAggregateMethodInvoker implements AggregateMethodInvoker
{
    public function __construct(private AggregateMethodInvoker $aggregateMethodInvoker, private ExecutionRecordingTracer $tracer)
    {
    }

    public function executeMethod(mixed $aggregate, ApplyMethod $applyMethod, Message $message): mixed
    {
        $step = $this->tracer->startStep('apply ' . ExecutionRecorder::typeOf($message->getPayload()) . ' to ' . ExecutionRecorder::typeOf($aggregate), hints: [ExecutionHint::detail(ExecutionHint::SERVICE, ExecutionRecordingTracer::shortClassOf($this->aggregateMethodInvoker::class))]);
        try {
            $result = $this->aggregateMethodInvoker->executeMethod(aggregate: $aggregate, applyMethod: $applyMethod, message: $message);
        } catch (Throwable $failure) {
            if ($step !== null) {
                $this->tracer->failStep($step, $failure);
            }

            throw $failure;
        }
        if ($step !== null) {
            $this->tracer->endStep($step, '');
        }

        return $result;
    }
}
