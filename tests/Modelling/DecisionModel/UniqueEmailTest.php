<?php

declare(strict_types=1);

namespace Test\Ecotone\Modelling\DecisionModel;

use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\DecisionModel;
use Ecotone\Api\Attribute\EventTag;
use Ecotone\Api\Attribute\Fetch;
use Ecotone\Api\EventSourcing\DecisionModelConcurrencyException;
use Ecotone\Api\EventSourcing\DynamicConsistencyBoundaryConfiguration;
use Ecotone\Api\EventSourcing\EventCriteria;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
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
final class UniqueEmailTest extends TestCase
{
    private object $accounts;

    public function test_an_email_no_account_holds_is_registered(): void
    {
        $ecotone = $this->bootstrap();

        $ecotone->sendCommand(new RegisterAccountForUniqueEmailTest('account-1', 'ada@example.com'));

        $this->assertSame([['registered', 'account-1']], $this->historyOf($ecotone, 'ada@example.com'));
    }

    public function test_registering_an_email_another_account_holds_is_refused(): void
    {
        $ecotone = $this->bootstrap();
        $ecotone->sendCommand(new RegisterAccountForUniqueEmailTest('account-1', 'ada@example.com'));

        try {
            $ecotone->sendCommand(new RegisterAccountForUniqueEmailTest('account-2', 'ada@example.com'));
            $this->fail();
        } catch (EmailAlreadyTakenForUniqueEmailTest) {
        }

        $this->assertSame([['registered', 'account-1']], $this->historyOf($ecotone, 'ada@example.com'));
    }

    public function test_an_email_differing_only_in_letter_case_and_surrounding_whitespace_is_the_same_email(): void
    {
        $ecotone = $this->bootstrap();
        $ecotone->sendCommand(new RegisterAccountForUniqueEmailTest('account-1', 'ada@example.com'));

        $this->expectException(EmailAlreadyTakenForUniqueEmailTest::class);

        $ecotone->sendCommand(new RegisterAccountForUniqueEmailTest('account-2', ' Ada@Example.COM '));
    }

    public function test_deciding_a_free_email_folds_no_event_of_the_other_registered_accounts(): void
    {
        $ecotone = $this->bootstrap();
        $ecotone->withEvents($this->registrationsOfOtherAccounts(200));

        $ecotone->sendCommand(new RegisterAccountForUniqueEmailTest('account-ada', 'ada@example.com'));

        $this->assertSame([], $this->foldedAccountIdsOfLastDecision($ecotone));
    }

    public function test_deciding_a_taken_email_folds_only_the_events_of_that_email_among_the_other_registered_accounts(): void
    {
        $ecotone = $this->bootstrap();
        $ecotone->withEvents($this->registrationsOfOtherAccounts(200));
        $ecotone->sendCommand(new RegisterAccountForUniqueEmailTest('account-ada', 'ada@example.com'));
        $ecotone->sendCommand(new CloseAccountForUniqueEmailTest('account-ada', 'ada@example.com'));

        $ecotone->sendCommand(new RegisterAccountForUniqueEmailTest('account-grace', 'ada@example.com'));

        $this->assertSame(['account-ada', 'account-ada'], $this->foldedAccountIdsOfLastDecision($ecotone));
    }

    public function test_a_registration_of_the_same_email_landing_mid_decision_conflicts(): void
    {
        $ecotone = $this->bootstrap();

        try {
            $ecotone->sendCommand(new RegisterAccountWhileAnotherRegistrationLandsForUniqueEmailTest(
                'account-1',
                'ada@example.com',
                new RegisterAccountForUniqueEmailTest('account-2', 'ada@example.com'),
            ));
            $this->fail();
        } catch (DecisionModelConcurrencyException $exception) {
            $this->assertStringContainsString('on tag email:' . EmailKeyForUniqueEmailTest::of('ada@example.com'), $exception->getMessage());
            $this->assertStringContainsString('while deciding ' . EmailAvailabilityForUniqueEmailTest::class, $exception->getMessage());
        }

        $this->assertSame([['registered', 'account-2']], $this->historyOf($ecotone, 'ada@example.com'));
    }

    public function test_a_registration_of_another_email_landing_mid_decision_does_not_conflict(): void
    {
        $ecotone = $this->bootstrap();

        $ecotone->sendCommand(new RegisterAccountWhileAnotherRegistrationLandsForUniqueEmailTest(
            'account-1',
            'ada@example.com',
            new RegisterAccountForUniqueEmailTest('account-2', 'grace@example.com'),
        ));

        $this->assertSame([['registered', 'account-1']], $this->historyOf($ecotone, 'ada@example.com'));
        $this->assertSame([['registered', 'account-2']], $this->historyOf($ecotone, 'grace@example.com'));
    }

    public function test_the_email_of_a_closed_account_can_be_registered_again(): void
    {
        $ecotone = $this->bootstrap();
        $ecotone->sendCommand(new RegisterAccountForUniqueEmailTest('account-1', 'ada@example.com'));
        $ecotone->sendCommand(new CloseAccountForUniqueEmailTest('account-1', 'ada@example.com'));

        $ecotone->sendCommand(new RegisterAccountForUniqueEmailTest('account-2', 'ada@example.com'));

        $this->assertSame(
            [['registered', 'account-1'], ['closed', 'account-1'], ['registered', 'account-2']],
            $this->historyOf($ecotone, 'ada@example.com'),
        );
    }

    public function test_changing_to_an_email_another_account_holds_is_refused(): void
    {
        $ecotone = $this->bootstrap();
        $ecotone->sendCommand(new RegisterAccountForUniqueEmailTest('account-1', 'ada@example.com'));
        $ecotone->sendCommand(new RegisterAccountForUniqueEmailTest('account-2', 'grace@example.com'));

        try {
            $ecotone->sendCommand(new ChangeEmailForUniqueEmailTest('account-2', 'grace@example.com', 'ada@example.com'));
            $this->fail();
        } catch (EmailAlreadyTakenForUniqueEmailTest) {
        }

        $this->assertSame([['registered', 'account-1']], $this->historyOf($ecotone, 'ada@example.com'));
        $this->assertSame([['registered', 'account-2']], $this->historyOf($ecotone, 'grace@example.com'));
    }

    public function test_a_changed_email_frees_the_previous_one_and_takes_the_new_one(): void
    {
        $ecotone = $this->bootstrap();
        $ecotone->sendCommand(new RegisterAccountForUniqueEmailTest('account-1', 'ada@example.com'));
        $ecotone->sendCommand(new ChangeEmailForUniqueEmailTest('account-1', 'ada@example.com', 'ada@lovelace.dev'));

        $ecotone->sendCommand(new RegisterAccountForUniqueEmailTest('account-2', 'ada@example.com'));

        $this->assertSame(
            [['registered', 'account-1'], ['released', 'account-1'], ['registered', 'account-2']],
            $this->historyOf($ecotone, 'ada@example.com'),
        );
        $this->expectException(EmailAlreadyTakenForUniqueEmailTest::class);

        $ecotone->sendCommand(new RegisterAccountForUniqueEmailTest('account-3', 'ada@lovelace.dev'));
    }

    public function test_an_account_cannot_change_an_email_it_does_not_hold(): void
    {
        $ecotone = $this->bootstrap();
        $ecotone->sendCommand(new RegisterAccountForUniqueEmailTest('account-1', 'ada@example.com'));

        $this->expectException(EmailNotHeldByAccountForUniqueEmailTest::class);

        $ecotone->sendCommand(new ChangeEmailForUniqueEmailTest('account-2', 'ada@example.com', 'grace@example.com'));
    }

    private function registrationsOfOtherAccounts(int $count): array
    {
        $registrations = [];
        for ($number = 1; $number <= $count; $number++) {
            $registrations[] = new AccountRegisteredForUniqueEmailTest("account-{$number}", "user-{$number}@example.com");
        }

        return $registrations;
    }

    private function foldedAccountIdsOfLastDecision(FlowTestSupport $ecotone): array
    {
        return $this->accounts->foldedAccountIdsOfLastDecision;
    }

    private function historyOf(FlowTestSupport $ecotone, string $email): array
    {
        $events = $ecotone->getGateway(EventStore::class)
            ->loadByCriteria(EventCriteria::tag('email', EmailKeyForUniqueEmailTest::of($email)))
            ->events;

        return array_map(
            static fn (object $event): array => [$event->getPayload()::WHAT_HAPPENED, $event->getPayload()->accountId],
            $events,
        );
    }

    private function bootstrap(): FlowTestSupport
    {
        $this->accounts = new class () {
            public array $foldedAccountIdsOfLastDecision = [];

            #[CommandHandler]
            public function register(
                RegisterAccountForUniqueEmailTest $command,
                #[Fetch('payload.emailKey()')] EmailAvailabilityForUniqueEmailTest $availability,
            ): array {
                $this->foldedAccountIdsOfLastDecision = $availability->foldedAccountIds();

                if ($availability->isTaken()) {
                    throw new EmailAlreadyTakenForUniqueEmailTest();
                }

                return [new AccountRegisteredForUniqueEmailTest($command->accountId, $command->email)];
            }

            #[CommandHandler]
            public function registerWhileAnotherRegistrationLands(
                RegisterAccountWhileAnotherRegistrationLandsForUniqueEmailTest $command,
                #[Fetch('payload.emailKey()')] EmailAvailabilityForUniqueEmailTest $availability,
                CommandBus $commandBus,
            ): array {
                if ($availability->isTaken()) {
                    throw new EmailAlreadyTakenForUniqueEmailTest();
                }

                $commandBus->send($command->registrationLandingMidDecision);

                return [new AccountRegisteredForUniqueEmailTest($command->accountId, $command->email)];
            }

            #[CommandHandler]
            public function close(
                CloseAccountForUniqueEmailTest $command,
                #[Fetch('payload.emailKey()')] EmailAvailabilityForUniqueEmailTest $availability,
            ): array {
                if (! $availability->isHeldBy($command->accountId)) {
                    throw new EmailNotHeldByAccountForUniqueEmailTest();
                }

                return [new AccountClosedForUniqueEmailTest($command->accountId, $command->email)];
            }

            #[CommandHandler]
            public function changeEmail(
                ChangeEmailForUniqueEmailTest $command,
                #[Fetch('payload.currentEmailKey()')] EmailAvailabilityForUniqueEmailTest $current,
                #[Fetch('payload.newEmailKey()')] EmailAvailabilityForUniqueEmailTest $new,
            ): array {
                if (! $current->isHeldBy($command->accountId)) {
                    throw new EmailNotHeldByAccountForUniqueEmailTest();
                }

                if ($new->isTaken()) {
                    throw new EmailAlreadyTakenForUniqueEmailTest();
                }

                return [
                    new EmailReleasedForUniqueEmailTest($command->accountId, $command->currentEmail),
                    new EmailClaimedForUniqueEmailTest($command->accountId, $command->newEmail),
                ];
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [
                AccountRegisteredForUniqueEmailTest::class,
                AccountClosedForUniqueEmailTest::class,
                EmailReleasedForUniqueEmailTest::class,
                EmailClaimedForUniqueEmailTest::class,
                EmailAvailabilityForUniqueEmailTest::class,
                $this->accounts::class,
            ],
            containerOrAvailableServices: [$this->accounts],
            extensionObjects: [DynamicConsistencyBoundaryConfiguration::createWithDefaults()],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}

final class EmailKeyForUniqueEmailTest
{
    public static function of(string $email): string
    {
        return hash('sha256', mb_strtolower(trim($email)));
    }
}

final readonly class RegisterAccountForUniqueEmailTest
{
    public function __construct(
        public string $accountId,
        public string $email,
    ) {
    }

    public function emailKey(): string
    {
        return EmailKeyForUniqueEmailTest::of($this->email);
    }
}

final readonly class RegisterAccountWhileAnotherRegistrationLandsForUniqueEmailTest
{
    public function __construct(
        public string $accountId,
        public string $email,
        public RegisterAccountForUniqueEmailTest $registrationLandingMidDecision,
    ) {
    }

    public function emailKey(): string
    {
        return EmailKeyForUniqueEmailTest::of($this->email);
    }
}

final readonly class CloseAccountForUniqueEmailTest
{
    public function __construct(
        public string $accountId,
        public string $email,
    ) {
    }

    public function emailKey(): string
    {
        return EmailKeyForUniqueEmailTest::of($this->email);
    }
}

final readonly class ChangeEmailForUniqueEmailTest
{
    public function __construct(
        public string $accountId,
        public string $currentEmail,
        public string $newEmail,
    ) {
    }

    public function currentEmailKey(): string
    {
        return EmailKeyForUniqueEmailTest::of($this->currentEmail);
    }

    public function newEmailKey(): string
    {
        return EmailKeyForUniqueEmailTest::of($this->newEmail);
    }
}

final readonly class AccountRegisteredForUniqueEmailTest
{
    public const WHAT_HAPPENED = 'registered';

    public function __construct(
        public string $accountId,
        public string $email,
    ) {
    }

    #[EventTag('email')]
    public function emailKey(): string
    {
        return EmailKeyForUniqueEmailTest::of($this->email);
    }
}

final readonly class AccountClosedForUniqueEmailTest
{
    public const WHAT_HAPPENED = 'closed';

    public function __construct(
        public string $accountId,
        public string $email,
    ) {
    }

    #[EventTag('email')]
    public function emailKey(): string
    {
        return EmailKeyForUniqueEmailTest::of($this->email);
    }
}

final readonly class EmailReleasedForUniqueEmailTest
{
    public const WHAT_HAPPENED = 'released';

    public function __construct(
        public string $accountId,
        public string $email,
    ) {
    }

    #[EventTag('email')]
    public function emailKey(): string
    {
        return EmailKeyForUniqueEmailTest::of($this->email);
    }
}

final readonly class EmailClaimedForUniqueEmailTest
{
    public const WHAT_HAPPENED = 'claimed';

    public function __construct(
        public string $accountId,
        public string $email,
    ) {
    }

    #[EventTag('email')]
    public function emailKey(): string
    {
        return EmailKeyForUniqueEmailTest::of($this->email);
    }
}

/**
 * @internal
 */
final class EmailAlreadyTakenForUniqueEmailTest extends RuntimeException
{
}

/**
 * @internal
 */
final class EmailNotHeldByAccountForUniqueEmailTest extends RuntimeException
{
}

#[DecisionModel(tags: ['email'])]
final class EmailAvailabilityForUniqueEmailTest
{
    private ?string $heldByAccountId = null;

    private array $foldedAccountIds = [];

    #[Apply]
    public function registered(AccountRegisteredForUniqueEmailTest $event): void
    {
        $this->heldByAccountId = $event->accountId;
        $this->foldedAccountIds[] = $event->accountId;
    }

    #[Apply]
    public function claimed(EmailClaimedForUniqueEmailTest $event): void
    {
        $this->heldByAccountId = $event->accountId;
        $this->foldedAccountIds[] = $event->accountId;
    }

    #[Apply]
    public function released(EmailReleasedForUniqueEmailTest $event): void
    {
        $this->heldByAccountId = null;
        $this->foldedAccountIds[] = $event->accountId;
    }

    #[Apply]
    public function closed(AccountClosedForUniqueEmailTest $event): void
    {
        $this->heldByAccountId = null;
        $this->foldedAccountIds[] = $event->accountId;
    }

    public function isTaken(): bool
    {
        return $this->heldByAccountId !== null;
    }

    public function isHeldBy(string $accountId): bool
    {
        return $this->heldByAccountId === $accountId;
    }

    public function foldedAccountIds(): array
    {
        return $this->foldedAccountIds;
    }
}
