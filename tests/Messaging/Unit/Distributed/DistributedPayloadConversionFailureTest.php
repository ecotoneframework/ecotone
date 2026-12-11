<?php

declare(strict_types=1);

namespace Test\Ecotone\Messaging\Unit\Distributed;

use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\Distributed;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Messaging\ErrorMessage;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * licence Apache-2.0
 * @internal
 */
final class DistributedPayloadConversionFailureTest extends TestCase
{
    public function test_a_distributed_command_whose_payload_cannot_be_converted_reaches_the_error_channel_once(): void
    {
        $sharedChannel = SimpleMessageChannelBuilder::createQueueChannel('distributed_tickets');
        $sender = EcotoneLite::bootstrapFlowTesting(
            extensionObjects: [
                $sharedChannel,
                ServiceConfiguration::createWithDefaults()->withServiceName('user_service'),
                DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'ticket_service', channelName: 'distributed_tickets'),
            ],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $receiver = new class () {
            private array $tickets = [];
            private array $failures = [];

            #[Distributed]
            #[CommandHandler('ticket.register')]
            public function register(RegisterTicketForConversionFailureTest $command): void
            {
                $this->tickets[] = $command;
            }

            #[Converter]
            public function toCommand(array $payload): RegisterTicketForConversionFailureTest
            {
                throw new RuntimeException('The ticket payload has no ticketId');
            }

            #[InternalHandler('ticket_errors')]
            public function onFailure(ErrorMessage $errorMessage): void
            {
                $this->failures[] = $errorMessage->getExceptionMessage();
            }

            #[QueryHandler('ticket.registered')]
            public function registered(): array
            {
                return $this->tickets;
            }

            #[QueryHandler('ticket.failures')]
            public function failures(): array
            {
                return $this->failures;
            }
        };
        $ticketService = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$receiver::class],
            containerOrAvailableServices: [$receiver],
            extensionObjects: [
                $sharedChannel,
                ServiceConfiguration::createWithDefaults()->withServiceName('ticket_service')->withDefaultErrorChannel('ticket_errors'),
            ],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $sender->getDistributedBus()->convertAndSendCommand('ticket_service', 'ticket.register', ['subject' => 'no id']);
        $ticketService->run('distributed_tickets', ExecutionPollingMetadata::createWithTestingSetup(stopOnError: false));
        $ticketService->run('distributed_tickets', ExecutionPollingMetadata::createWithTestingSetup(stopOnError: false));

        self::assertSame([], $ticketService->sendQueryWithRouting('ticket.registered'));
        self::assertCount(1, $ticketService->sendQueryWithRouting('ticket.failures'));
        self::assertStringContainsString('The ticket payload has no ticketId', $ticketService->sendQueryWithRouting('ticket.failures')[0]);
    }
}

final readonly class RegisterTicketForConversionFailureTest
{
    public function __construct(public string $ticketId)
    {
    }
}
