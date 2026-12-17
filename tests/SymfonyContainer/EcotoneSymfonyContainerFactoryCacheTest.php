<?php

declare(strict_types=1);

namespace Test\Ecotone\SymfonyContainer;

use Ecotone\Lite\InMemoryPSRContainer;
use Ecotone\Messaging\Config\Container\Compiler\CompilerPass;
use Ecotone\Messaging\Config\Container\ContainerBuilder;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Config\ServiceCacheConfiguration;
use Ecotone\Messaging\ConfigurationVariableService;
use Ecotone\Messaging\InMemoryConfigurationVariableService;
use Ecotone\SymfonyContainer\EcotoneSymfonyContainerFactory;
use Ecotone\Test\StubLogger;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
class EcotoneSymfonyContainerFactoryCacheTest extends TestCase
{
    public function test_it_loads_dumped_container_from_cache(): void
    {
        $cacheConfiguration = new ServiceCacheConfiguration(path: $this->uniqueCacheDirectory(), shouldUseCache: true, rebuiltOnCodeChange: false);
        $builder = new ContainerBuilder();
        $builder->replace('aService', new Definition(ACachedService::class, ['someName']));
        EcotoneSymfonyContainerFactory::build($builder, $cacheConfiguration);

        $loaded = EcotoneSymfonyContainerFactory::loadCached($cacheConfiguration);

        self::assertNotNull($loaded);
        self::assertEquals(new ACachedService('someName'), $loaded->get('aService'));
    }

    public function test_it_rebuilds_fresh_container_when_cache_files_are_removed_in_same_process(): void
    {
        $cacheConfiguration = new ServiceCacheConfiguration(path: $this->uniqueCacheDirectory(), shouldUseCache: true, rebuiltOnCodeChange: false);
        $builder = new ContainerBuilder();
        $builder->replace('aService', new Definition(ACachedService::class, ['first']));
        EcotoneSymfonyContainerFactory::build($builder, $cacheConfiguration);

        $cachePath = $cacheConfiguration->getPath();
        array_map(unlink(...), array_filter([...glob($cachePath . '/*'), ...glob($cachePath . '/*/*')], is_file(...)));

        self::assertNull(EcotoneSymfonyContainerFactory::loadCached($cacheConfiguration));

        $rebuiltBuilder = new ContainerBuilder();
        $rebuiltBuilder->replace('aService', new Definition(ACachedService::class, ['second']));
        $rebuilt = EcotoneSymfonyContainerFactory::build($rebuiltBuilder, $cacheConfiguration);

        self::assertSame('second', $rebuilt->get('aService')->name);
    }

    public function test_it_exposes_config_hash_on_built_and_cache_loaded_container(): void
    {
        $cacheConfiguration = new ServiceCacheConfiguration(path: $this->uniqueCacheDirectory(), shouldUseCache: true, rebuiltOnCodeChange: false);
        $builder = new ContainerBuilder();
        $builder->replace('aService', new Definition(ACachedService::class, ['someName']));

        $built = EcotoneSymfonyContainerFactory::build($builder, $cacheConfiguration, configHash: 'abc123');
        self::assertSame('abc123', $built->getConfigHash());

        $loaded = EcotoneSymfonyContainerFactory::loadCached($cacheConfiguration);
        self::assertSame('abc123', $loaded->getConfigHash());
    }

    public function test_it_returns_null_when_no_dumped_container_exists(): void
    {
        $cacheConfiguration = new ServiceCacheConfiguration(path: $this->uniqueCacheDirectory(), shouldUseCache: true, rebuiltOnCodeChange: false);

        self::assertNull(EcotoneSymfonyContainerFactory::loadCached($cacheConfiguration));
    }

    public function test_it_resolves_external_references_in_cache_loaded_container(): void
    {
        $cacheConfiguration = new ServiceCacheConfiguration(path: $this->uniqueCacheDirectory(), shouldUseCache: true, rebuiltOnCodeChange: false);
        $builder = new ContainerBuilder();
        $builder->replace('aService', new Definition(ACachedService::class, ['someName', new Reference('externallyDefined')]));
        EcotoneSymfonyContainerFactory::build(
            $builder,
            $cacheConfiguration,
            InMemoryPSRContainer::createFromAssociativeArray(['externallyDefined' => StubLogger::create()]),
        );

        $logger = StubLogger::create();
        $loaded = EcotoneSymfonyContainerFactory::loadCached(
            $cacheConfiguration,
            InMemoryPSRContainer::createFromAssociativeArray(['externallyDefined' => $logger]),
        );

        self::assertSame($logger, $loaded->get('aService')->dependency);
    }

    public function test_bootstrap_builds_once_and_warm_boots_without_invoking_configuration_factory(): void
    {
        $cacheConfiguration = new ServiceCacheConfiguration(path: $this->uniqueCacheDirectory(), shouldUseCache: true, rebuiltOnCodeChange: false);
        $configurationVariableService = InMemoryConfigurationVariableService::createEmpty();
        $factoryInvocations = 0;
        $configurationFactory = function () use (&$factoryInvocations) {
            $factoryInvocations++;
            return new class () implements CompilerPass {
                public function process(ContainerBuilder $builder): void
                {
                    $builder->register('aService', new Definition(ACachedService::class, ['fromFactory']));
                }
            };
        };

        $coldBooted = EcotoneSymfonyContainerFactory::bootstrap($cacheConfiguration, $configurationVariableService, null, $configurationFactory);
        self::assertSame(1, $factoryInvocations);
        self::assertSame('fromFactory', $coldBooted->get('aService')->name);
        self::assertSame($configurationVariableService, $coldBooted->get(ConfigurationVariableService::REFERENCE_NAME));

        $warmBooted = EcotoneSymfonyContainerFactory::bootstrap($cacheConfiguration, $configurationVariableService, null, $configurationFactory);
        self::assertSame(1, $factoryInvocations);
        self::assertSame('fromFactory', $warmBooted->get('aService')->name);
    }

    public function test_load_cached_with_defaults_provides_runtime_services(): void
    {
        $cacheConfiguration = new ServiceCacheConfiguration(path: $this->uniqueCacheDirectory(), shouldUseCache: true, rebuiltOnCodeChange: false);
        $configurationVariableService = InMemoryConfigurationVariableService::createEmpty();
        EcotoneSymfonyContainerFactory::bootstrap(
            $cacheConfiguration,
            $configurationVariableService,
            null,
            fn () => new class () implements CompilerPass {
                public function process(ContainerBuilder $builder): void
                {
                }
            },
        );

        $loaded = EcotoneSymfonyContainerFactory::loadCachedWithDefaults($cacheConfiguration, $configurationVariableService);

        self::assertNotNull($loaded);
        self::assertSame($configurationVariableService, $loaded->get(ConfigurationVariableService::REFERENCE_NAME));
        self::assertSame($cacheConfiguration, $loaded->get(ServiceCacheConfiguration::REFERENCE_NAME));
    }

    public function test_it_overrides_dumped_cache_configuration_with_the_one_used_to_load_from(): void
    {
        $buildDirectory = $this->uniqueCacheDirectory();
        $buildCacheConfiguration = new ServiceCacheConfiguration(path: $buildDirectory, shouldUseCache: true, rebuiltOnCodeChange: false);
        $builder = new ContainerBuilder();
        $builder->register(ServiceCacheConfiguration::REFERENCE_NAME, $buildCacheConfiguration);
        $builder->replace('aService', new Definition(ACachedService::class, ['someName', new Reference(ServiceCacheConfiguration::REFERENCE_NAME)]));
        EcotoneSymfonyContainerFactory::build($builder, $buildCacheConfiguration);

        $runtimeDirectory = $this->uniqueCacheDirectory();
        $this->relocate($buildDirectory, $runtimeDirectory);
        $runtimeCacheConfiguration = new ServiceCacheConfiguration(path: $runtimeDirectory, shouldUseCache: true, rebuiltOnCodeChange: false);

        $loaded = EcotoneSymfonyContainerFactory::loadCached($runtimeCacheConfiguration);

        self::assertSame($runtimeCacheConfiguration, $loaded->get(ServiceCacheConfiguration::REFERENCE_NAME));
        self::assertSame($runtimeDirectory, $loaded->get('aService')->dependency->getPath());
    }

    public function test_container_replaced_by_a_dump_stays_on_disk_until_the_dump_after_it(): void
    {
        $cacheConfiguration = new ServiceCacheConfiguration(path: $this->uniqueCacheDirectory(), shouldUseCache: true, rebuiltOnCodeChange: false);
        $this->dumpContainerWithService('first', $cacheConfiguration);
        [$firstContainerFile] = EcotoneSymfonyContainerFactory::dumpedContainerFiles($cacheConfiguration);

        $this->dumpContainerWithService('second', $cacheConfiguration);
        $containerFilesAfterSecondDump = EcotoneSymfonyContainerFactory::dumpedContainerFiles($cacheConfiguration);

        self::assertFileExists($firstContainerFile);
        self::assertCount(1, $containerFilesAfterSecondDump);
        self::assertNotContains($firstContainerFile, $containerFilesAfterSecondDump);

        $this->dumpContainerWithService('third', $cacheConfiguration);

        self::assertFileDoesNotExist($firstContainerFile);
        self::assertFileExists($containerFilesAfterSecondDump[0]);
        self::assertCount(1, EcotoneSymfonyContainerFactory::dumpedContainerFiles($cacheConfiguration));
        self::assertSame('third', EcotoneSymfonyContainerFactory::loadCached($cacheConfiguration)->get('aService')->name);
    }

    private function dumpContainerWithService(string $name, ServiceCacheConfiguration $cacheConfiguration): void
    {
        $builder = new ContainerBuilder();
        $builder->replace('aService', new Definition(ACachedService::class, [$name]));
        EcotoneSymfonyContainerFactory::build($builder, $cacheConfiguration);
    }

    private function relocate(string $buildDirectory, string $runtimeDirectory): void
    {
        mkdir($runtimeDirectory, 0777, true);
        foreach (glob($buildDirectory . '/*') as $file) {
            rename($file, $runtimeDirectory . '/' . basename($file));
        }
        rmdir($buildDirectory);
    }

    private function uniqueCacheDirectory(): string
    {
        return sys_get_temp_dir() . '/ecotone_container_cache_test/' . uniqid('', true);
    }
}

/**
 * licence Apache-2.0
 */
class ACachedService
{
    public function __construct(public string $name, public mixed $dependency = null)
    {
    }
}
