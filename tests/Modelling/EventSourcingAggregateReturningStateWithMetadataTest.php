<?php

declare(strict_types=1);

namespace Test\Ecotone\Modelling;

use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\Fetch;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\InitialState;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;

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
final class EventSourcingAggregateReturningStateWithMetadataTest extends TestCase
{
    public function test_an_apply_method_returning_the_next_state_reads_event_metadata_after_the_event_and_the_current_state(): void
    {
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [TicketReadingRevisionForReturningStateWithMetadataTest::class],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $ecotone->sendCommand(new OpenTicketForReturningStateWithMetadataTest('t-1'));
        $ecotone->sendCommand(new CloseTicketForReturningStateWithMetadataTest('t-1'), metadata: ['closedBy' => 'ada']);

        $ticket = $ecotone->getAggregate(TicketReadingRevisionForReturningStateWithMetadataTest::class, 't-1');

        $this->assertSame('t-1', $ticket->ticketId);
        $this->assertSame(1, $ticket->openedWithRevision);
        $this->assertSame('ada', $ticket->closedBy);
    }

    public function test_a_handler_fetches_a_readonly_aggregate_folded_from_its_events(): void
    {
        $desk = new class () {
            public ?string $closedBy = null;

            #[CommandHandler]
            public function review(ReviewTicketForReturningStateWithMetadataTest $command, #[Fetch('payload.ticketId')] TicketReadingRevisionForReturningStateWithMetadataTest $ticket): void
            {
                $this->closedBy = $ticket->closedBy;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [TicketReadingRevisionForReturningStateWithMetadataTest::class, $desk::class],
            containerOrAvailableServices: [$desk],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $ecotone->sendCommand(new OpenTicketForReturningStateWithMetadataTest('t-1'));
        $ecotone->sendCommand(new CloseTicketForReturningStateWithMetadataTest('t-1'), metadata: ['closedBy' => 'grace']);

        $ecotone->sendCommand(new ReviewTicketForReturningStateWithMetadataTest('t-1'));

        $this->assertSame('grace', $desk->closedBy);
    }
}

final readonly class OpenTicketForReturningStateWithMetadataTest
{
    public function __construct(public string $ticketId)
    {
    }
}

final readonly class CloseTicketForReturningStateWithMetadataTest
{
    public function __construct(public string $ticketId)
    {
    }
}

final readonly class ReviewTicketForReturningStateWithMetadataTest
{
    public function __construct(public string $ticketId)
    {
    }
}

final readonly class TicketOpenedForReturningStateWithMetadataTest
{
    public function __construct(public string $ticketId)
    {
    }
}

final readonly class TicketClosedForReturningStateWithMetadataTest
{
    public function __construct(public string $ticketId)
    {
    }
}

#[EventSourcingAggregate]
final readonly class TicketReadingRevisionForReturningStateWithMetadataTest
{
    public function __construct(
        #[Identifier] public string $ticketId,
        public int $openedWithRevision,
        public ?string $closedBy,
    ) {
    }

    #[InitialState]
    public static function initialState(): self
    {
        return new self('', 0, null);
    }

    #[CommandHandler]
    public static function open(OpenTicketForReturningStateWithMetadataTest $command): array
    {
        return [new TicketOpenedForReturningStateWithMetadataTest($command->ticketId)];
    }

    #[CommandHandler]
    public function close(CloseTicketForReturningStateWithMetadataTest $command): array
    {
        return [new TicketClosedForReturningStateWithMetadataTest($this->ticketId)];
    }

    #[Apply]
    public static function opened(
        TicketOpenedForReturningStateWithMetadataTest $event,
        self $state,
        #[Header(MessageHeaders::REVISION)] int $revision,
    ): self {
        return new self($event->ticketId, $revision, null);
    }

    #[Apply]
    public static function closed(
        TicketClosedForReturningStateWithMetadataTest $event,
        self $state,
        #[Header('closedBy')] string $closedBy,
    ): self {
        return new self($state->ticketId, $state->openedWithRevision, $closedBy);
    }
}
