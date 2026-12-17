<?php

declare(strict_types=1);

namespace Test\Ecotone\Messaging\Integration\PollingConsumer;

use DateTimeImmutable;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\OnConsumerStop;
use Ecotone\Api\Attribute\Poller;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Attribute\Scheduled;
use Ecotone\Api\ExtensionObject\DynamicMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\EcotoneClockInterface;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class IdlePollingWaitTest extends TestCase
{
    public function test_the_wait_of_an_idle_consumer_ends_at_its_execution_time_limit(): void
    {
        $ecotone = $this->bootstrap();

        $ecotone->run('async', $this->consumingFor(1_000));

        $this->assertSame(['stopped at 00:00:01.001'], $ecotone->sendQueryWithRouting('consumer.log'));
    }

    public function test_messages_waiting_in_the_channel_are_handled_one_after_another_without_a_wait(): void
    {
        $ecotone = $this->bootstrap();
        $ecotone->sendCommandWithRouting('register', 'first');
        $ecotone->sendCommandWithRouting('register', 'second');
        $ecotone->sendCommandWithRouting('register', 'third');

        $ecotone->run('async', $this->consumingFor(60_000)->withHandledMessageLimit(3));

        $this->assertSame(
            ['first at 00:00:00.000', 'second at 00:00:00.000', 'third at 00:00:00.000', 'stopped at 00:00:00.000'],
            $ecotone->sendQueryWithRouting('consumer.log')
        );
    }

    public function test_the_busy_channel_of_a_dynamic_channel_is_not_held_back_by_its_empty_channels(): void
    {
        $ecotone = $this->bootstrap(
            DynamicMessageChannelBuilder::createWithHeaderBasedStrategy(thisMessageChannelName: 'async', headerName: 'tenant', headerMapping: ['a' => 'tenant_a', 'b' => 'tenant_b', 'c' => 'tenant_c']),
            SimpleMessageChannelBuilder::createQueueChannel('tenant_a'),
            SimpleMessageChannelBuilder::createQueueChannel('tenant_b'),
            SimpleMessageChannelBuilder::createQueueChannel('tenant_c'),
        );
        $ecotone->sendCommandWithRouting('register', 'first', metadata: ['tenant' => 'a']);
        $ecotone->sendCommandWithRouting('register', 'second', metadata: ['tenant' => 'a']);
        $ecotone->sendCommandWithRouting('register', 'third', metadata: ['tenant' => 'a']);

        $ecotone->run('async', $this->consumingFor(60_000)->withHandledMessageLimit(3));

        $this->assertSame(
            ['first at 00:00:00.000', 'second at 00:00:00.000', 'third at 00:00:00.000', 'stopped at 00:00:00.004'],
            $ecotone->sendQueryWithRouting('consumer.log')
        );
    }

    public function test_a_consumer_of_an_asynchronous_channel_with_a_fixed_rate_expression_keeps_its_rate_while_messages_are_waiting(): void
    {
        $ecotone = $this->bootstrap(SimpleMessageChannelBuilder::createQueueChannel('async'), PollingMetadata::create('async')->withFixedRateExpression('500'));
        $ecotone->sendCommandWithRouting('register', 'first');
        $ecotone->sendCommandWithRouting('register', 'second');
        $ecotone->sendCommandWithRouting('register', 'third');

        $ecotone->run('async', $this->consumingFor(60_000)->withHandledMessageLimit(3));

        $this->assertSame(
            ['first at 00:00:00.000', 'second at 00:00:00.000', 'third at 00:00:00.000', 'stopped at 00:00:01.000'],
            $ecotone->sendQueryWithRouting('consumer.log')
        );
    }

    #[DataProvider('cronSchedules')]
    public function test_a_consumer_of_an_asynchronous_channel_with_a_cron_schedule_receives_a_waiting_message_at_its_time(PollingMetadata $pollingMetadata): void
    {
        $ecotone = $this->bootstrap(SimpleMessageChannelBuilder::createQueueChannel('async'), $pollingMetadata);
        $ecotone->sendCommandWithRouting('register', 'first');

        $ecotone->run('async', $this->consumingFor(600_000)->withHandledMessageLimit(1));

        $this->assertSame(['first at 00:00:00.000', 'stopped at 00:05:00.000'], $ecotone->sendQueryWithRouting('consumer.log'));
    }

    public static function cronSchedules(): iterable
    {
        yield 'cron' => [PollingMetadata::create('async')->withCron('5 * * * *')];
        yield 'cron expression' => [PollingMetadata::create('async')->withCronExpression("'5 * * * *'")];
    }

    public function test_messages_scheduled_at_a_fixed_rate_of_one_millisecond_keep_that_rate(): void
    {
        $scheduler = new class () {
            private array $log = [];

            #[Scheduled('ticks', endpointId: 'ticker')]
            #[Poller(fixedRateInMilliseconds: 1)]
            public function tick(): string
            {
                return 'tick';
            }

            #[InternalHandler('ticks')]
            public function handle(string $tick): void
            {
                $this->log[] = $tick;
            }

            #[OnConsumerStop]
            public function stopped(string $endpointId, #[Reference] EcotoneClockInterface $clock): void
            {
                $this->log[] = 'stopped at ' . $clock->now()->format('H:i:s.v');
            }

            #[QueryHandler('ticker.log')]
            public function log(): array
            {
                return $this->log;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [],
            containerOrAvailableServices: [$scheduler],
            enabledModules: [],
            initialTime: new DateTimeImmutable('2026-01-01 00:00:00'),
        );

        $ecotone->run('ticker', $this->consumingFor(60_000)->withHandledMessageLimit(3));

        $this->assertSame(['tick', 'tick', 'tick', 'stopped at 00:00:00.002'], $ecotone->sendQueryWithRouting('ticker.log'));
    }

    private function consumingFor(int $milliseconds): ExecutionPollingMetadata
    {
        return ExecutionPollingMetadata::createWithDefaults()
            ->withExecutionTimeLimitInMilliseconds($milliseconds)
            ->withFinishWhenNoMessages(false);
    }

    private function bootstrap(MessageChannelBuilder|PollingMetadata ...$extensionObjects): FlowTestSupport
    {
        $consumer = new class () {
            private array $log = [];

            #[Asynchronous('async')]
            #[CommandHandler('register', endpointId: 'register.endpoint')]
            public function register(string $name, #[Reference] EcotoneClockInterface $clock): void
            {
                $this->log[] = $name . ' at ' . $clock->now()->format('H:i:s.v');
            }

            #[OnConsumerStop]
            public function stopped(string $endpointId, #[Reference] EcotoneClockInterface $clock): void
            {
                $this->log[] = 'stopped at ' . $clock->now()->format('H:i:s.v');
            }

            #[QueryHandler('consumer.log')]
            public function log(): array
            {
                return $this->log;
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [],
            containerOrAvailableServices: [$consumer],
            extensionObjects: $extensionObjects === [] ? [SimpleMessageChannelBuilder::createQueueChannel('async')] : $extensionObjects,
            enabledModules: [],
            initialTime: new DateTimeImmutable('2026-01-01 00:00:00'),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}
