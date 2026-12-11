<?php

declare(strict_types=1);

namespace Test\Ecotone\Messaging\Integration\PollingConsumer;

use DateTimeImmutable;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\OnConsumerStop;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\ExtensionObject\DynamicMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\EcotoneClockInterface;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Test\LicenceTesting;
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
            ['first at 00:00:00.000', 'second at 00:00:00.000', 'third at 00:00:00.000', 'stopped at 00:00:00.002'],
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
            ['first at 00:00:00.000', 'second at 00:00:00.000', 'third at 00:00:00.000', 'stopped at 00:00:00.006'],
            $ecotone->sendQueryWithRouting('consumer.log')
        );
    }

    private function consumingFor(int $milliseconds): ExecutionPollingMetadata
    {
        return ExecutionPollingMetadata::createWithDefaults()
            ->withExecutionTimeLimitInMilliseconds($milliseconds)
            ->withFinishWhenNoMessages(false);
    }

    private function bootstrap(MessageChannelBuilder ...$channels): FlowTestSupport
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
            extensionObjects: $channels === [] ? [SimpleMessageChannelBuilder::createQueueChannel('async')] : $channels,
            enabledModules: [],
            initialTime: new DateTimeImmutable('2026-01-01 00:00:00'),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}
