<?php

declare(strict_types=1);

namespace Test\Ecotone\Messaging\Unit\Endpoint\PollingConsumer;

use DateTimeImmutable;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use PHPUnit\Framework\TestCase;

/**
 * @licence Apache-2.0
 * @internal
 */
final class MessageConsumerSignalHandlingTest extends TestCase
{
    public function test_consumer_with_execution_time_limit_can_handle_signals_gracefully(): void
    {
        $messageHandler = new TestMessageHandler();

        $ecotoneLite = EcotoneLite::bootstrapFlowTesting(
            [],
            [$messageHandler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('async')],
            enabledModules: [],
        );

        $ecotoneLite->sendDirectToChannel('handle_channel', 'test-message');

        $ecotoneLite->run(
            'async',
            ExecutionPollingMetadata::createWithTestingSetup(
                handledMessageLimit: 1,
                executionTimeLimitInMilliseconds: 1000
            )
        );

        $this->assertEquals(['test-message'], $messageHandler->getProcessedMessages());
    }

    public function test_consumer_with_execution_time_limit_stops_gracefully_when_time_limit_reached(): void
    {
        $messageHandler = new TestMessageHandler();

        $ecotoneLite = EcotoneLite::bootstrapFlowTesting(
            [],
            [$messageHandler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('async')],
            enabledModules: [],
        );

        $ecotoneLite->sendDirectToChannel('handle_channel', 'message-1');
        $ecotoneLite->sendDirectToChannel('handle_channel', 'message-2');
        $ecotoneLite->sendDirectToChannel('handle_channel', 'message-3');

        $ecotoneLite->run(
            'async',
            ExecutionPollingMetadata::createWithTestingSetup(
                handledMessageLimit: 10,
                executionTimeLimitInMilliseconds: 50
            )
        );

        $this->assertGreaterThanOrEqual(1, count($messageHandler->getProcessedMessages()));
        $this->assertLessThanOrEqual(3, count($messageHandler->getProcessedMessages()));
    }

    public function test_consumer_without_execution_time_limit_processes_all_messages(): void
    {
        $messageHandler = new TestMessageHandler();

        $ecotoneLite = EcotoneLite::bootstrapFlowTesting(
            [],
            [$messageHandler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('async')],
            enabledModules: [],
        );

        $ecotoneLite->sendDirectToChannel('handle_channel', 'message-1');
        $ecotoneLite->sendDirectToChannel('handle_channel', 'message-2');
        $ecotoneLite->sendDirectToChannel('handle_channel', 'message-3');

        $ecotoneLite->run(
            'async',
            ExecutionPollingMetadata::createWithTestingSetup(
                handledMessageLimit: 3,
                executionTimeLimitInMilliseconds: 0
            )
        );

        $this->assertEquals(['message-1', 'message-2', 'message-3'], $messageHandler->getProcessedMessages());
    }

    public function test_consumer_stops_after_current_message_when_signal_sent_during_processing(): void
    {
        $signalHandler = new SignalSendingMessageHandler();

        $ecotoneLite = EcotoneLite::bootstrapFlowTesting(
            [],
            [$signalHandler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('async')],
            enabledModules: [],
        );

        $ecotoneLite->sendDirectToChannel('handle_channel', 'message-1');
        $ecotoneLite->sendDirectToChannel('handle_channel', 'message-2');
        $ecotoneLite->sendDirectToChannel('handle_channel', 'message-3');

        $ecotoneLite->run(
            'async',
            ExecutionPollingMetadata::createWithTestingSetup(
                handledMessageLimit: 10,
                executionTimeLimitInMilliseconds: 30000
            )
        );

        $this->assertEquals(['message-1'], $signalHandler->getProcessedMessages());
    }

    public function test_consumer_stops_after_current_message_when_signal_sent_during_processing_with_defaults(): void
    {
        $signalHandler = new SignalSendingMessageHandler();

        $ecotoneLite = EcotoneLite::bootstrapFlowTesting(
            [],
            [$signalHandler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('async')],
            enabledModules: [],
        );

        $ecotoneLite->sendDirectToChannel('handle_channel', 'message-1');
        $ecotoneLite->sendDirectToChannel('handle_channel', 'message-2');
        $ecotoneLite->sendDirectToChannel('handle_channel', 'message-3');

        $ecotoneLite->run(
            'async',
            ExecutionPollingMetadata::createWithDefaults(),
        );

        $this->assertEquals(['message-1'], $signalHandler->getProcessedMessages());
    }

    public function test_a_consumer_told_to_stop_during_its_initial_delay_handles_one_message_and_stops(): void
    {
        $consumer = new class () {
            private array $handled = [];

            #[Asynchronous('async')]
            #[CommandHandler('register', endpointId: 'register.endpoint')]
            public function register(string $name): void
            {
                $this->handled[] = $name;
            }

            #[QueryHandler('consumer.handled')]
            public function handled(): array
            {
                return $this->handled;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [],
            containerOrAvailableServices: [$consumer],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('async'),
                PollingMetadata::create('async')->withInitialDelayInMilliseconds(100),
            ],
            enabledModules: [],
            initialTime: new DateTimeImmutable('2026-01-01 00:00:00'),
        );
        $ecotone->sendCommandWithRouting('register', 'first');
        $ecotone->sendCommandWithRouting('register', 'second');
        $ecotone->whenWaiting(static function (): void {
            posix_kill(posix_getpid(), SIGTERM);
        });

        $ecotone->run('async', ExecutionPollingMetadata::createWithDefaults()->withHandledMessageLimit(2));

        $this->assertSame(['first'], $ecotone->sendQueryWithRouting('consumer.handled'));
    }
}

class TestMessageHandler
{
    private array $processedMessages = [];

    #[Asynchronous('async')]
    #[InternalHandler('handle_channel', endpointId: 'test_handler')]
    public function handle(string $message): void
    {
        $this->processedMessages[] = $message;
        usleep(10000);
    }

    public function getProcessedMessages(): array
    {
        return $this->processedMessages;
    }
}

class SignalSendingMessageHandler
{
    private array $processedMessages = [];

    #[Asynchronous('async')]
    #[InternalHandler('handle_channel', endpointId: 'signal_handler')]
    public function handle(string $message): void
    {
        $this->processedMessages[] = $message;

        if (count($this->processedMessages) === 1) {
            usleep(100000);
            posix_kill(posix_getpid(), SIGTERM);
            usleep(100000);
        }
    }

    public function getProcessedMessages(): array
    {
        return $this->processedMessages;
    }
}
