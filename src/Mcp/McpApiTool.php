<?php

declare(strict_types=1);

namespace Ecotone\Mcp;

use Composer\InstalledVersions;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;
use Ecotone\Messaging\Handler\Type;
use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use SplFileInfo;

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
final class McpApiTool implements McpTool
{
    private const MAX_USAGES = 5;
    private const DOCS = 'https://docs.ecotone.tech';
    private const DIRECTORIES_WITHOUT_APPLICATION_CODE = ['vendor', 'var', 'storage', 'node_modules', 'bootstrap', 'public', '.git', 'flow-versions'];

    public function name(): string
    {
        return 'ecotone_api';
    }

    public function description(): string
    {
        return 'How an Ecotone attribute or API class is used: its parameters with defaults, what it means, and where this application already uses it. '
            . 'Call it instead of reading Ecotone source in vendor/, for example ecotone_api(name: "Deduplicated"), ecotone_api(name: "Splitter"), ecotone_api(name: "EcotoneLite").';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'description' => 'Short name of an Ecotone attribute or API class, e.g. Deduplicated, Asynchronous, DistributedBus, EcotoneLite.'],
            ],
            'required' => ['name'],
        ];
    }

    public function call(array $arguments): string
    {
        $name = trim((string) ($arguments['name'] ?? ''), '#[]() ');
        $classes = self::apiClassesNamed($name);
        if ($classes === []) {
            return "No Ecotone API class or attribute named `{$name}`. Pass the short class name, as used in #[...] or in a use statement, for example Asynchronous, Deduplicated, CommandBus.";
        }
        $classMetadata = InterfaceToCallRegistry::createEmpty();
        $sections = [];
        foreach ($classes as $class) {
            $sections[] = self::describe(class: $class, classMetadata: $classMetadata);
        }

        return implode("\n\n", $sections);
    }

    /**
     * @param class-string $class
     */
    private static function describe(string $class, InterfaceToCallRegistry $classMetadata): string
    {
        $shortName = substr($class, (int) strrpos($class, '\\') + 1);
        $isAttribute = $classMetadata->getClassDefinitionFor(Type::object($class))->isAnnotation();
        $lines = [$class . ($isAttribute ? ' (attribute)' : (interface_exists($class) ? ' (interface)' : ' (class)'))];
        if (isset(McpFlowGraph::ATTRIBUTE_SEMANTICS[$shortName])) {
            $lines[] = "#[{$shortName}] means: " . McpFlowGraph::ATTRIBUTE_SEMANTICS[$shortName];
        }
        $publicMethods = $classMetadata->getClassDefinitionFor(Type::object($class))->getPublicMethodNames();
        $constructor = in_array('__construct', $publicMethods, true) ? $classMetadata->getFor($class, '__construct') : null;
        if (in_array('getExpression', $publicMethods, true) || in_array('expression', [...($constructor?->getInterfaceParametersNames() ?? [])], true)) {
            $lines[] = McpFlowGraph::hasExpressionLanguage() ? 'String expressions are evaluated with the variables `payload` and `headers` (symfony/expression-language is installed).' : McpFlowGraph::EXPRESSION_LANGUAGE_MISSING;
        }
        if ($constructor !== null) {
            $lines[] = ($isAttribute ? "#[{$shortName}" : "new {$shortName}") . McpFlowGraph::parametersOf(method: $constructor, withDefaults: true) . ($isAttribute ? ']' : '');
        }
        if (! $isAttribute) {
            foreach ($classMetadata->getForAllPublicMethodOf($class) as $method) {
                if ((new ReflectionMethod($class, $method->getMethodName()))->getDeclaringClass()->getName() !== $class) {
                    continue;
                }
                $lines[] = '  ' . ($method->isStaticallyCalled() ? 'static ' : '') . $method->getMethodName() . McpFlowGraph::parametersOf(method: $method, withDefaults: true) . McpFlowGraph::returnTypeOf($method);
            }
        }
        $usages = self::usagesInApplication($shortName, $isAttribute);
        $lines[] = $usages === [] ? 'Not used in this application yet.' : 'Used in this application:';
        array_push($lines, ...$usages);
        $lines[] = 'Docs: ' . self::DOCS;

        return implode("\n", $lines);
    }

    /**
     * @return list<string>
     */
    private static function usagesInApplication(string $shortName, bool $isAttribute): array
    {
        $pattern = $isAttribute ? '/#\[(?:[\w\\\\]*\\\\)?' . preg_quote($shortName, '/') . '\b[^\]]*\]?/' : '/\b' . preg_quote($shortName, '/') . '\b(?:::|->)?\w*\(?[^;\n]*/';
        $usages = [];
        $files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator((string) getcwd(), FilesystemIterator::SKIP_DOTS),
            fn (SplFileInfo $file): bool => ! ($file->isDir() && in_array($file->getFilename(), self::DIRECTORIES_WITHOUT_APPLICATION_CODE, true)),
        ), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            foreach (file($file->getPathname(), FILE_IGNORE_NEW_LINES) ?: [] as $index => $line) {
                if (str_starts_with(ltrim($line), 'use ')) {
                    continue;
                }
                if (preg_match($pattern, $line, $match) === 1) {
                    $usages[] = '  ' . McpFlowGraph::relative($file->getPathname()) . ':' . ($index + 1) . '  ' . trim($line);
                    if (count($usages) >= self::MAX_USAGES) {
                        return $usages;
                    }
                }
            }
        }

        return $usages;
    }

    /**
     * @return list<class-string>
     */
    private static function apiClassesNamed(string $name): array
    {
        $found = [];
        foreach (self::apiFiles() as $file) {
            $class = $file['namespace'] . '\\' . $file['shortName'];
            if (strcasecmp($file['shortName'], $name) === 0 && (class_exists($class) || interface_exists($class))) {
                $found[] = $class;
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * @return list<array{namespace: string, shortName: string}>
     */
    private static function apiFiles(): array
    {
        $found = [];
        foreach (self::installedApiDirectories() as $apiDirectory) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($apiDirectory, FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $source = (string) file_get_contents($file->getPathname());
                $shortName = $file->getBasename('.php');
                if (preg_match('/^namespace\s+([\w\\\\]+);/m', $source, $namespace) !== 1 || preg_match('/^(?:final\s+|abstract\s+|readonly\s+)*(?:class|interface|enum|trait)\s+' . preg_quote($shortName, '/') . '\b/m', $source) !== 1) {
                    continue;
                }
                $found[] = ['namespace' => $namespace[1], 'shortName' => $shortName];
            }
        }

        return $found;
    }

    /**
     * @return list<string>
     */
    private static function installedApiDirectories(): array
    {
        $directories = [];
        if (class_exists(InstalledVersions::class)) {
            foreach (InstalledVersions::getInstalledPackages() as $package) {
                $installPath = str_starts_with($package, 'ecotone/') ? InstalledVersions::getInstallPath($package) : null;
                if ($installPath !== null && is_dir($installPath . '/Api')) {
                    $directories[] = $installPath . '/Api';
                }
            }
        }
        if ($directories !== []) {
            return array_values(array_unique(array_map('realpath', $directories)));
        }
        $coreApi = dirname((string) (new ReflectionClass(\Ecotone\Api\Attribute\Asynchronous::class))->getFileName(), 2);

        return glob(dirname($coreApi, 2) . '/*/Api', GLOB_ONLYDIR) ?: [];
    }
}
