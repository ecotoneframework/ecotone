<?php

declare(strict_types=1);

namespace Test\Ecotone\Mcp;

use Composer\Autoload\ClassLoader;
use Ecotone\Api\Lite\EcotoneLite;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * licence Apache-2.0
 * @internal
 */
final class McpServerProcessTest extends TestCase
{
    private string $applicationDirectory;
    /** @var resource */
    private $serverProcess;
    /** @var array<int, resource> */
    private array $serverPipes = [];

    protected function setUp(): void
    {
        $this->applicationDirectory = sys_get_temp_dir() . '/ecotone-mcp-process-' . bin2hex(random_bytes(6));
        mkdir($this->applicationDirectory . '/src', recursive: true);
    }

    protected function tearDown(): void
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->applicationDirectory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->applicationDirectory);
    }

    public function test_the_server_process_answers_each_request_line_and_ignores_notifications_and_empty_lines(): void
    {
        $this->writeApplication(composerName: 'ecotone/mcp-process-test');
        $this->startServerProcess();

        $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18']]);
        $this->send(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);
        $this->sendLine('');
        $this->send(self::flowOf('order.placed'));

        self::assertSame(1, $this->receive()['id']);
        self::assertStringContainsString('confirmOrder', self::textOf($this->receive()));
        $this->stopServerProcess();
    }

    public function test_the_server_process_answers_from_a_fresh_process_after_a_handler_is_added_while_it_runs(): void
    {
        $this->writeApplication(composerName: 'ecotone/mcp-process-test');
        $this->startServerProcess();
        $this->send(self::flowOf('order.placed'));
        self::assertStringNotContainsString('shipOrder', self::textOf($this->receive()));

        $this->writeHandler(className: 'OrderShipping', methodName: 'shipOrder');
        $this->send(self::flowOf('order.placed'));

        self::assertStringContainsString('shipOrder', self::textOf($this->receive()));
        $this->stopServerProcess();
    }

    public function test_the_server_process_answers_a_tool_call_sent_with_escaped_slashes_from_a_fresh_process(): void
    {
        $this->writeApplication(composerName: 'ecotone/mcp-process-test');
        $this->startServerProcess();
        $this->writeHandler(className: 'OrderShipping', methodName: 'shipOrder');

        $this->sendLine(json_encode(self::flowOf('order.placed'), JSON_THROW_ON_ERROR));

        self::assertStringContainsString('shipOrder', self::textOf($this->receive()));
        $this->stopServerProcess();
    }

    public function test_the_server_process_says_the_application_no_longer_starts_when_the_changed_code_breaks_it(): void
    {
        $this->writeApplication(composerName: 'ecotone/mcp-process-test');
        $this->startServerProcess();
        file_put_contents($this->applicationDirectory . '/src/OrderRefund.php', "<?php\nnamespace McpProcessTest;\nfinal class OrderRefund {\n    public function refund( {\n}\n");

        $this->send(self::flowOf('order.placed'));

        $answer = $this->receive();
        self::assertTrue($answer['result']['isError']);
        self::assertStringContainsString('The application no longer starts after the latest code change', self::textOf($answer));
        self::assertStringContainsString('OrderRefund.php', self::textOf($answer));
        $this->stopServerProcess();
    }

    public function test_the_server_process_of_an_application_whose_configuration_cache_follows_the_code_answers_from_a_fresh_process(): void
    {
        $this->writeApplication(composerName: 'acme/shop');
        $this->startServerProcess();
        $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18']]);
        self::assertStringNotContainsString('cached', $this->receive()['result']['instructions']);

        $this->writeHandler(className: 'OrderShipping', methodName: 'shipOrder');
        $this->send(self::flowOf('order.placed'));

        self::assertStringContainsString('shipOrder', self::textOf($this->receive()));
        $this->stopServerProcess();
    }

    public function test_the_server_process_starts_and_answers_when_a_directory_of_the_application_cannot_be_read(): void
    {
        $this->writeApplication(composerName: 'ecotone/mcp-process-test');
        mkdir($this->applicationDirectory . '/orders');
        file_put_contents($this->applicationDirectory . '/orders/OrderStore.php', "<?php return ['CREATE TABLE orders (id INT NOT NULL)', 'INSERT INTO orders VALUES (1)'];");
        file_put_contents($this->applicationDirectory . '/orders/OrderCheckout.php', '<?php return OrderStore::class;');
        mkdir($this->applicationDirectory . '/database-volume', 0000);

        try {
            $this->startServerProcess();
            $this->send(self::call(tool: 'ecotone_api', arguments: ['name' => 'EventHandler']));
            self::assertStringContainsString('src/OrderConfirmation.php', self::textOf($this->receive()));
            $this->send(self::call(tool: 'ecotone_catalogue', arguments: []));
            $catalogue = self::textOf($this->receive());
            self::assertStringContainsString('confirmOrder', $catalogue);
            self::assertStringContainsString('OrderStore is used in orders/OrderCheckout.php', $catalogue);
            $this->stopServerProcess();
        } finally {
            rmdir($this->applicationDirectory . '/database-volume');
        }
    }

    private function writeApplication(string $composerName): void
    {
        file_put_contents($this->applicationDirectory . '/composer.json', json_encode(['name' => $composerName], JSON_THROW_ON_ERROR));
        $this->writeHandler(className: 'OrderConfirmation', methodName: 'confirmOrder');
        mkdir($this->applicationDirectory . '/vendor');
        file_put_contents($this->applicationDirectory . '/vendor/autoload.php', '<?php return require ' . var_export(array_key_first(array_filter(ClassLoader::getRegisteredLoaders(), fn (ClassLoader $loader): bool => $loader->findFile(EcotoneLite::class) !== false)) . '/autoload.php', true) . ';');
        file_put_contents($this->applicationDirectory . '/serve.php', <<<'PHP'
            <?php
            use Ecotone\Api\ExtensionObject\ServiceConfiguration;
            use Ecotone\Api\Lite\EcotoneLite;
            use Ecotone\Test\LicenceTesting;

            require __DIR__ . '/vendor/autoload.php';
            foreach (glob(__DIR__ . '/src/*.php') as $file) {
                require_once $file;
            }
            $handlers = array_values(array_filter(get_declared_classes(), fn (string $class): bool => str_starts_with($class, 'McpProcessTest\\')));
            $application = EcotoneLite::bootstrap(
                classesToResolve: $handlers,
                containerOrAvailableServices: array_map(fn (string $class): object => new $class(), $handlers),
                extensionObjects: [ServiceConfiguration::createWithDefaults()->withServiceName('orders')],
                enabledModules: [],
                pathToRootCatalog: __DIR__,
                licenceKey: LicenceTesting::VALID_LICENCE,
            );
            $options = getopt('', ['singleJsonRpcMessage:']);
            $application->runConsoleCommand('ecotone:mcp', isset($options['singleJsonRpcMessage']) ? ['singleJsonRpcMessage' => $options['singleJsonRpcMessage']] : []);
            PHP);
    }

    private function writeHandler(string $className, string $methodName): void
    {
        file_put_contents($this->applicationDirectory . "/src/{$className}.php", <<<PHP
            <?php
            namespace McpProcessTest;

            use Ecotone\\Api\\Attribute\\EventHandler;

            final class {$className}
            {
                #[EventHandler('order.placed')]
                public function {$methodName}(array \$event): void
                {
                }
            }
            PHP);
    }

    private function startServerProcess(): void
    {
        $this->serverProcess = proc_open([PHP_BINARY, 'serve.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $this->serverPipes, $this->applicationDirectory);
        $this->send(['jsonrpc' => '2.0', 'id' => 0, 'method' => 'ping']);
        self::assertSame(0, $this->receive()['id']);
    }

    private function stopServerProcess(): void
    {
        foreach ($this->serverPipes as $pipe) {
            fclose($pipe);
        }
        proc_close($this->serverProcess);
    }

    private function send(array $message): void
    {
        $this->sendLine(json_encode($message, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function sendLine(string $line): void
    {
        fwrite($this->serverPipes[0], $line . "\n");
        fflush($this->serverPipes[0]);
    }

    private function receive(): array
    {
        $line = fgets($this->serverPipes[1]);
        if ($line === false) {
            self::fail('The MCP server process stopped without answering: ' . stream_get_contents($this->serverPipes[2]));
        }

        return json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    }

    private static function flowOf(string $of): array
    {
        return self::call(tool: 'ecotone_flow', arguments: ['of' => $of, 'code' => false]);
    }

    private static function call(string $tool, array $arguments): array
    {
        return ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $arguments]];
    }

    private static function textOf(array $answer): string
    {
        return $answer['result']['content'][0]['text'];
    }
}
