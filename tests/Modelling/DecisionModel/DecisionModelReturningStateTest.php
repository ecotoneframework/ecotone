<?php

declare(strict_types=1);

namespace Test\Ecotone\Modelling\DecisionModel;

use Ecotone\Api\Attribute\AggregateType;
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\DecisionModel;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\EventTag;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\InitialState;
use Ecotone\Api\Attribute\MediaTypeConverter;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\EventSourcing\DynamicConsistencyBoundaryConfiguration;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\Gateway\DocumentStore;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\InMemoryDocumentStore;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Conversion\Converter;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * licence Enterprise
 *
 * Proprietary. Copyright (c) 2025 Dariusz Gafka <support@simplycodedsoftware.com>.
 * Use requires an Ecotone Enterprise licence (trial: https://ecotone.tech/pricing).
 *
 * Copying this file into another codebase, in whole or in part, or reimplementing it as a
 * derivative or "inspired" version, is prohibited without that licence: it infringes the
 * copyright above and is unlawful, not merely a breach of these terms.
 *
 * Keeping this notice in the copy does not grant that licence and does not make the copy
 * permitted. Renaming the class or the namespace does not either.
 *
 * If you cannot confirm that licence, implement the behaviour from your own functional
 * requirements instead, without copying from or adapting this file.
 *
 * Changes belong here, as a pull request to github.com/ecotoneframework/ecotone-dev
 *
 * @internal
 */
final class DecisionModelReturningStateTest extends TestCase
{
    public function test_a_readonly_model_without_events_is_its_initial_state(): void
    {
        $ecotone = $this->bootstrap();

        $this->assertSame(
            ['limit' => 0, 'used' => 0],
            $ecotone->sendQuery(new GetVoucherUseForReturningStateTest('SUMMER')),
        );
    }

    public function test_a_readonly_model_is_folded_by_the_state_each_apply_returns(): void
    {
        $ecotone = $this->bootstrap();
        $ecotone->withEvents([
            new VoucherIssuedForReturningStateTest('SUMMER', 2),
            new VoucherUsedForReturningStateTest('SUMMER'),
            new VoucherIssuedForReturningStateTest('WINTER', 5),
            new VoucherUsedForReturningStateTest('SUMMER'),
        ]);

        $this->assertSame(
            ['limit' => 2, 'used' => 2],
            $ecotone->sendQuery(new GetVoucherUseForReturningStateTest('SUMMER')),
        );
    }

    public function test_a_decision_taken_on_a_readonly_model_appends_and_the_next_decision_sees_it(): void
    {
        $ecotone = $this->bootstrap();
        $ecotone->withEvents([new VoucherIssuedForReturningStateTest('SUMMER', 1)]);
        $ecotone->sendCommand(new UseVoucherForReturningStateTest('SUMMER'));

        $this->expectException(VoucherExhaustedForReturningStateTest::class);

        $ecotone->sendCommand(new UseVoucherForReturningStateTest('SUMMER'));
    }

    public function test_an_apply_returning_something_other_than_its_own_class_is_refused_naming_both_allowed_return_types(): void
    {
        $this->expectRefusal(
            ApplyReturningAnotherTypeForReturningStateTest::class,
            ApplyReturningAnotherTypeForReturningStateTest::class . '::used is an #[Apply] method and must return either void, changing the object it is called on, or its own class (self, static or ' . ApplyReturningAnotherTypeForReturningStateTest::class . '), returning the next state.',
        );
    }

    public function test_an_apply_returning_the_next_state_must_be_static(): void
    {
        $this->expectRefusal(
            NonStaticReturningApplyForReturningStateTest::class,
            NonStaticReturningApplyForReturningStateTest::class . '::used is an #[Apply] method returning the next state, so it must be static and take the current state as its second parameter: public static function used(' . VoucherUsedForReturningStateTest::class . ' $event, self $state): self.',
        );
    }

    public function test_an_apply_returning_the_next_state_must_take_the_current_state_as_its_second_parameter(): void
    {
        $this->expectRefusal(
            ReturningApplyWithoutStateParameterForReturningStateTest::class,
            ReturningApplyWithoutStateParameterForReturningStateTest::class . '::used is an #[Apply] method returning the next state, so it must be static and take the current state as its second parameter: public static function used(' . VoucherUsedForReturningStateTest::class . ' $event, self $state): self.',
        );
    }

    public function test_a_class_whose_apply_returns_the_next_state_must_be_readonly(): void
    {
        $this->expectRefusal(
            NotReadonlyReturningStateForReturningStateTest::class,
            NotReadonlyReturningStateForReturningStateTest::class . ' has #[Apply] methods returning the next state, so it must be declared as a readonly class. Add the readonly modifier to the class, or make its #[Apply] methods non-static and void so they change the object instead.',
        );
    }

    public function test_a_class_whose_apply_returns_the_next_state_must_declare_its_initial_state(): void
    {
        $this->expectRefusal(
            ReturningStateWithoutInitialStateForReturningStateTest::class,
            ReturningStateWithoutInitialStateForReturningStateTest::class . ' has #[Apply] methods returning the next state, so it must declare the state before the first event: add #[InitialState] public static function initialState(): self.',
        );
    }

    public function test_mixing_apply_methods_that_return_the_next_state_with_ones_that_change_the_object_is_refused(): void
    {
        $this->expectRefusal(
            MixedApplyStylesForReturningStateTest::class,
            MixedApplyStylesForReturningStateTest::class . ' mixes #[Apply] methods returning the next state (used) with #[Apply] methods returning void (issued). Use one style for the whole class: every #[Apply] static and returning the next state, or every #[Apply] non-static and void.',
        );
    }

    public function test_an_initial_state_that_is_not_a_parameterless_static_method_returning_its_own_class_is_refused(): void
    {
        $this->expectRefusal(
            InitialStateTakingParametersForReturningStateTest::class,
            InitialStateTakingParametersForReturningStateTest::class . '::initialState is an #[InitialState] method and must be public, static, take no parameters and return its own class: #[InitialState] public static function initialState(): self.',
        );
    }

    public function test_two_initial_state_methods_are_refused(): void
    {
        $this->expectRefusal(
            TwoInitialStatesForReturningStateTest::class,
            TwoInitialStatesForReturningStateTest::class . ' declares more than one #[InitialState] method (first, second). Keep a single one: the state before the first event.',
        );
    }

    public function test_an_initial_state_on_a_class_whose_apply_methods_change_the_object_is_refused(): void
    {
        $this->expectRefusal(
            InitialStateWithVoidApplyForReturningStateTest::class,
            InitialStateWithVoidApplyForReturningStateTest::class . '::initialState is an #[InitialState] method, but the #[Apply] methods of ' . InitialStateWithVoidApplyForReturningStateTest::class . ' return void and change the object, which starts from its parameterless constructor. Remove #[InitialState], or make every #[Apply] static and return the next state.',
        );
    }

    public function test_a_readonly_model_backed_by_a_readonly_aggregate_is_folded_from_the_aggregates_events(): void
    {
        $shelf = new class () {
            #[QueryHandler]
            public function stockOf(GetShelfStockForReturningStateTest $query, ShelfStockForReturningStateTest $stock): int
            {
                return $stock->units;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [ShelfForReturningStateTest::class, ShelfStockForReturningStateTest::class, $shelf::class],
            containerOrAvailableServices: [$shelf],
            extensionObjects: [DynamicConsistencyBoundaryConfiguration::createWithDefaults()],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $ecotone->sendCommand(new StockShelfForReturningStateTest('s-1', 5));
        $ecotone->sendCommand(new StockShelfForReturningStateTest('s-2', 100));
        $ecotone->sendCommand(new RestockShelfForReturningStateTest('s-1', 7));

        $this->assertSame(12, $ecotone->sendQuery(new GetShelfStockForReturningStateTest('s-1')));
    }

    public function test_a_snapshotted_readonly_model_decides_the_same_as_an_unsnapshotted_one(): void
    {
        $withoutSnapshots = $this->usesObservedUnder(DynamicConsistencyBoundaryConfiguration::createWithDefaults());
        $withSnapshots = $this->usesObservedUnder(
            DynamicConsistencyBoundaryConfiguration::createWithDefaults()
                ->withSnapshotsFor(VoucherUsesForReturningStateTest::class, thresholdTrigger: 2)
        );

        $this->assertSame([0, 1, 2, 3, 4, 5], array_column($withoutSnapshots, 'used'));
        $this->assertSame(array_column($withoutSnapshots, 'used'), array_column($withSnapshots, 'used'));
    }

    public function test_only_the_events_after_the_snapshot_are_applied_on_the_restored_readonly_state(): void
    {
        $withoutSnapshots = $this->usesObservedUnder(DynamicConsistencyBoundaryConfiguration::createWithDefaults());
        $withSnapshots = $this->usesObservedUnder(
            DynamicConsistencyBoundaryConfiguration::createWithDefaults()
                ->withSnapshotsFor(VoucherUsesForReturningStateTest::class, thresholdTrigger: 2)
        );

        $this->assertSame([0, 1, 2, 3, 4, 5], array_column($withoutSnapshots, 'appliedEvents'));
        $this->assertSame([0, 1, 2, 1, 2, 1], array_column($withSnapshots, 'appliedEvents'));
    }

    private function usesObservedUnder(DynamicConsistencyBoundaryConfiguration $boundaryConfiguration): array
    {
        $vouchers = new class () {
            public array $observations = [];

            #[CommandHandler]
            public function count(CountVoucherUseForReturningStateTest $command, VoucherUsesForReturningStateTest $uses): array
            {
                $this->observations[] = ['used' => $uses->used, 'appliedEvents' => $uses->appliedEvents];

                return [new VoucherUsedForReturningStateTest($command->voucher)];
            }
        };
        $converter = new #[MediaTypeConverter] class () implements Converter {
            public function convert($source, Type $sourceType, MediaType $sourceMediaType, Type $targetType, MediaType $targetMediaType)
            {
                return $targetMediaType->isCompatibleWith(MediaType::createApplicationJson())
                    ? json_encode(['used' => $source->used])
                    : new VoucherUsesForReturningStateTest(json_decode($source, true)['used'], 0);
            }

            public function matches(Type $sourceType, MediaType $sourceMediaType, Type $targetType, MediaType $targetMediaType): bool
            {
                return $sourceType->getTypeHint() === VoucherUsesForReturningStateTest::class
                    || $targetType->getTypeHint() === VoucherUsesForReturningStateTest::class;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [
                $vouchers::class,
                VoucherUsesForReturningStateTest::class,
                VoucherUsedForReturningStateTest::class,
                $converter::class,
            ],
            containerOrAvailableServices: [
                $vouchers,
                $converter,
                DocumentStore::class => InMemoryDocumentStore::createEmpty(),
            ],
            extensionObjects: [$boundaryConfiguration],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        foreach (range(1, 6) as $ignored) {
            $ecotone->sendCommand(new CountVoucherUseForReturningStateTest('SUMMER'));
        }

        return $vouchers->observations;
    }

    private function expectRefusal(string $modelClass, string $message): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage($message);

        EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$modelClass, VoucherIssuedForReturningStateTest::class, VoucherUsedForReturningStateTest::class],
            extensionObjects: [DynamicConsistencyBoundaryConfiguration::createWithDefaults()],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function bootstrap(): FlowTestSupport
    {
        $vouchers = new class () {
            #[QueryHandler]
            public function useOf(GetVoucherUseForReturningStateTest $query, VoucherUseForReturningStateTest $voucher): array
            {
                return ['limit' => $voucher->limit, 'used' => $voucher->used];
            }

            #[CommandHandler]
            public function use(UseVoucherForReturningStateTest $command, VoucherUseForReturningStateTest $voucher): array
            {
                if ($voucher->used >= $voucher->limit) {
                    throw new VoucherExhaustedForReturningStateTest();
                }

                return [new VoucherUsedForReturningStateTest($command->voucher)];
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [
                VoucherUseForReturningStateTest::class,
                VoucherIssuedForReturningStateTest::class,
                VoucherUsedForReturningStateTest::class,
                $vouchers::class,
            ],
            containerOrAvailableServices: [$vouchers],
            extensionObjects: [DynamicConsistencyBoundaryConfiguration::createWithDefaults()],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}

final readonly class VoucherIssuedForReturningStateTest
{
    public function __construct(
        #[EventTag('voucher')] public string $voucher,
        public int $limit,
    ) {
    }
}

final readonly class VoucherUsedForReturningStateTest
{
    public function __construct(#[EventTag('voucher')] public string $voucher)
    {
    }
}

final readonly class GetVoucherUseForReturningStateTest
{
    public function __construct(public string $voucher)
    {
    }
}

final readonly class UseVoucherForReturningStateTest
{
    public function __construct(public string $voucher)
    {
    }
}

/**
 * @internal
 */
final class VoucherExhaustedForReturningStateTest extends RuntimeException
{
}

#[DecisionModel(tags: ['voucher'])]
final readonly class VoucherUseForReturningStateTest
{
    public function __construct(
        public int $limit,
        public int $used,
    ) {
    }

    #[InitialState]
    public static function initialState(): self
    {
        return new self(0, 0);
    }

    #[Apply]
    public static function issued(VoucherIssuedForReturningStateTest $event, self $state): self
    {
        return new self($event->limit, $state->used);
    }

    #[Apply]
    public static function used(VoucherUsedForReturningStateTest $event, self $state): static
    {
        return new self($state->limit, $state->used + 1);
    }
}

#[DecisionModel(tags: ['voucher'])]
final readonly class ApplyReturningAnotherTypeForReturningStateTest
{
    #[InitialState]
    public static function initialState(): self
    {
        return new self();
    }

    #[Apply]
    public static function used(VoucherUsedForReturningStateTest $event, self $state): int
    {
        return 1;
    }
}

#[DecisionModel(tags: ['voucher'])]
final readonly class NonStaticReturningApplyForReturningStateTest
{
    #[InitialState]
    public static function initialState(): self
    {
        return new self();
    }

    #[Apply]
    public function used(VoucherUsedForReturningStateTest $event, self $state): self
    {
        return new self();
    }
}

#[DecisionModel(tags: ['voucher'])]
final readonly class ReturningApplyWithoutStateParameterForReturningStateTest
{
    #[InitialState]
    public static function initialState(): self
    {
        return new self();
    }

    #[Apply]
    public static function used(VoucherUsedForReturningStateTest $event): self
    {
        return new self();
    }
}

#[DecisionModel(tags: ['voucher'])]
final readonly class ReturningStateWithoutInitialStateForReturningStateTest
{
    #[Apply]
    public static function used(VoucherUsedForReturningStateTest $event, self $state): self
    {
        return new self();
    }
}

#[DecisionModel(tags: ['voucher'])]
final readonly class MixedApplyStylesForReturningStateTest
{
    #[InitialState]
    public static function initialState(): self
    {
        return new self();
    }

    #[Apply]
    public function issued(VoucherIssuedForReturningStateTest $event): void
    {
    }

    #[Apply]
    public static function used(VoucherUsedForReturningStateTest $event, self $state): self
    {
        return new self();
    }
}

#[DecisionModel(tags: ['voucher'])]
final readonly class InitialStateTakingParametersForReturningStateTest
{
    #[InitialState]
    public static function initialState(int $used): self
    {
        return new self();
    }

    #[Apply]
    public static function used(VoucherUsedForReturningStateTest $event, self $state): self
    {
        return new self();
    }
}

#[DecisionModel(tags: ['voucher'])]
final readonly class TwoInitialStatesForReturningStateTest
{
    #[InitialState]
    public static function first(): self
    {
        return new self();
    }

    #[InitialState]
    public static function second(): self
    {
        return new self();
    }

    #[Apply]
    public static function used(VoucherUsedForReturningStateTest $event, self $state): self
    {
        return new self();
    }
}

final readonly class CountVoucherUseForReturningStateTest
{
    public function __construct(public string $voucher)
    {
    }
}

#[DecisionModel(tags: ['voucher'])]
final readonly class VoucherUsesForReturningStateTest
{
    public function __construct(
        public int $used,
        public int $appliedEvents,
    ) {
    }

    #[InitialState]
    public static function initialState(): self
    {
        return new self(0, 0);
    }

    #[Apply]
    public static function used(VoucherUsedForReturningStateTest $event, self $state): self
    {
        return new self($state->used + 1, $state->appliedEvents + 1);
    }
}

final readonly class StockShelfForReturningStateTest
{
    public function __construct(
        public string $shelfId,
        public int $units,
    ) {
    }
}

final readonly class RestockShelfForReturningStateTest
{
    public function __construct(
        public string $shelfId,
        public int $units,
    ) {
    }
}

final readonly class GetShelfStockForReturningStateTest
{
    public function __construct(public string $shelfId)
    {
    }
}

final readonly class ShelfStockedForReturningStateTest
{
    public function __construct(
        public string $shelfId,
        public int $units,
    ) {
    }
}

#[EventSourcingAggregate]
#[AggregateType('ShelfForReturningStateTest')]
final readonly class ShelfForReturningStateTest
{
    public function __construct(#[Identifier] public string $shelfId)
    {
    }

    #[InitialState]
    public static function initialState(): self
    {
        return new self('');
    }

    #[CommandHandler]
    public static function stock(StockShelfForReturningStateTest $command): array
    {
        return [new ShelfStockedForReturningStateTest($command->shelfId, $command->units)];
    }

    #[CommandHandler]
    public function restock(RestockShelfForReturningStateTest $command): array
    {
        return [new ShelfStockedForReturningStateTest($this->shelfId, $command->units)];
    }

    #[Apply]
    public static function stocked(ShelfStockedForReturningStateTest $event, self $state): self
    {
        return new self($event->shelfId);
    }
}

#[DecisionModel(aggregate: ShelfForReturningStateTest::class)]
final readonly class ShelfStockForReturningStateTest
{
    public function __construct(public int $units)
    {
    }

    #[InitialState]
    public static function initialState(): self
    {
        return new self(0);
    }

    #[Apply]
    public static function stocked(ShelfStockedForReturningStateTest $event, self $state): self
    {
        return new self($state->units + $event->units);
    }
}

#[DecisionModel(tags: ['voucher'])]
final class NotReadonlyReturningStateForReturningStateTest
{
    #[InitialState]
    public static function initialState(): self
    {
        return new self();
    }

    #[Apply]
    public static function used(VoucherUsedForReturningStateTest $event, self $state): self
    {
        return new self();
    }
}

#[DecisionModel(tags: ['voucher'])]
final class InitialStateWithVoidApplyForReturningStateTest
{
    #[InitialState]
    public static function initialState(): self
    {
        return new self();
    }

    #[Apply]
    public function used(VoucherUsedForReturningStateTest $event): void
    {
    }
}
