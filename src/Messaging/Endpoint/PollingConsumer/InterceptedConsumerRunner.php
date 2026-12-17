<?php

namespace Ecotone\Messaging\Endpoint\PollingConsumer;

use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\Gateway\EcotoneClockInterface;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\MessagePoller;
use Ecotone\Messaging\Endpoint\ConsumerLifecycle;
use Ecotone\Messaging\Endpoint\EndpointRunner;
use Ecotone\Messaging\Endpoint\Interceptor\PcntlTerminationListener;
use Ecotone\Messaging\Endpoint\PollingConsumer\MessagePoller\ReceivedMessage;
use Ecotone\Messaging\Endpoint\PollingConsumer\MessagePoller\WaitingAfterEmptyReceives;
use Ecotone\Messaging\Gateway\MessagingEntrypointService;
use Ecotone\Messaging\Handler\ExpressionEvaluationService;
use Ecotone\Messaging\Handler\Logger\LoggingGateway;
use Ecotone\Messaging\Handler\NonProxyGateway;
use Ecotone\Messaging\Scheduling\CronTrigger;
use Ecotone\Messaging\Scheduling\PeriodicTrigger;
use Ecotone\Messaging\Scheduling\SyncTaskScheduler;
use Ecotone\Modelling\MessageHandling\MetadataPropagator\MessageHeadersPropagatorInterceptor;

/**
 * licence Apache-2.0
 */
class InterceptedConsumerRunner implements EndpointRunner
{
    public function __construct(
        private NonProxyGateway             $gateway,
        private MessagePoller               $messagePoller,
        private PollingMetadata             $defaultPollingMetadata,
        private EcotoneClockInterface       $clock,
        private PcntlTerminationListener    $pcntlTerminationListener,
        private LoggingGateway              $logger,
        private MessagingEntrypointService   $messagingEntrypoint,
        private ExpressionEvaluationService $expressionEvaluationService,
        private AsyncHandlerAnnotationRegistry $asyncHandlerAnnotationRegistry,
        private AsyncEndpointAnnotationContext $asyncEndpointAnnotationContext,
        private MessageBuilder $messageBuilder,
        private MessageHeadersPropagatorInterceptor $headersPropagator,
        private ConsumerCoroutines $consumerCoroutines,
        private bool $drainsAQueue,
        private array $streamsConsumed,
        private array $handlersHandlingOneMessageAtATime,
        private bool $waitsWhenIdle,
        private bool $pollsContinuously,
    ) {
    }

    public function runEndpointWithExecutionPollingMetadata(?ExecutionPollingMetadata $executionPollingMetadata = null): void
    {
        $pollingMetadata = $this->defaultPollingMetadata->applyExecutionPollingMetadata($executionPollingMetadata);
        if ($pollingMetadata->coroutines === 1) {
            $this->createConsumer($executionPollingMetadata)->run();

            return;
        }

        ConsumerCoroutinesGuard::refuseEndpointWhoseMessagesCannotBeHandledAtOnce(
            endpointId: $pollingMetadata->getEndpointId(),
            coroutines: $pollingMetadata->coroutines,
            drainsAQueue: $this->drainsAQueue,
            streamsConsumed: $this->streamsConsumed,
            handlersHandlingOneMessageAtATime: $this->handlersHandlingOneMessageAtATime,
        );
        $this->consumerCoroutines->consume(
            endpointId: $pollingMetadata->getEndpointId(),
            coroutines: $pollingMetadata->coroutines,
            createConsumer: fn (): ConsumerLifecycle => $this->createConsumer($executionPollingMetadata),
        );
    }

    public function handleReceived(Message $message, PollingMetadata $pollingMetadata, AsyncHandlerAnnotationRegistry $handlerAnnotations): void
    {
        (new PollToGatewayTaskExecutor(
            messagePoller: new ReceivedMessage($message),
            gateway: $this->gateway,
            messagingEntrypoint: $this->messagingEntrypoint,
            asyncHandlerAnnotationRegistry: $handlerAnnotations,
            asyncEndpointAnnotationContext: $this->asyncEndpointAnnotationContext,
            messageBuilder: $this->messageBuilder,
            headersPropagator: $this->headersPropagator,
        ))->execute($pollingMetadata);
    }

    public function createConsumer(?ExecutionPollingMetadata $executionPollingMetadata): ConsumerLifecycle
    {
        $this->logger->info('Message Consumer starting to consume messages');
        $pollingMetadata = $this->defaultPollingMetadata->applyExecutionPollingMetadata($executionPollingMetadata);
        $interceptors = InterceptedConsumer::createInterceptorsForPollingMetadata($pollingMetadata, $this->logger, $this->clock, $this->pcntlTerminationListener);
        $interceptedGateway = new InterceptedGateway($this->gateway, $interceptors);

        $pollsContinuously = $this->pollsContinuously($pollingMetadata);
        $taskExecutor = new PollToGatewayTaskExecutor(
            messagePoller: new InterceptedMessagePoller(
                messagePoller: $pollsContinuously ? $this->waitingAfterEmptyReceives($pollingMetadata) : $this->messagePoller,
                interceptors: $interceptors,
                drainsAQueue: $this->drainsAQueue,
            ),
            gateway: $interceptedGateway,
            messagingEntrypoint: $this->messagingEntrypoint,
            asyncHandlerAnnotationRegistry: $this->asyncHandlerAnnotationRegistry,
            asyncEndpointAnnotationContext: $this->asyncEndpointAnnotationContext,
            messageBuilder: $this->messageBuilder,
            headersPropagator: $this->headersPropagator,
        );
        $interceptedConsumer = $pollsContinuously
            ? new ContinuousPollingConsumer(taskExecutor: $taskExecutor, pollingMetadata: $pollingMetadata, clock: $this->clock)
            : new ScheduledTaskConsumer(
                taskScheduler: SyncTaskScheduler::createWithEmptyTriggerContext($this->clock, $pollingMetadata),
                trigger: $this->createTrigger($pollingMetadata),
                taskExecutor: $taskExecutor,
            );

        if ($interceptors) {
            return new InterceptedConsumer(
                $interceptedConsumer,
                $interceptors,
                $this->messagingEntrypoint,
                $pollingMetadata->getEndpointId(),
                $this->messagePoller
            );
        } else {
            return $interceptedConsumer;
        }
    }

    private function pollsContinuously(PollingMetadata $pollingMetadata): bool
    {
        return $this->pollsContinuously
            && ! $pollingMetadata->hasCronExpression()
            && ! $pollingMetadata->hasFixedRateExpression()
            && $pollingMetadata->cron === '';
    }

    private function waitingAfterEmptyReceives(PollingMetadata $pollingMetadata): MessagePoller
    {
        if ($pollingMetadata->finishWhenNoMessages) {
            return $this->messagePoller;
        }

        return $this->waitsWhenIdle
            ? WaitingAfterEmptyReceives::growing(messagePoller: $this->messagePoller, clock: $this->clock)
            : WaitingAfterEmptyReceives::shortest(messagePoller: $this->messagePoller, clock: $this->clock);
    }

    private function createTrigger(PollingMetadata $pollingMetadata)
    {
        // Evaluate cron expression if provided
        if ($pollingMetadata->hasCronExpression()) {
            $cronValue = $this->expressionEvaluationService->evaluate(
                $pollingMetadata->cronExpression,
                []
            );
            return CronTrigger::createWith((string) $cronValue);
        }

        // Evaluate fixed rate expression if provided
        if ($pollingMetadata->hasFixedRateExpression()) {
            $fixedRateValue = $this->expressionEvaluationService->evaluate(
                $pollingMetadata->fixedRateExpression,
                []
            );

            return PeriodicTrigger::create((int) $fixedRateValue, $pollingMetadata->initialDelayInMilliseconds);
        }

        // Fall back to static values
        return $pollingMetadata->cron
            ? CronTrigger::createWith($pollingMetadata->cron)
            : PeriodicTrigger::create($pollingMetadata->fixedRateInMilliseconds, $pollingMetadata->initialDelayInMilliseconds);
    }
}
