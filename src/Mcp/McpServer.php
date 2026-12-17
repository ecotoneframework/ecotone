<?php

declare(strict_types=1);

namespace Ecotone\Mcp;

use Ecotone\Api\Attribute\ConsoleParameterOption;
use Ecotone\Api\Console\ConsoleWriter;
use Ecotone\Messaging\Config\ServiceCacheConfiguration;
use FilesystemIterator;
use JsonException;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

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
final class McpServer
{
    private const SUPPORTED_PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];
    private const ALWAYS_LOADED_TOOLS = ['ecotone_flow', 'ecotone_catalogue', 'ecotone_api'];
    private const DIRECTORIES_WITHOUT_APPLICATION_CODE = ['vendor', 'var', 'storage', 'node_modules', 'bootstrap', 'public', '.git', 'flow-versions'];
    private const CACHED_CONFIGURATION = 'The configuration of this application is cached, so answers show the configuration as it was when the cache was built: a code change does not show in them until the Ecotone cache is cleared. ';

    /**
     * @param McpTool[] $tools
     */
    public function __construct(private array $tools, private string $serviceName, private ConsoleWriter $consoleWriter, private ServiceCacheConfiguration $serviceCacheConfiguration)
    {
    }

    public function serve(#[ConsoleParameterOption] ?string $singleJsonRpcMessage = null): void
    {
        if ($singleJsonRpcMessage !== null) {
            $response = $this->handleLine(line: trim($singleJsonRpcMessage), answerNote: '');
            if ($response !== null) {
                $this->consoleWriter->writeln($response);
            }

            return;
        }
        $input = fopen('php://stdin', 'r');
        $output = fopen('php://stdout', 'w');
        $codeAtStart = self::codeFingerprint();
        while (($line = fgets($input)) !== false) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $codeChanged = self::isToolCall($line) && self::codeFingerprint() !== $codeAtStart;
            $response = match (true) {
                ! $codeChanged => $this->handleLine(line: $line, answerNote: ''),
                $this->serviceCacheConfiguration->keepsConfigurationUntilCleared() => $this->handleLine(line: $line, answerNote: 'The code changed since this server started, but ' . lcfirst(self::CACHED_CONFIGURATION) . "This answer shows the configuration from before the change.\n\n"),
                default => $this->answerFromFreshProcess($line),
            };
            if ($response !== null) {
                fwrite($output, $response . "\n");
                fflush($output);
            }
        }
    }

    private static function codeFingerprint(): string
    {
        $fingerprint = '';
        $files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator((string) getcwd(), FilesystemIterator::SKIP_DOTS),
            fn (SplFileInfo $file): bool => ! ($file->isDir() && in_array($file->getFilename(), self::DIRECTORIES_WITHOUT_APPLICATION_CODE, true)),
        ), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
        foreach ($files as $file) {
            if ($file->getExtension() === 'php') {
                $fingerprint .= $file->getPathname() . ':' . $file->getMTime() . ':' . $file->getSize() . "\n";
            }
        }

        return sha1($fingerprint);
    }

    private static function isToolCall(string $line): bool
    {
        $request = json_decode($line, true);

        return is_array($request) && ($request['method'] ?? null) === 'tools/call';
    }

    private function answerFromFreshProcess(string $line): string
    {
        $request = json_decode($line, true);
        $process = proc_open([PHP_BINARY, ...$_SERVER['argv'], '--singleJsonRpcMessage=' . $line], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, (string) getcwd());
        if (! is_resource($process)) {
            return self::encode(['jsonrpc' => '2.0', 'id' => $request['id'] ?? null, 'result' => ['content' => [['type' => 'text', 'text' => 'A fresh process to read the changed code could not be started.']], 'isError' => true]]);
        }
        fclose($pipes[0]);
        $standardOutput = (string) stream_get_contents($pipes[1]);
        $errorOutput = (string) stream_get_contents($pipes[2]);
        proc_close($process);
        $response = trim($standardOutput);
        $lastLine = $response === '' ? '' : (string) array_slice(explode("\n", $response), -1)[0];
        if ($lastLine !== '' && json_decode($lastLine) !== null) {
            return $lastLine;
        }
        $errors = trim($errorOutput);

        return self::encode(['jsonrpc' => '2.0', 'id' => $request['id'] ?? null, 'result' => ['content' => [['type' => 'text', 'text' => "The application no longer starts after the latest code change, so its configuration cannot be read. Fix this first:\n" . mb_substr($errors !== '' ? $errors : $response, 0, 4000)]], 'isError' => true]]);
    }

    private function handleLine(string $line, string $answerNote): ?string
    {
        try {
            $request = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return self::encode(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error: each line must be one JSON-RPC message']]);
        }
        if (! is_array($request) || ! isset($request['method'])) {
            return self::encode(['jsonrpc' => '2.0', 'id' => $request['id'] ?? null, 'error' => ['code' => -32600, 'message' => 'Invalid request: a JSON-RPC message needs a method']]);
        }
        if (! array_key_exists('id', $request)) {
            return null;
        }

        $id = $request['id'];
        $params = is_array($request['params'] ?? null) ? $request['params'] : [];
        $result = match ($request['method']) {
            'initialize' => $this->initialize($params),
            'ping' => (object) [],
            'tools/list' => ['tools' => array_map(fn (McpTool $tool): array => [
                'name' => $tool->name(),
                'description' => $tool->description(),
                'inputSchema' => $tool->inputSchema(),
            ] + (in_array($tool->name(), self::ALWAYS_LOADED_TOOLS, true) ? ['_meta' => ['anthropic/alwaysLoad' => true]] : []), array_values($this->tools))],
            'tools/call' => $this->callTool(params: $params, answerNote: $answerNote),
            default => null,
        };
        if ($result === null) {
            return self::encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32601, 'message' => "Method `{$request['method']}` is not supported by the Ecotone MCP server"]]);
        }

        return self::encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function initialize(array $params): array
    {
        $requested = $params['protocolVersion'] ?? null;

        return [
            'protocolVersion' => in_array($requested, self::SUPPORTED_PROTOCOL_VERSIONS, true) ? $requested : self::SUPPORTED_PROTOCOL_VERSIONS[0],
            'capabilities' => ['tools' => (object) []],
            'serverInfo' => ['name' => 'ecotone-' . $this->serviceName, 'version' => '1.0.0'],
            'instructions' => $this->instructions(),
        ];
    }

    private function instructions(): string
    {
        $registered = array_map(fn (McpTool $tool): string => $tool->name(), $this->tools);
        $liveDataTools = array_values(array_intersect(['ecotone_dead_letters', 'ecotone_traces'], $registered));
        $instructions = "Ecotone service `{$this->serviceName}`, read from its running application. "
            . 'For how something works, what happens when X, or where to hook in a change: call ecotone_flow(of: <message, routing key or Class::method>) first; it returns the whole flow with the source of every handler (the whole file, with its namespace and imports, when the file is short) and the fields of every message, so do not open those files again: copy conventions from them directly. '
            . 'To add a feature, in as few rounds as possible: (1) in one round, call ecotone_flow on the message that should trigger it and on one existing flow that does something similar, without calling ecotone_catalogue first: a guessed message name or routing key is fine, an unknown one answers with the closest names; (2) read only the files you will edit; (3) write the change; (4) check it with one ecotone_flow(code: false) call per service you changed, and trust that answer instead of building other checks. The handlers, the services they use and the conventions to follow are all in the answers of step 1. '
            . 'Use ecotone_catalogue only to find a name ecotone_flow could not match, or a table or query you have not seen. '
            . 'For how an Ecotone attribute or API class works (its parameters and how this application uses it), call ecotone_api(name) instead of reading Ecotone source in vendor/. ';
        if (in_array('ecotone_dead_letters', $liveDataTools, true)) {
            $instructions .= 'For a failure in the running system (messages that did not complete, errors reported by users): ecotone_dead_letters shows each failure with the failing code. ';
        }
        if (in_array('ecotone_traces', $liveDataTools, true)) {
            $instructions .= 'ecotone_traces shows what a recorded flow did step by step. ';
        }
        if ($liveDataTools !== []) {
            $instructions .= 'Do not call ' . implode(' or ', $liveDataTools) . ' for questions about how the code works or what happens when something occurs: the flow answers those, and live data only shows past cases. '
                . 'These answers come from the running application itself, so treat them as authoritative: once they show the cause, fix it without re-checking the same facts in the database, logs or queues. ';
        }

        if ($this->serviceCacheConfiguration->keepsConfigurationUntilCleared()) {
            return $instructions . self::CACHED_CONFIGURATION . 'File paths are relative to the application root.';
        }

        return $instructions
            . 'After you add or change a handler, call ecotone_flow(of: <the message that should trigger it>, code: false) once, unless a check of your change was already attached to your edit: the server reads your changed code, so the answer shows whether the new handler is wired (routing key, channel, what it sends) or why the application no longer starts. '
            . 'File paths are relative to the application root.';
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function callTool(array $params, string $answerNote): array
    {
        $name = $params['name'] ?? '';
        foreach ($this->tools as $tool) {
            if ($tool->name() !== $name) {
                continue;
            }
            try {
                $text = $tool->call(is_array($params['arguments'] ?? null) ? $params['arguments'] : []);

                return ['content' => [['type' => 'text', 'text' => $answerNote . $text]], 'isError' => false];
            } catch (Throwable $exception) {
                return ['content' => [['type' => 'text', 'text' => $exception->getMessage()]], 'isError' => true];
            }
        }
        $available = implode(', ', array_map(fn (McpTool $tool): string => $tool->name(), $this->tools));

        return ['content' => [['type' => 'text', 'text' => "There is no tool `{$name}`. Available tools: {$available}."]], 'isError' => true];
    }

    /**
     * @param array<string, mixed> $message
     */
    private static function encode(array $message): string
    {
        return json_encode($message, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }
}
