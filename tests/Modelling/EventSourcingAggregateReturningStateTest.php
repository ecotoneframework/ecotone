<?php

declare(strict_types=1);

namespace Test\Ecotone\Modelling;

use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\EventSourcingSaga;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\InitialState;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\TargetVersion;
use Ecotone\Api\Attribute\Version;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Modelling\WithAggregateVersioning;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Support\InvalidArgumentException;
use Ecotone\Messaging\Support\LicensingException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * licence Apache-2.0
 *
 * @internal
 */
final class EventSourcingAggregateReturningStateTest extends TestCase
{
    public function test_the_first_event_is_applied_on_the_initial_state_of_a_readonly_aggregate(): void
    {
        $ecotone = $this->bootstrap();

        $ecotone->sendCommand(new OpenWalletForReturningStateTest('w-1'));

        $this->assertSame(0, $ecotone->sendQuery(new GetWalletBalanceForReturningStateTest('w-1')));
    }

    public function test_a_readonly_aggregate_is_folded_by_the_state_each_apply_returns(): void
    {
        $ecotone = $this->bootstrap();
        $ecotone->sendCommand(new OpenWalletForReturningStateTest('w-1'));
        $ecotone->sendCommand(new DepositForReturningStateTest('w-1', 100));
        $ecotone->sendCommand(new WithdrawForReturningStateTest('w-1', 30));
        $ecotone->sendCommand(new OpenWalletForReturningStateTest('w-2'));
        $ecotone->sendCommand(new DepositForReturningStateTest('w-2', 5));

        $this->assertSame(70, $ecotone->sendQuery(new GetWalletBalanceForReturningStateTest('w-1')));
        $this->assertSame(5, $ecotone->sendQuery(new GetWalletBalanceForReturningStateTest('w-2')));
    }

    public function test_a_command_decides_on_the_state_folded_from_earlier_events(): void
    {
        $ecotone = $this->bootstrap();
        $ecotone->sendCommand(new OpenWalletForReturningStateTest('w-1'));
        $ecotone->sendCommand(new DepositForReturningStateTest('w-1', 10));

        $this->expectException(InsufficientFundsForReturningStateTest::class);

        $ecotone->sendCommand(new WithdrawForReturningStateTest('w-1', 11));
    }

    public function test_a_readonly_aggregate_seeded_with_events_is_folded_from_them(): void
    {
        $ecotone = $this->bootstrap();
        $ecotone->withEventsFor('w-1', WalletForReturningStateTest::class, [
            new WalletOpenedForReturningStateTest('w-1'),
            new MoneyDepositedForReturningStateTest('w-1', 40),
        ]);

        $ecotone->sendCommand(new WithdrawForReturningStateTest('w-1', 15));

        $this->assertSame(25, $ecotone->sendQuery(new GetWalletBalanceForReturningStateTest('w-1')));
    }

    public function test_events_of_a_readonly_aggregate_without_a_version_property_carry_consecutive_versions(): void
    {
        $ecotone = $this->bootstrap();
        $ecotone->sendCommand(new OpenWalletForReturningStateTest('w-1'));
        $ecotone->sendCommand(new DepositForReturningStateTest('w-1', 100));
        $ecotone->sendCommand(new DepositTwiceForReturningStateTest('w-1', 10));
        $ecotone->sendCommand(new WithdrawForReturningStateTest('w-1', 30));

        $this->assertSame(
            [1, 2, 3, 4, 5],
            array_map(
                static fn (MessageHeaders $headers): int => $headers->get(MessageHeaders::EVENT_AGGREGATE_VERSION),
                $ecotone->popRecordedEventHeaders(),
            ),
        );
    }

    public function test_the_readonly_aggregate_instance_is_available_with_its_folded_state(): void
    {
        $ecotone = $this->bootstrap();
        $ecotone->sendCommand(new OpenWalletForReturningStateTest('w-1'));
        $ecotone->sendCommand(new DepositForReturningStateTest('w-1', 100));

        $wallet = $ecotone->getAggregate(WalletForReturningStateTest::class, 'w-1');

        $this->assertSame('w-1', $wallet->walletId);
        $this->assertSame(100, $wallet->balance);
    }

    public function test_a_version_property_on_a_readonly_aggregate_is_refused_because_ecotone_tracks_its_version(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(
            VersionedWalletForReturningStateTest::class . ' has #[Apply] methods returning the next state, so every state is a new readonly object that Ecotone cannot write a version into. Remove the #[Version] property $version: Ecotone tracks the version of such an aggregate itself.'
        );

        EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [VersionedWalletForReturningStateTest::class],
            enabledModules: [],
        );
    }

    public function test_reading_metadata_in_an_apply_method_returning_the_next_state_without_licence_is_refused_at_bootstrap_naming_the_open_source_alternative(): void
    {
        $this->expectException(LicensingException::class);
        $this->expectExceptionMessage('Using more parameters than the event and the current state for #[Apply] method ' . WalletReadingRevisionForReturningStateTest::class . '::opened is available as part of Ecotone Enterprise, and this application runs without an Enterprise licence. Either obtain an Enterprise licence (see https://docs.ecotone.tech/enterprise), or keep the event and the current state as the only parameters and carry the value you need (for example the time of the change) in the event itself.');

        EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [WalletReadingRevisionForReturningStateTest::class],
            enabledModules: [],
        );
    }

    public function test_a_readonly_aggregate_handles_a_command_consumed_asynchronously(): void
    {
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [WalletForReturningStateTest::class],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('async')],
            enabledModules: [],
        );
        $ecotone->sendCommand(new OpenWalletForReturningStateTest('w-1'));
        $ecotone->sendCommand(new DepositLaterForReturningStateTest('w-1', 40));
        $ecotone->sendCommand(new DepositLaterForReturningStateTest('w-1', 2));

        $this->assertSame(0, $ecotone->sendQuery(new GetWalletBalanceForReturningStateTest('w-1')));

        $ecotone->run('async', ExecutionPollingMetadata::createWithTestingSetup(2));

        $this->assertSame(42, $ecotone->sendQuery(new GetWalletBalanceForReturningStateTest('w-1')));
        $this->assertSame(
            [1, 2, 3],
            array_map(
                static fn (MessageHeaders $headers): int => $headers->get(MessageHeaders::EVENT_AGGREGATE_VERSION),
                $ecotone->popRecordedEventHeaders(),
            ),
        );
    }

    public function test_a_command_mapping_a_target_version_it_does_not_carry_is_saved_after_the_version_read_with_the_events(): void
    {
        $ecotone = $this->bootstrap();
        $ecotone->sendCommand(new OpenWalletForReturningStateTest('w-1'));
        $ecotone->sendCommand(new DepositExpectingVersionForReturningStateTest('w-1', 10, null));
        $ecotone->sendCommand(new DepositExpectingVersionForReturningStateTest('w-1', 10, null));

        $this->assertSame(20, $ecotone->sendQuery(new GetWalletBalanceForReturningStateTest('w-1')));
        $this->assertSame(
            [1, 2, 3],
            array_map(
                static fn (MessageHeaders $headers): int => $headers->get(MessageHeaders::EVENT_AGGREGATE_VERSION),
                $ecotone->popRecordedEventHeaders(),
            ),
        );
    }

    public function test_a_readonly_event_sourced_saga_is_folded_by_the_state_each_apply_returns(): void
    {
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [RefundForReturningStateTest::class],
            enabledModules: [],
        );
        $ecotone->publishEvent(new RefundRequestedForReturningStateTest('r-1', 30));
        $ecotone->publishEvent(new RefundPartForReturningStateTest('r-1', 10));
        $ecotone->publishEvent(new RefundPartForReturningStateTest('r-1', 5));

        $this->assertSame(15, $ecotone->sendQuery(new GetRefundRemainderForReturningStateTest('r-1')));
    }

    public function test_an_apply_of_an_aggregate_returning_another_type_is_refused_naming_both_allowed_return_types(): void
    {
        $aggregate = new #[EventSourcingAggregate] class () {
            #[Identifier]
            public string $walletId = '';

            #[CommandHandler]
            public static function open(OpenWalletForReturningStateTest $command): array
            {
                return [new WalletOpenedForReturningStateTest($command->walletId)];
            }

            #[Apply]
            public function opened(WalletOpenedForReturningStateTest $event): int
            {
                return 1;
            }
        };

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('::opened is an #[Apply] method and must return either void, changing the object it is called on, or its own class (self, static or ' . $aggregate::class . '), returning the next state.');

        EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$aggregate::class],
            enabledModules: [],
        );
    }

    public function test_an_event_sourced_aggregate_without_a_version_property_is_told_both_ways_to_get_one(): void
    {
        $aggregate = new #[EventSourcingAggregate] class () {
            #[Identifier]
            public string $walletId = '';

            #[CommandHandler]
            public static function open(OpenWalletForReturningStateTest $command): array
            {
                return [new WalletOpenedForReturningStateTest($command->walletId)];
            }

            #[Apply]
            public function opened(WalletOpenedForReturningStateTest $event): void
            {
                $this->walletId = $event->walletId;
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Event Sourced aggregates are required to define version property. Make use of ' . WithAggregateVersioning::class . ' or implement your own, or make the class readonly with #[InitialState] and static #[Apply] methods returning the next state, which needs no version property.');

        EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$aggregate::class],
            enabledModules: [],
        );
    }

    public function test_an_initial_state_on_a_class_nothing_folds_is_refused(): void
    {
        $service = new class () {
            #[InitialState]
            public static function initialState(): self
            {
                return new self();
            }
        };

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('::initialState is an #[InitialState] method, but ' . $service::class . ' is neither an #[EventSourcingAggregate], an #[EventSourcingSaga] nor a #[DecisionModel], so nothing would ever call it. Remove #[InitialState], or mark the class with one of those attributes and give it static #[Apply] methods returning the next state.');

        EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$service::class],
            containerOrAvailableServices: [$service],
            enabledModules: [],
        );
    }

    public function test_an_initial_state_that_is_not_static_is_refused(): void
    {
        $this->expectInitialStateSignatureRefusal(NonStaticInitialStateForReturningStateTest::class);
    }

    public function test_an_initial_state_returning_another_type_is_refused(): void
    {
        $this->expectInitialStateSignatureRefusal(InitialStateReturningAnotherTypeForReturningStateTest::class);
    }

    public function test_an_initial_state_that_is_not_public_is_refused(): void
    {
        $this->expectInitialStateSignatureRefusal(PrivateInitialStateForReturningStateTest::class);
    }

    public function test_an_initial_state_without_any_apply_method_is_refused(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(InitialStateWithoutApplyForReturningStateTest::class . '::initialState is an #[InitialState] method, but ' . InitialStateWithoutApplyForReturningStateTest::class . ' has no #[Apply] method to continue from that state. Add static #[Apply] methods taking the event and the current state and returning the next state, or remove #[InitialState].');

        EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [InitialStateWithoutApplyForReturningStateTest::class],
            enabledModules: [],
        );
    }

    private function expectInitialStateSignatureRefusal(string $aggregateClass): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage($aggregateClass . '::initialState is an #[InitialState] method and must be public, static, take no parameters and return its own class: #[InitialState] public static function initialState(): self.');

        EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$aggregateClass],
            enabledModules: [],
        );
    }

    private function bootstrap(): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [WalletForReturningStateTest::class],
            enabledModules: [],
        );
    }
}

final readonly class OpenWalletForReturningStateTest
{
    public function __construct(public string $walletId)
    {
    }
}

final readonly class DepositForReturningStateTest
{
    public function __construct(
        public string $walletId,
        public int $amount,
    ) {
    }
}

final readonly class DepositTwiceForReturningStateTest
{
    public function __construct(
        public string $walletId,
        public int $amount,
    ) {
    }
}

final readonly class WithdrawForReturningStateTest
{
    public function __construct(
        public string $walletId,
        public int $amount,
    ) {
    }
}

final readonly class GetWalletBalanceForReturningStateTest
{
    public function __construct(public string $walletId)
    {
    }
}

final readonly class WalletOpenedForReturningStateTest
{
    public function __construct(public string $walletId)
    {
    }
}

final readonly class MoneyDepositedForReturningStateTest
{
    public function __construct(
        public string $walletId,
        public int $amount,
    ) {
    }
}

final readonly class MoneyWithdrawnForReturningStateTest
{
    public function __construct(
        public string $walletId,
        public int $amount,
    ) {
    }
}

/**
 * @internal
 */
final class InsufficientFundsForReturningStateTest extends RuntimeException
{
}

#[EventSourcingAggregate]
final readonly class WalletForReturningStateTest
{
    public function __construct(
        #[Identifier] public string $walletId,
        public int $balance,
    ) {
    }

    #[InitialState]
    public static function initialState(): self
    {
        return new self('', 0);
    }

    #[CommandHandler]
    public static function open(OpenWalletForReturningStateTest $command): array
    {
        return [new WalletOpenedForReturningStateTest($command->walletId)];
    }

    #[CommandHandler]
    public function deposit(DepositForReturningStateTest $command): array
    {
        return [new MoneyDepositedForReturningStateTest($this->walletId, $command->amount)];
    }

    #[CommandHandler]
    public function depositTwice(DepositTwiceForReturningStateTest $command): array
    {
        return [
            new MoneyDepositedForReturningStateTest($this->walletId, $command->amount),
            new MoneyDepositedForReturningStateTest($this->walletId, $command->amount),
        ];
    }

    #[Asynchronous('async')]
    #[CommandHandler(endpointId: 'wallet.depositLater')]
    public function depositLater(DepositLaterForReturningStateTest $command): array
    {
        return [new MoneyDepositedForReturningStateTest($this->walletId, $command->amount)];
    }

    #[CommandHandler]
    public function depositExpectingVersion(DepositExpectingVersionForReturningStateTest $command): array
    {
        return [new MoneyDepositedForReturningStateTest($this->walletId, $command->amount)];
    }

    #[CommandHandler]
    public function withdraw(WithdrawForReturningStateTest $command): array
    {
        if ($command->amount > $this->balance) {
            throw new InsufficientFundsForReturningStateTest();
        }

        return [new MoneyWithdrawnForReturningStateTest($this->walletId, $command->amount)];
    }

    #[QueryHandler]
    public function balance(GetWalletBalanceForReturningStateTest $query): int
    {
        return $this->balance;
    }

    #[Apply]
    public static function opened(WalletOpenedForReturningStateTest $event, self $state): self
    {
        return new self($event->walletId, 0);
    }

    #[Apply]
    public static function deposited(MoneyDepositedForReturningStateTest $event, self $state): self
    {
        return new self($state->walletId, $state->balance + $event->amount);
    }

    #[Apply]
    public static function withdrawn(MoneyWithdrawnForReturningStateTest $event, self $state): self
    {
        return new self($state->walletId, $state->balance - $event->amount);
    }
}

#[EventSourcingAggregate]
final readonly class VersionedWalletForReturningStateTest
{
    public function __construct(
        #[Identifier] public string $walletId,
        #[Version] public int $version,
    ) {
    }

    #[InitialState]
    public static function initialState(): self
    {
        return new self('', 0);
    }

    #[CommandHandler]
    public static function open(OpenWalletForReturningStateTest $command): array
    {
        return [new WalletOpenedForReturningStateTest($command->walletId)];
    }

    #[Apply]
    public static function opened(WalletOpenedForReturningStateTest $event, self $state): self
    {
        return new self($event->walletId, 0);
    }
}

#[EventSourcingAggregate]
final readonly class WalletReadingRevisionForReturningStateTest
{
    public function __construct(
        #[Identifier] public string $walletId,
        public int $openedWithRevision,
    ) {
    }

    #[InitialState]
    public static function initialState(): self
    {
        return new self('', 0);
    }

    #[CommandHandler]
    public static function open(OpenWalletForReturningStateTest $command): array
    {
        return [new WalletOpenedForReturningStateTest($command->walletId)];
    }

    #[Apply]
    public static function opened(
        WalletOpenedForReturningStateTest $event,
        self $state,
        #[Header(MessageHeaders::REVISION)] int $revision,
    ): self {
        return new self($event->walletId, $revision);
    }
}

final readonly class DepositLaterForReturningStateTest
{
    public function __construct(
        public string $walletId,
        public int $amount,
    ) {
    }
}

final readonly class DepositExpectingVersionForReturningStateTest
{
    public function __construct(
        public string $walletId,
        public int $amount,
        #[TargetVersion] public ?int $expectedVersion,
    ) {
    }
}

final readonly class RefundRequestedForReturningStateTest
{
    public function __construct(
        public string $refundId,
        public int $amount,
    ) {
    }
}

final readonly class RefundPartForReturningStateTest
{
    public function __construct(
        public string $refundId,
        public int $amount,
    ) {
    }
}

final readonly class RefundStartedForReturningStateTest
{
    public function __construct(
        public string $refundId,
        public int $amount,
    ) {
    }
}

final readonly class RefundPartPaidForReturningStateTest
{
    public function __construct(
        public string $refundId,
        public int $amount,
    ) {
    }
}

final readonly class GetRefundRemainderForReturningStateTest
{
    public function __construct(public string $refundId)
    {
    }
}

#[EventSourcingSaga]
final readonly class RefundForReturningStateTest
{
    public function __construct(
        #[Identifier] public string $refundId,
        public int $remainder,
    ) {
    }

    #[InitialState]
    public static function initialState(): self
    {
        return new self('', 0);
    }

    #[EventHandler]
    public static function start(RefundRequestedForReturningStateTest $event): array
    {
        return [new RefundStartedForReturningStateTest($event->refundId, $event->amount)];
    }

    #[EventHandler]
    public function payPart(RefundPartForReturningStateTest $event): array
    {
        return [new RefundPartPaidForReturningStateTest($this->refundId, $event->amount)];
    }

    #[QueryHandler]
    public function remainder(GetRefundRemainderForReturningStateTest $query): int
    {
        return $this->remainder;
    }

    #[Apply]
    public static function started(RefundStartedForReturningStateTest $event, self $state): self
    {
        return new self($event->refundId, $event->amount);
    }

    #[Apply]
    public static function partPaid(RefundPartPaidForReturningStateTest $event, self $state): self
    {
        return new self($state->refundId, $state->remainder - $event->amount);
    }
}

#[EventSourcingAggregate]
final readonly class NonStaticInitialStateForReturningStateTest
{
    public function __construct(#[Identifier] public string $walletId = '')
    {
    }

    #[InitialState]
    public function initialState(): self
    {
        return new self();
    }

    #[Apply]
    public static function opened(WalletOpenedForReturningStateTest $event, self $state): self
    {
        return new self($event->walletId);
    }
}

#[EventSourcingAggregate]
final readonly class InitialStateReturningAnotherTypeForReturningStateTest
{
    public function __construct(#[Identifier] public string $walletId = '')
    {
    }

    #[InitialState]
    public static function initialState(): string
    {
        return '';
    }

    #[Apply]
    public static function opened(WalletOpenedForReturningStateTest $event, self $state): self
    {
        return new self($event->walletId);
    }
}

#[EventSourcingAggregate]
final readonly class PrivateInitialStateForReturningStateTest
{
    public function __construct(#[Identifier] public string $walletId = '')
    {
    }

    #[InitialState]
    private static function initialState(): self
    {
        return new self();
    }

    #[Apply]
    public static function opened(WalletOpenedForReturningStateTest $event, self $state): self
    {
        return new self($event->walletId);
    }
}

#[EventSourcingAggregate]
final readonly class InitialStateWithoutApplyForReturningStateTest
{
    public function __construct(#[Identifier] public string $walletId = '')
    {
    }

    #[InitialState]
    public static function initialState(): self
    {
        return new self();
    }
}
