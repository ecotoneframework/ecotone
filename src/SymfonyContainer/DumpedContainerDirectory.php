<?php

declare(strict_types=1);

namespace Ecotone\SymfonyContainer;

use const DIRECTORY_SEPARATOR;

use Ecotone\Messaging\Support\AtomicFile;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;

/**
 * licence Apache-2.0
 * @internal
 */
final class DumpedContainerDirectory
{
    private const LOADER_FILE = 'ecotone_container.php';
    private const CONTAINER_CLASS = 'EcotoneCachedContainer';
    private const CONTAINER_FOLDER_PREFIX = 'Container';
    private const REPLACED_CONTAINER_MARKER = '.replaced';
    private const LONGEST_SERVICE_FILE_NAME = 200;

    public function __construct(private readonly string $path)
    {
    }

    public function load(): ?Container
    {
        $loaderFile = $this->loaderFile();
        if (! is_file($loaderFile)) {
            return null;
        }

        $container = require $loaderFile;

        return $container instanceof Container ? $container : null;
    }

    public function dump(ContainerBuilder $containerBuilder): void
    {
        $files = $this->filesOf($containerBuilder);
        $containerFolder = dirname(array_key_first($files));

        foreach ($files as $file => $code) {
            $filePath = $this->path . DIRECTORY_SEPARATOR . $file;
            if (! is_file($filePath)) {
                AtomicFile::write($filePath, $code);
            }
        }
        AtomicFile::write($this->loaderFile(), self::loaderOf($containerFolder));

        $this->removeContainersReplacedBeforeAndMarkTheOnesReplacedNow($this->path . DIRECTORY_SEPARATOR . $containerFolder);
    }

    /**
     * @return string[]
     */
    public function containerClassFiles(): array
    {
        $currentContainer = $this->currentContainer();

        return $currentContainer === null ? [] : [$currentContainer . DIRECTORY_SEPARATOR . self::CONTAINER_CLASS . '.php'];
    }

    public function clear(): void
    {
        @unlink($this->loaderFile());
        array_map(self::remove(...), $this->storedPaths());
    }

    public function clearKeepingContainerLoadable(): void
    {
        array_map(self::remove(...), array_diff($this->storedPaths(), [...$this->containerFolders(), $this->loaderFile()]));
    }

    public function rebuildContainerOnNextBoot(string $incompleteContainerFolder): void
    {
        $currentContainer = $this->currentContainer();
        if ($currentContainer !== null && basename($currentContainer) === $incompleteContainerFolder) {
            @unlink($this->loaderFile());
        }
    }

    private function removeContainersReplacedBeforeAndMarkTheOnesReplacedNow(string $currentContainer): void
    {
        @unlink($currentContainer . self::REPLACED_CONTAINER_MARKER);
        foreach (array_diff($this->containerFolders(), [$currentContainer]) as $replacedContainer) {
            $replacedMarker = $replacedContainer . self::REPLACED_CONTAINER_MARKER;
            if (is_file($replacedMarker)) {
                self::remove($replacedContainer);
                self::remove($replacedMarker);
            } else {
                @touch($replacedMarker);
            }
        }
    }

    private static function remove(string $path): void
    {
        if (is_dir($path) && ! is_link($path)) {
            (new self($path))->clear();
            @rmdir($path);
        } else {
            @unlink($path);
        }
    }

    private function currentContainer(): ?string
    {
        $loader = is_file($this->loaderFile()) ? (string) @file_get_contents($this->loaderFile()) : '';

        return preg_match('/\b' . self::CONTAINER_FOLDER_PREFIX . '\w+(?=\/' . self::CONTAINER_CLASS . ')/', $loader, $match) === 1
            ? $this->path . DIRECTORY_SEPARATOR . $match[0]
            : null;
    }

    private function loaderFile(): string
    {
        return $this->path . DIRECTORY_SEPARATOR . self::LOADER_FILE;
    }

    /**
     * @return string[]
     */
    private function containerFolders(): array
    {
        return array_values(array_filter(
            $this->storedPaths(),
            static fn (string $storedPath): bool => str_starts_with(basename($storedPath), self::CONTAINER_FOLDER_PREFIX) && is_dir($storedPath),
        ));
    }

    /**
     * @return string[]
     */
    private function storedPaths(): array
    {
        return array_map(
            fn (string $name): string => $this->path . DIRECTORY_SEPARATOR . $name,
            array_values(array_diff(@scandir($this->path) ?: [], ['.', '..'])),
        );
    }

    /**
     * @return array<string, string>
     */
    private function filesOf(ContainerBuilder $containerBuilder): array
    {
        $files = array_filter(
            (new PhpDumper($containerBuilder))->dump([
                'class' => self::CONTAINER_CLASS,
                'base_class' => '\\' . ResilientDumpedContainer::class,
                'as_files' => true,
                'debug' => false,
                'build_time' => 0,
            ]),
            static fn (string $file): bool => str_contains($file, '/'),
            ARRAY_FILTER_USE_KEY,
        );

        return self::withShortenedServiceFileNames($files);
    }

    /**
     * @param array<string, string> $files
     * @return array<string, string>
     */
    private static function withShortenedServiceFileNames(array $files): array
    {
        $shortenedNames = [];
        foreach (array_keys($files) as $file) {
            $name = basename($file, '.php');
            if (strlen($name) > self::LONGEST_SERVICE_FILE_NAME) {
                $shortenedNames[$name] = substr($name, 0, self::LONGEST_SERVICE_FILE_NAME - 33) . '_' . md5($name);
            }
        }
        if ($shortenedNames === []) {
            return $files;
        }

        $renamedFiles = [];
        foreach ($files as $file => $code) {
            $renamedFiles[strtr($file, $shortenedNames)] = strtr($code, $shortenedNames);
        }

        return $renamedFiles;
    }

    private static function loaderOf(string $containerFolder): string
    {
        $containerClass = '\\' . $containerFolder . '\\' . self::CONTAINER_CLASS;
        $containerClassFile = $containerFolder . '/' . self::CONTAINER_CLASS . '.php';

        return <<<PHP
            <?php

            if (! is_file(__DIR__ . '/{$containerClassFile}')) {
                return null;
            }
            if (! class_exists({$containerClass}::class, false)) {
                require_once __DIR__ . '/{$containerClassFile}';
            }

            return new {$containerClass}([], __DIR__ . '/{$containerFolder}');
            PHP;
    }
}
