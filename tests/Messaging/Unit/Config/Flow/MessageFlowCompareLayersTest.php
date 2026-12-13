<?php

declare(strict_types=1);

namespace Test\Ecotone\Messaging\Unit\Config\Flow;

use DateTimeImmutable;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\Flow\FlowVersionsConfiguration;
use Ecotone\Test\LicenceTesting;
use Exception;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class MessageFlowCompareLayersTest extends TestCase
{
    private string $location;

    protected function setUp(): void
    {
        $this->location = sys_get_temp_dir() . '/ecotone-flow-layers-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->location . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->location)) {
            rmdir($this->location);
        }
    }

    public function test_compare_lists_no_channel_and_says_how_many_changes_it_left_out(): void
    {
        $this->placing()->runConsoleCommand('ecotone:flow:store', ['label' => '1.0.0']);
        $ecotone = $this->placingAndAuditingOn('slow_lane');

        $ecotone->runConsoleCommand('ecotone:flow:compare');

        self::assertSame(
            "Message flow from version 1.0.0 to the current code\n"
            . "Added (3)\n"
            . "  + eventHandler handler:audit.handler\n"
            . "  + event message:flow.placed\n"
            . "  + routedTo message:flow.placed -> handler:audit.handler\n"
            . "Not listed: 2 changes in channels (--showChannels lists them).\n",
            $ecotone->getInMemoryConsoleWriter()->getWrittenContent(),
        );
    }

    public function test_compare_lists_the_channels_when_asked(): void
    {
        $this->placing()->runConsoleCommand('ecotone:flow:store', ['label' => '1.0.0']);
        $ecotone = $this->placingAndAuditingOn('slow_lane');

        $ecotone->runConsoleCommand('ecotone:flow:compare', ['showChannels' => true]);

        $output = $ecotone->getInMemoryConsoleWriter()->getWrittenContent();
        self::assertStringContainsString("Added (5)\n", $output);
        self::assertStringContainsString("  + channel channel:slow_lane\n", $output);
        self::assertStringContainsString("  + asynchronous channel:slow_lane -> handler:audit.handler\n", $output);
        self::assertStringNotContainsString('Not listed', $output);
    }

    public function test_a_handler_moved_to_another_channel_is_a_changed_handler_while_channels_are_not_listed(): void
    {
        $this->placingAndAuditingOn('slow_lane')->runConsoleCommand('ecotone:flow:store', ['label' => '1.0.0']);
        $ecotone = $this->placingAndAuditingOn('fast_lane');

        $ecotone->runConsoleCommand('ecotone:flow:compare');

        $output = $ecotone->getInMemoryConsoleWriter()->getWrittenContent();
        self::assertStringContainsString("Changed (1)\n  ~ eventHandler handler:audit.handler\n", $output);
        self::assertStringContainsString("      asynchronousChannels: [\"slow_lane\"] -> [\"fast_lane\"]\n", $output);
        self::assertStringNotContainsString('Added (', $output);
        self::assertStringEndsWith("Not listed: 4 changes in channels (--showChannels lists them).\n", $output);
    }

    public function test_handlers_joined_by_a_channel_keep_their_arrow_while_channels_are_not_listed(): void
    {
        $this->placing()->runConsoleCommand('ecotone:flow:store', ['label' => '1.0.0']);
        $ecotone = $this->bootstrap([$this->placingService(), new class () {
            #[CommandHandler('flow.ship', endpointId: 'ship.handler', outputChannelName: 'shipped')]
            public function ship(): array
            {
                return [];
            }

            #[InternalHandler('shipped', endpointId: 'notify.handler')]
            public function notify(array $shipment): void
            {
            }
        }]);

        $ecotone->runConsoleCommand('ecotone:flow:compare');

        $output = $ecotone->getInMemoryConsoleWriter()->getWrittenContent();
        self::assertStringContainsString("  + output handler:ship.handler -> handler:notify.handler\n", $output);
        self::assertStringNotContainsString('channel:shipped', $output);
    }

    public function test_compare_lists_no_query_and_says_how_many_changes_it_left_out(): void
    {
        $this->placing()->runConsoleCommand('ecotone:flow:store', ['label' => '1.0.0']);
        $ecotone = $this->placingAndFinding();

        $ecotone->runConsoleCommand('ecotone:flow:compare');

        self::assertSame(
            "Message flow from version 1.0.0 to the current code\n"
            . "No changes in commands, events and their handlers.\n"
            . "Not listed: 3 changes in queries (--showQueries lists them).\n",
            $ecotone->getInMemoryConsoleWriter()->getWrittenContent(),
        );
    }

    public function test_compare_lists_the_queries_when_asked(): void
    {
        $this->placing()->runConsoleCommand('ecotone:flow:store', ['label' => '1.0.0']);
        $ecotone = $this->placingAndFinding();

        $ecotone->runConsoleCommand('ecotone:flow:compare', ['showQueries' => true]);

        self::assertSame(
            "Message flow from version 1.0.0 to the current code\n"
            . "Added (3)\n"
            . "  + queryHandler handler:find.handler\n"
            . "  + query message:flow.find\n"
            . "  + routedTo message:flow.find -> handler:find.handler\n",
            $ecotone->getInMemoryConsoleWriter()->getWrittenContent(),
        );
    }

    public function test_compare_names_both_kinds_it_left_out(): void
    {
        $this->placing()->runConsoleCommand('ecotone:flow:store', ['label' => '1.0.0']);
        $ecotone = $this->bootstrap([$this->placingService(), $this->auditingServiceOn('slow_lane'), $this->findingService()], 'slow_lane');

        $ecotone->runConsoleCommand('ecotone:flow:compare');

        self::assertStringEndsWith(
            "Not listed: 2 changes in channels (--showChannels lists them), 3 changes in queries (--showQueries lists them).\n",
            $ecotone->getInMemoryConsoleWriter()->getWrittenContent(),
        );
    }

    public function test_failing_on_change_fails_on_a_change_that_is_not_listed(): void
    {
        $this->placing()->runConsoleCommand('ecotone:flow:store', ['label' => '1.0.0']);
        $ecotone = $this->placingAndFinding();

        try {
            $ecotone->runConsoleCommand('ecotone:flow:compare', ['failOnChange' => true]);
            self::fail();
        } catch (Exception $exception) {
            self::assertSame(
                'The message flow changed from version 1.0.0 to the current code: 3 added, 0 removed, 0 changed, of which 3 are in channels or queries and not listed above (--showChannels and --showQueries list them). Accept the new flow by storing it with `ecotone:flow:store <label>` and committing the file, or run ecotone:flow:compare without --failOnChange to only report the changes.',
                $exception->getMessage(),
            );
        }
    }

    public function test_compare_as_json_counts_what_it_left_out(): void
    {
        $this->placing()->runConsoleCommand('ecotone:flow:store', ['label' => '1.0.0']);
        $ecotone = $this->bootstrap([$this->placingService(), $this->auditingServiceOn('slow_lane'), $this->findingService()], 'slow_lane');

        $ecotone->runConsoleCommand('ecotone:flow:compare', ['format' => 'json']);

        $comparison = json_decode($ecotone->getInMemoryConsoleWriter()->getWrittenContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['channels' => 2, 'queries' => 3], $comparison['notListed']);
        self::assertSame(['handler:audit.handler', 'message:flow.placed'], array_column($comparison['added']['nodes'], 'id'));
    }

    public function test_compare_as_json_lists_everything_when_asked(): void
    {
        $this->placing()->runConsoleCommand('ecotone:flow:store', ['label' => '1.0.0']);
        $ecotone = $this->bootstrap([$this->placingService(), $this->auditingServiceOn('slow_lane'), $this->findingService()], 'slow_lane');

        $ecotone->runConsoleCommand('ecotone:flow:compare', ['format' => 'json', 'showChannels' => true, 'showQueries' => true]);

        $comparison = json_decode($ecotone->getInMemoryConsoleWriter()->getWrittenContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['channels' => 0, 'queries' => 0], $comparison['notListed']);
        self::assertSame(['channel:slow_lane', 'handler:audit.handler', 'handler:find.handler', 'message:flow.find', 'message:flow.placed'], array_column($comparison['added']['nodes'], 'id'));
    }

    public function test_compare_as_mermaid_draws_channels_and_queries_only_when_asked(): void
    {
        $this->placing()->runConsoleCommand('ecotone:flow:store', ['label' => '1.0.0']);
        $services = [$this->placingService(), $this->auditingServiceOn('slow_lane'), $this->findingService()];

        $hidden = $this->bootstrap($services, 'slow_lane');
        $hidden->runConsoleCommand('ecotone:flow:compare', ['format' => 'mermaid']);
        $shown = $this->bootstrap($services, 'slow_lane');
        $shown->runConsoleCommand('ecotone:flow:compare', ['format' => 'mermaid', 'showChannels' => true, 'showQueries' => true]);

        self::assertStringNotContainsString('slow_lane', $hidden->getInMemoryConsoleWriter()->getWrittenContent());
        self::assertStringNotContainsString('flow.find', $hidden->getInMemoryConsoleWriter()->getWrittenContent());
        self::assertStringContainsString('flow.placed', $hidden->getInMemoryConsoleWriter()->getWrittenContent());
        self::assertStringEndsWith("    notListed[\"Not listed: 2 changes in channels (--showChannels lists them), 3 changes in queries (--showQueries lists them).\"]\n", $hidden->getInMemoryConsoleWriter()->getWrittenContent());
        self::assertStringNotContainsString('notListed', $shown->getInMemoryConsoleWriter()->getWrittenContent());
        self::assertStringContainsString('slow_lane', $shown->getInMemoryConsoleWriter()->getWrittenContent());
        self::assertStringContainsString('flow.find', $shown->getInMemoryConsoleWriter()->getWrittenContent());
    }

    private function placing(): FlowTestSupport
    {
        return $this->bootstrap([$this->placingService()]);
    }

    private function placingAndAuditingOn(string $channel): FlowTestSupport
    {
        return $this->bootstrap([$this->placingService(), $this->auditingServiceOn($channel)], $channel);
    }

    private function placingAndFinding(): FlowTestSupport
    {
        return $this->bootstrap([$this->placingService(), $this->findingService()]);
    }

    /**
     * @param list<object> $services
     */
    private function bootstrap(array $services, ?string $channel = null): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            array_map(fn (object $service): string => $service::class, $services),
            $services,
            extensionObjects: [FlowVersionsConfiguration::createWithLocation($this->location), ...($channel === null ? [] : [SimpleMessageChannelBuilder::createQueueChannel($channel)])],
            enabledModules: [],
            initialTime: new DateTimeImmutable('2026-03-01T10:00:00+00:00'),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function placingService(): object
    {
        return new class () {
            #[CommandHandler('flow.place', endpointId: 'place.handler')]
            public function place(): void
            {
            }
        };
    }

    private function auditingServiceOn(string $channel): object
    {
        return match ($channel) {
            'slow_lane' => new class () {
                #[Asynchronous('slow_lane')]
                #[EventHandler('flow.placed', endpointId: 'audit.handler')]
                public function audit(): void
                {
                }
            },
            'fast_lane' => new class () {
                #[Asynchronous('fast_lane')]
                #[EventHandler('flow.placed', endpointId: 'audit.handler')]
                public function audit(): void
                {
                }
            },
        };
    }

    private function findingService(): object
    {
        return new class () {
            #[QueryHandler('flow.find', endpointId: 'find.handler')]
            public function find(): array
            {
                return [];
            }
        };
    }
}
