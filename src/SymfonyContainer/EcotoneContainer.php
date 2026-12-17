<?php

declare(strict_types=1);

namespace Ecotone\SymfonyContainer;

use const DIRECTORY_SEPARATOR;

use Ecotone\Api\Messaging\ConfiguredMessagingSystem;
use Ecotone\Messaging\Config\CachedContainerDeletedException;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Config\Container\Compiler\ContainerImplementation;
use Error;
use ErrorException;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use Symfony\Component\DependencyInjection\ContainerInterface as SymfonyContainerInterface;
use Throwable;

/**
 * licence Apache-2.0
 */
final class EcotoneContainer implements ContainerInterface
{
    public function __construct(
        private SymfonyContainerInterface $container,
        private ContainerInterface $externalContainer,
        private ?string $loadedFromCachePath = null,
        private bool $isRebuiltOnBoot = false,
    ) {
    }

    public function get(string $id): mixed
    {
        $normalizedId = ServiceIdNormalizer::normalize($id);
        if ($this->container->has($normalizedId)) {
            try {
                return $this->container->get($normalizedId);
            } catch (Error|ErrorException $failure) {
                $deletedContainerFolder = $this->deletedContainerFolder($failure);
                if ($deletedContainerFolder === null) {
                    throw $this->attributeStaleCacheFailure($failure);
                }
                $this->rebuildOnNextBoot($deletedContainerFolder);

                throw CachedContainerDeletedException::at((string) $this->loadedFromCachePath, $failure);
            }
        }

        return ExternalReferenceResolver::resolve($this->externalContainer, $id, ContainerImplementation::EXCEPTION_ON_INVALID_REFERENCE);
    }

    /**
     * A production cache is trusted and never rescanned, so after a deploy
     * removes or renames a class the cached container may still reference it.
     * The resulting load failure must say so — a bare "Class not found" gives
     * no hint that clearing the Ecotone cache is the fix.
     */
    private function attributeStaleCacheFailure(Error|ErrorException $failure): Throwable
    {
        if (
            $this->loadedFromCachePath === null
            || preg_match('/(?:Class|Interface|Trait|Enum) "([^"]+)" not found/', $failure->getMessage(), $match) !== 1
        ) {
            return $failure;
        }

        return ConfigurationException::createFromPreviousException(
            sprintf(
                'Ecotone\'s cached container references "%s", which can no longer be loaded. If it was removed or renamed since the cache was built, the production cache at "%s" is stale. Clear the Ecotone cache and boot again: bin/console cache:clear in Symfony, php artisan optimize:clear in Laravel, ecotone:cache:clear in Tempest, or delete the Ecotone files in that directory when the application boots with EcotoneLite. If the error persists after clearing, the class is referenced by your own code. Original error: %s',
                $match[1],
                $this->loadedFromCachePath,
                $failure->getMessage(),
            ),
            $failure,
        );
    }

    private function deletedContainerFolder(Throwable $failure): ?string
    {
        if (
            $this->loadedFromCachePath === null
            || preg_match('/^(?:Failed opening required \'|require\()(?<container>.+[\\\\\/]Container\w+)[\\\\\/](?<file>\w+\.php)/', $failure->getMessage(), $missing) !== 1
            || $this->cachedContainerFolder() !== $missing['container']
            || is_file($missing['container'] . DIRECTORY_SEPARATOR . $missing['file'])
        ) {
            return null;
        }

        return basename($missing['container']);
    }

    private function rebuildOnNextBoot(string $deletedContainerFolder): void
    {
        if ($this->isRebuiltOnBoot && $this->loadedFromCachePath !== null) {
            (new DumpedContainerDirectory($this->loadedFromCachePath))->rebuildContainerOnNextBoot($deletedContainerFolder);
        }
    }

    private function cachedContainerFolder(): string
    {
        return dirname((string) (new ReflectionClass($this->container))->getFileName());
    }

    public function has(string $id): bool
    {
        return $this->container->has(ServiceIdNormalizer::normalize($id)) || $this->externalContainer->has($id);
    }

    public function set(string $id, mixed $service): void
    {
        $this->container->set(ServiceIdNormalizer::normalize($id), $service);
    }

    public function getParameter(string $name): mixed
    {
        return $this->container->getParameter($name);
    }

    /**
     * @return string[]
     */
    public function getServiceIds(): array
    {
        return $this->container->getServiceIds();
    }

    /**
     * @return string[]
     */
    public function getDefinedServiceIds(): array
    {
        return array_values(array_filter(
            $this->getServiceIds(),
            fn (string $serviceId) => ! str_ends_with($serviceId, SymfonyContainerImplementation::EXTERNAL_DELEGATE_SUFFIX)
                && ! str_ends_with($serviceId, SymfonyContainerImplementation::NULLABLE_EXTERNAL_DELEGATE_SUFFIX)
                && $serviceId !== SymfonyContainerImplementation::EXTERNAL_CONTAINER_ID
                && $serviceId !== 'service_container'
                && $serviceId !== ContainerInterface::class,
        ));
    }

    /**
     * @return \Ecotone\Messaging\Config\ConsoleCommandConfiguration[]
     */
    public function getRegisteredConsoleCommands(): array
    {
        return unserialize($this->container->getParameter(SymfonyContainerImplementation::CONSOLE_COMMANDS_PARAMETER));
    }

    /**
     * @return string[]
     */
    public function getExternalReferenceIds(): array
    {
        return $this->container->getParameter(SymfonyContainerImplementation::EXTERNAL_REFERENCES_PARAMETER);
    }

    /**
     * @param callable(string $referenceName, string $interfaceName, callable(): object $factory): void $register
     */
    public function registerBridgesInto(callable $register): void
    {
        /** @var ConfiguredMessagingSystem $messagingSystem */
        $messagingSystem = $this->get(ConfiguredMessagingSystem::class);
        $register(ConfiguredMessagingSystem::class, ConfiguredMessagingSystem::class, fn () => $messagingSystem);
        foreach ($messagingSystem->getGatewayList() as $gatewayReference) {
            $referenceName = $gatewayReference->getReferenceName();
            $register($referenceName, $gatewayReference->getInterfaceName(), fn () => $this->get($referenceName));
        }
    }

    public function getConfigHash(): ?string
    {
        if (! $this->container->hasParameter(SymfonyContainerImplementation::CONFIG_HASH_PARAMETER)) {
            return null;
        }

        return $this->container->getParameter(SymfonyContainerImplementation::CONFIG_HASH_PARAMETER);
    }
}
