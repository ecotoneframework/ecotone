<?php

declare(strict_types=1);

namespace Test\Ecotone\SymfonyContainer;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\ConfigurationVariable;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Messaging\ConfiguredMessagingSystem;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Handler\DestinationResolutionException;
use ErrorException;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * licence Apache-2.0
 * @internal
 */
final class ContainerCacheLoadedOnDemandTest extends TestCase
{
    private const LONG_CHANNEL_NAME_LENGTH = 300;

    public function test_application_loads_only_the_part_of_the_cached_container_it_uses(): void
    {
        $cacheDirectory = $this->uniqueCacheDirectory();

        $this->bootGreeter($cacheDirectory, greeting: 'hello')->getQueryBus()->sendWithRouting('greet');

        $loadedFiles = array_filter(get_included_files(), fn (string $file): bool => str_starts_with($file, $cacheDirectory));
        self::assertNotEmpty($loadedFiles);
        self::assertLessThan(count($this->filesIn($cacheDirectory)) / 2, count($loadedFiles));
    }

    public function test_each_configuration_variable_value_is_served_from_its_own_cached_container(): void
    {
        $cacheDirectory = $this->uniqueCacheDirectory();

        self::assertSame('hello', $this->bootGreeter($cacheDirectory, greeting: 'hello')->getQueryBus()->sendWithRouting('greet'));
        self::assertSame('welcome', $this->bootGreeter($cacheDirectory, greeting: 'welcome')->getQueryBus()->sendWithRouting('greet'));
        self::assertSame('hello', $this->bootGreeter($cacheDirectory, greeting: 'hello')->getQueryBus()->sendWithRouting('greet'));
    }

    public function test_running_application_keeps_its_configuration_after_another_one_is_cached(): void
    {
        $cacheDirectory = $this->uniqueCacheDirectory();
        $running = $this->bootGreeter($cacheDirectory, greeting: 'hello');

        $reconfigured = $this->bootGreeter($cacheDirectory, greeting: 'welcome');

        self::assertSame('welcome', $reconfigured->getQueryBus()->sendWithRouting('greet'));
        self::assertSame('hello', $running->getQueryBus()->sendWithRouting('greet'));
    }

    public function test_changed_extension_object_is_applied_and_changing_it_back_restores_the_previous_one(): void
    {
        $cacheDirectory = $this->uniqueCacheDirectory();

        self::assertSame(1, $this->ordersHandledInOneRun($cacheDirectory, handledMessageLimit: 1));
        self::assertSame(2, $this->ordersHandledInOneRun($cacheDirectory, handledMessageLimit: 2));
        self::assertSame(1, $this->ordersHandledInOneRun($cacheDirectory, handledMessageLimit: 1));
    }

    public function test_handler_class_removed_from_the_configuration_is_no_longer_known(): void
    {
        $cacheDirectory = $this->uniqueCacheDirectory();
        $withGreeter = $this->bootGreeter($cacheDirectory, greeting: 'hello');
        $this->bootOrders(cacheDirectory: $cacheDirectory, orders: new CountedOrders(), handledMessageLimit: 1);
        $withoutGreeter = $this->bootOrders(cacheDirectory: $cacheDirectory, orders: new CountedOrders(), handledMessageLimit: 1);

        self::assertSame('hello', $withGreeter->getQueryBus()->sendWithRouting('greet'));
        $this->expectException(DestinationResolutionException::class);
        $withoutGreeter->getQueryBus()->sendWithRouting('greet');
    }

    public function test_channel_with_a_name_longer_than_a_file_name_can_be_is_cached(): void
    {
        $cacheDirectory = $this->uniqueCacheDirectory();
        $bootstrap = fn (OrdersOnLongChannel $orders): ConfiguredMessagingSystem => EcotoneLite::bootstrap(
            classesToResolve: [OrdersOnLongChannel::class],
            containerOrAvailableServices: [$orders],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel(OrdersOnLongChannel::CHANNEL),
                SimpleMessageChannelBuilder::createQueueChannel(OrdersOnLongChannel::CHANNEL . 'b'),
                PollingMetadata::create(OrdersOnLongChannel::CHANNEL)->withTestingSetup(),
                PollingMetadata::create(OrdersOnLongChannel::CHANNEL . 'b')->withTestingSetup(),
            ],
            enabledModules: [],
            useCachedVersion: true,
            cacheDirectoryPath: $cacheDirectory,
        );
        $bootstrap(new OrdersOnLongChannel());
        $orders = new OrdersOnLongChannel();
        $warmBooted = $bootstrap($orders);

        $warmBooted->getCommandBus()->sendWithRouting('order.place', 'milk');
        $warmBooted->getCommandBus()->sendWithRouting('order.cancel', 'bread');
        $warmBooted->run(OrdersOnLongChannel::CHANNEL);
        $warmBooted->run(OrdersOnLongChannel::CHANNEL . 'b');

        self::assertGreaterThan(self::LONG_CHANNEL_NAME_LENGTH, strlen(OrdersOnLongChannel::CHANNEL));
        self::assertSame(['placed milk', 'cancelled bread'], $orders->handled);
    }

    public function test_cache_that_lost_files_not_loaded_yet_is_rebuilt_by_the_boot_after_the_failure(): void
    {
        $cacheDirectory = $this->uniqueCacheDirectory();
        $running = $this->bootGreeter($cacheDirectory, greeting: 'hello');
        array_map(unlink(...), array_diff($this->filesIn($cacheDirectory), get_included_files()));

        try {
            $this->withoutWarnings(fn (): mixed => $running->getQueryBus()->sendWithRouting('greet'));
            self::fail();
        } catch (ConfigurationException) {
        }

        self::assertSame('hello', $this->bootGreeter($cacheDirectory, greeting: 'hello')->getQueryBus()->sendWithRouting('greet'));
    }

    public function test_cache_deleted_under_a_running_application_is_reported_with_the_way_out(): void
    {
        $cacheDirectory = $this->uniqueCacheDirectory();
        $running = $this->bootGreeter($cacheDirectory, greeting: 'hello');
        [$containerDirectory] = glob($cacheDirectory . '/ecotone/*');
        array_map(unlink(...), $this->filesIn($cacheDirectory));

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage($this->deletedCacheMessage($containerDirectory));

        $this->withoutWarnings(fn (): mixed => $running->getQueryBus()->sendWithRouting('greet'));
    }

    public function test_deleted_cache_is_reported_with_the_way_out_when_the_application_turns_warnings_into_exceptions(): void
    {
        $cacheDirectory = $this->uniqueCacheDirectory();
        $running = $this->bootGreeter($cacheDirectory, greeting: 'hello');
        [$containerDirectory] = glob($cacheDirectory . '/ecotone/*');
        array_map(unlink(...), $this->filesIn($cacheDirectory));

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage($this->deletedCacheMessage($containerDirectory));

        $this->withErrorHandler(
            static fn (int $severity, string $message, string $file, int $line): bool => throw new ErrorException($message, 0, $severity, $file, $line),
            fn (): mixed => $running->getQueryBus()->sendWithRouting('greet'),
        );
    }

    public function test_deleted_cache_is_reported_with_the_way_out_when_its_directory_is_reached_through_a_symlink(): void
    {
        $cacheDirectory = $this->uniqueCacheDirectory();
        mkdir($cacheDirectory, 0777, true);
        $symlink = $this->uniqueCacheDirectory();
        symlink($cacheDirectory, $symlink);
        $running = $this->bootGreeter($symlink, greeting: 'hello');
        [$containerDirectory] = glob($symlink . '/ecotone/*');
        array_map(unlink(...), $this->filesIn($cacheDirectory));

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage($this->deletedCacheMessage($containerDirectory));

        $this->withoutWarnings(fn (): mixed => $running->getQueryBus()->sendWithRouting('greet'));
    }

    private function deletedCacheMessage(string $containerDirectory): string
    {
        return "Ecotone's cached container at \"{$containerDirectory}\" was deleted while this process was using it, for example by a cache clear or a deploy, so the services this process has not loaded yet can no longer be loaded. Restart the process: it builds the cache again when it boots. In Symfony, if the cache was deleted by hand, run bin/console cache:clear before restarting it.";
    }

    private function withoutWarnings(callable $action): mixed
    {
        return $this->withErrorHandler(static fn (): bool => true, $action);
    }

    private function withErrorHandler(callable $errorHandler, callable $action): mixed
    {
        set_error_handler($errorHandler, E_WARNING);
        try {
            return $action();
        } finally {
            restore_error_handler();
        }
    }

    private function ordersHandledInOneRun(string $cacheDirectory, int $handledMessageLimit): int
    {
        $orders = new CountedOrders();
        $messagingSystem = $this->bootOrders(cacheDirectory: $cacheDirectory, orders: $orders, handledMessageLimit: $handledMessageLimit);
        foreach (['milk', 'bread', 'eggs'] as $order) {
            $messagingSystem->getCommandBus()->sendWithRouting('order.count', $order);
        }
        $messagingSystem->run('orders');

        return count($orders->handled);
    }

    private function bootOrders(string $cacheDirectory, CountedOrders $orders, int $handledMessageLimit): ConfiguredMessagingSystem
    {
        return EcotoneLite::bootstrap(
            classesToResolve: [CountedOrders::class],
            containerOrAvailableServices: [$orders],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('orders'),
                PollingMetadata::create('orders')->withHandledMessageLimit($handledMessageLimit)->withExecutionTimeLimitInMilliseconds(1000),
            ],
            enabledModules: [],
            useCachedVersion: true,
            cacheDirectoryPath: $cacheDirectory,
        );
    }

    private function bootGreeter(string $cacheDirectory, string $greeting): ConfiguredMessagingSystem
    {
        return EcotoneLite::bootstrap(
            classesToResolve: [Greeter::class],
            containerOrAvailableServices: [new Greeter()],
            configurationVariables: ['greeting' => $greeting],
            enabledModules: [],
            useCachedVersion: true,
            cacheDirectoryPath: $cacheDirectory,
        );
    }

    private function filesIn(string $directory): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[] = $file->getPathname();
        }
        sort($files);

        return $files;
    }

    private function uniqueCacheDirectory(): string
    {
        return sys_get_temp_dir() . '/ecotone_lite_container_on_demand/' . uniqid('', true);
    }
}

/**
 * licence Apache-2.0
 */
final class Greeter
{
    #[QueryHandler('greet')]
    public function greet(#[ConfigurationVariable('greeting')] string $greeting): string
    {
        return $greeting;
    }
}

/**
 * licence Apache-2.0
 */
final class CountedOrders
{
    public array $handled = [];

    #[Asynchronous('orders')]
    #[CommandHandler('order.count', endpointId: 'order.count.endpoint')]
    public function handle(string $order): void
    {
        $this->handled[] = $order;
    }
}

/**
 * licence Apache-2.0
 */
final class OrdersOnLongChannel
{
    private const FIFTY_CHARACTERS = 'orders_placed_by_customers_of_the_european_region_';
    public const CHANNEL = self::FIFTY_CHARACTERS . self::FIFTY_CHARACTERS . self::FIFTY_CHARACTERS . self::FIFTY_CHARACTERS . self::FIFTY_CHARACTERS . self::FIFTY_CHARACTERS . 'a';

    public array $handled = [];

    #[Asynchronous(self::CHANNEL)]
    #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
    public function place(string $order): void
    {
        $this->handled[] = 'placed ' . $order;
    }

    #[Asynchronous(self::CHANNEL . 'b')]
    #[CommandHandler('order.cancel', endpointId: 'order.cancel.endpoint')]
    public function cancel(string $order): void
    {
        $this->handled[] = 'cancelled ' . $order;
    }
}
