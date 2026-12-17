<?php

declare(strict_types=1);

namespace Ecotone\SymfonyContainer;

use Ecotone\Lite\InMemoryPSRContainer;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Config\Container\Compiler\CompilerPass;
use Ecotone\Messaging\Config\Container\Compiler\RegisterInterfaceToCallReferences;
use Ecotone\Messaging\Config\Container\Compiler\ValidityCheckPass;
use Ecotone\Messaging\Config\Container\ContainerBuilder;
use Ecotone\Messaging\Config\MessagingSystemConfiguration;
use Ecotone\Messaging\Config\ServiceCacheConfiguration;
use Ecotone\Messaging\ConfigurationVariableService;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface as SymfonyContainerInterface;

/**
 * licence Apache-2.0
 */
final class EcotoneSymfonyContainerFactory
{
    /**
     * @param callable(): CompilerPass $messagingConfigurationFactory invoked only on cache miss
     * @param array<string, object> $additionalRuntimeServices
     */
    public static function bootstrap(
        ServiceCacheConfiguration $serviceCacheConfiguration,
        ConfigurationVariableService $configurationVariableService,
        ?ContainerInterface $externalContainer,
        callable $messagingConfigurationFactory,
        ?string $configHash = null,
        array $additionalRuntimeServices = [],
    ): EcotoneContainer {
        $runtimeServices = self::defaultRuntimeServices($serviceCacheConfiguration, $configurationVariableService) + $additionalRuntimeServices;

        if ($serviceCacheConfiguration->shouldUseCache()) {
            $container = self::loadDumped(serviceCacheConfiguration: $serviceCacheConfiguration, externalContainer: $externalContainer, runtimeServices: $runtimeServices, isRebuiltOnBoot: true);
            if ($container) {
                return $container;
            }
        }

        $buildFromConfiguration = static function () use ($messagingConfigurationFactory, $serviceCacheConfiguration, $externalContainer, $runtimeServices, $configHash): EcotoneContainer {
            $builder = new ContainerBuilder();
            $builder->addCompilerPass($messagingConfigurationFactory());
            $builder->addCompilerPass(new RegisterInterfaceToCallReferences());
            $builder->addCompilerPass(new ValidityCheckPass());

            return self::build(
                builder: $builder,
                serviceCacheConfiguration: $serviceCacheConfiguration,
                externalContainer: $externalContainer,
                runtimeServices: $runtimeServices,
                configHash: $configHash,
            );
        };

        if (! $serviceCacheConfiguration->shouldUseCache()) {
            return $buildFromConfiguration();
        }

        MessagingSystemConfiguration::prepareCacheDirectory($serviceCacheConfiguration);

        return self::whileNoOtherProcessDumps(
            $serviceCacheConfiguration,
            static function () use ($buildFromConfiguration, $serviceCacheConfiguration, $externalContainer, $runtimeServices): EcotoneContainer {
                $loadDumped = static fn (): ?EcotoneContainer => self::loadDumped(serviceCacheConfiguration: $serviceCacheConfiguration, externalContainer: $externalContainer, runtimeServices: $runtimeServices, isRebuiltOnBoot: true);
                $alreadyDumped = $loadDumped();
                if ($alreadyDumped !== null) {
                    return $alreadyDumped;
                }
                $built = $buildFromConfiguration();

                return $loadDumped() ?? $built;
            },
        );
    }

    /**
     * @param array<string, object> $runtimeServices
     */
    public static function build(
        ContainerBuilder $builder,
        ServiceCacheConfiguration $serviceCacheConfiguration,
        ?ContainerInterface $externalContainer = null,
        array $runtimeServices = [],
        ?string $configHash = null,
    ): EcotoneContainer {
        $symfonyBuilder = new ResilientContainerBuilder();
        $implementation = new SymfonyContainerImplementation(
            $symfonyBuilder,
            array_keys($runtimeServices),
            preserveRuntimeInstances: ! $serviceCacheConfiguration->shouldUseCache(),
        );
        $definitionsHolder = $builder->compile();
        $implementation->process($builder);
        $symfonyBuilder->setParameter(
            SymfonyContainerImplementation::CONSOLE_COMMANDS_PARAMETER,
            serialize($definitionsHolder->getRegisteredCommands()),
        );
        $symfonyBuilder->setParameter(SymfonyContainerImplementation::CONFIG_HASH_PARAMETER, $configHash);

        if ($serviceCacheConfiguration->shouldUseCache()) {
            $symfonyBuilder->compile();
            (new DumpedContainerDirectory($serviceCacheConfiguration->getPath()))->dump($symfonyBuilder);
            return self::loadCached(serviceCacheConfiguration: $serviceCacheConfiguration, externalContainer: $externalContainer, runtimeServices: $runtimeServices)
                ?? throw ConfigurationException::create("Failed to load dumped Ecotone container from {$serviceCacheConfiguration->getPath()}");
        }

        return self::wrapWithExternalFallback(symfonyContainer: $symfonyBuilder, externalContainer: $externalContainer, runtimeServices: $runtimeServices);
    }

    public static function loadCachedWithDefaults(
        ServiceCacheConfiguration $serviceCacheConfiguration,
        ConfigurationVariableService $configurationVariableService,
        ?ContainerInterface $externalContainer = null,
    ): ?EcotoneContainer {
        return self::loadDumped(
            serviceCacheConfiguration: $serviceCacheConfiguration,
            externalContainer: $externalContainer,
            runtimeServices: self::defaultRuntimeServices($serviceCacheConfiguration, $configurationVariableService),
            isRebuiltOnBoot: true,
        );
    }

    /**
     * @return array<string, object>
     */
    private static function defaultRuntimeServices(
        ServiceCacheConfiguration $serviceCacheConfiguration,
        ConfigurationVariableService $configurationVariableService,
    ): array {
        return [
            ServiceCacheConfiguration::REFERENCE_NAME => $serviceCacheConfiguration,
            ConfigurationVariableService::REFERENCE_NAME => $configurationVariableService,
        ];
    }

    /**
     * The dumped container holds the cache path from the machine that built it.
     * Deployments that warm the cache in one directory and run it from another
     * must resolve the path from the configuration given here, not from the dump.
     *
     * @param array<string, object> $runtimeServices
     */
    public static function loadCached(
        ServiceCacheConfiguration $serviceCacheConfiguration,
        ?ContainerInterface $externalContainer = null,
        array $runtimeServices = [],
    ): ?EcotoneContainer {
        return self::loadDumped(serviceCacheConfiguration: $serviceCacheConfiguration, externalContainer: $externalContainer, runtimeServices: $runtimeServices, isRebuiltOnBoot: false);
    }

    /**
     * @param array<string, object> $runtimeServices
     */
    private static function loadDumped(
        ServiceCacheConfiguration $serviceCacheConfiguration,
        ?ContainerInterface $externalContainer,
        array $runtimeServices,
        bool $isRebuiltOnBoot,
    ): ?EcotoneContainer {
        $container = (new DumpedContainerDirectory($serviceCacheConfiguration->getPath()))->load();
        if ($container === null) {
            return null;
        }

        $runtimeServices = [ServiceCacheConfiguration::REFERENCE_NAME => $serviceCacheConfiguration] + $runtimeServices;

        return self::wrapWithExternalFallback(
            symfonyContainer: $container,
            externalContainer: $externalContainer,
            runtimeServices: $runtimeServices,
            loadedFromCachePath: $serviceCacheConfiguration->getPath(),
            isRebuiltOnBoot: $isRebuiltOnBoot,
        );
    }

    /**
     * @return string[] dumped container files, to be included in opcache preloading
     */
    public static function dumpedContainerFiles(ServiceCacheConfiguration $serviceCacheConfiguration): array
    {
        return (new DumpedContainerDirectory($serviceCacheConfiguration->getPath()))->containerClassFiles();
    }

    /**
     * @param callable(): EcotoneContainer $dumpOrLoad
     */
    private static function whileNoOtherProcessDumps(ServiceCacheConfiguration $serviceCacheConfiguration, callable $dumpOrLoad): EcotoneContainer
    {
        $lock = @fopen($serviceCacheConfiguration->getPath() . DIRECTORY_SEPARATOR . 'ecotone_container.lock', 'c');
        $isLocked = $lock !== false
            && (@flock($lock, LOCK_EX | LOCK_NB, $anotherProcessDumps) || @flock($lock, $anotherProcessDumps ? LOCK_SH : LOCK_EX));

        try {
            return $dumpOrLoad();
        } finally {
            if ($isLocked) {
                @flock($lock, LOCK_UN);
            }
            if ($lock !== false) {
                fclose($lock);
            }
        }
    }

    /**
     * @param array<string, object> $runtimeServices
     */
    private static function wrapWithExternalFallback(
        SymfonyContainerInterface $symfonyContainer,
        ?ContainerInterface $externalContainer,
        array $runtimeServices = [],
        ?string $loadedFromCachePath = null,
        bool $isRebuiltOnBoot = false,
    ): EcotoneContainer {
        $externalContainer ??= InMemoryPSRContainer::createEmpty();
        $container = new EcotoneContainer(
            container: $symfonyContainer,
            externalContainer: $externalContainer,
            loadedFromCachePath: $loadedFromCachePath,
            isRebuiltOnBoot: $isRebuiltOnBoot,
        );
        $container->set(SymfonyContainerImplementation::EXTERNAL_CONTAINER_ID, $externalContainer);
        $container->set(ContainerInterface::class, $container);
        foreach ($runtimeServices as $id => $service) {
            $container->set($id, $service);
        }

        return $container;
    }
}
