<?php

declare(strict_types=1);

namespace Ecotone\AnnotationFinder\FileSystem;

use Closure;
use Composer\Autoload\ClassLoader;
use Ecotone\AnnotationFinder\AnnotatedDefinition;
use Ecotone\AnnotationFinder\AnnotatedMethod;
use Ecotone\AnnotationFinder\AnnotationFinder;
use Ecotone\AnnotationFinder\AnnotationResolver;
use Ecotone\AnnotationFinder\AnnotationResolver\AttributeResolver;
use Ecotone\AnnotationFinder\ConfigurationException;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Environment;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\IsAbstract;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Messaging\Attribute\IdentifiedAnnotation;
use Ecotone\Messaging\Attribute\MessageConsumer;
use Ecotone\Messaging\Config\BootstrapConfiguration;
use Ecotone\Messaging\Support\Assert;
use Ecotone\Messaging\Support\InvalidArgumentException;
use ReflectionAttribute;
use ReflectionClass;

/**
 * Class FileSystemAnnotationRegistrationService
 * @package Ecotone\Messaging\Config\Annotation
 * @author  Dariusz Gafka <support@simplycodedsoftware.com>
 */
/**
 * licence Apache-2.0
 */
class FileSystemAnnotationFinder implements AnnotationFinder
{
    private const FILE_EXTENSION = 'php';
    private const FILE_CONTENT_HASH_ALGORITHM = 'xxh128';
    public const         CLASS_NAMESPACE_REGEX = "#namespace[\s]*([^\n\s\(\)\[\]\{\}\$]*);#";

    /**
     * @var string[]
     */
    private array $registeredClasses;
    /**
     * @var array
     */
    private array $bannedEnvironmentClassMethods = [];
    /**
     * @var string[]
     */
    private array $cachedMethodAnnotations = [];

    /**
     * @var object[][]
     */
    private array $cachedClassAnnotations = [];

    /**
     * @var array<string, array<string>>
     */
    private array $cachedClassesWithAnnotatedProperties = [];
    /**
     * @var array<int, array{0: class-string, 1: string, 2: bool, 3: object[], 4: object[]}>|null
     */
    private ?array $methodsWithAnnotations = null;
    /**
     * @var array<class-string, string>
     */
    private static array $fileContentHashesOfLoadedClasses = [];
    /**
     * @var array<class-string, object[]>
     */
    private static array $classAttributesOfLoadedClasses = [];
    /**
     * @var array<class-string, array<string, object[]>>
     */
    private static array $methodAttributesOfLoadedClasses = [];
    /**
     * @var array<class-string, array<int, array{0: string, 1: bool, 2: string[]|null}>>
     */
    private static array $methodsOfLoadedClasses = [];
    /**
     * @var array<class-string, array<class-string, bool>>
     */
    private static array $loadedClassesCarryingAnAttribute = [];
    /**
     * @var array<class-string, object[]>
     */
    private static array $propertyAttributesOfLoadedClasses = [];
    private bool $readsAttributesFromTheClassItself;
    private AnnotationResolver $annotationResolver;
    private IsAbstract $isAbstractAnnotation;

    public function __construct(
        AnnotationResolver      $annotationResolver,
        AutoloadNamespaceParser $autoloadNamespaceParser,
        string                  $rootProjectDir,
        array                   $namespaces,
        string                  $environmentName,
        string                  $catalogToLoad,
        array                   $systemClassesToRegister = [],
        array                   $userClassesToRegister = [],
        bool                    $isRunningForTesting = false
    ) {
        $this->annotationResolver = $annotationResolver;
        $this->readsAttributesFromTheClassItself = $annotationResolver::class === AttributeResolver::class;
        $this->isAbstractAnnotation = new IsAbstract();
        $this->init($rootProjectDir, array_unique($namespaces), $catalogToLoad, $autoloadNamespaceParser, $systemClassesToRegister, $userClassesToRegister, $isRunningForTesting);

        $classNamesWithEnvironment = $this->findAnnotatedClasses(Environment::class);
        foreach ($classNamesWithEnvironment as $classNameWithEnvironment) {
            /** @var Environment $environment */
            $environment = $this->getAnnotationForClass($classNameWithEnvironment, Environment::class);

            if (! in_array($environmentName, $environment->names)) {
                $key = array_search($classNameWithEnvironment, $this->registeredClasses);
                if ($key !== false) {
                    unset($this->registeredClasses[$key]);
                    $this->registeredClasses = array_values($this->registeredClasses);
                }
            }
        }

        foreach ($this->registeredClasses as $className) {
            $classEnvironment = null;
            foreach ($this->getCachedAnnotationsForClass($className) as $classAnnotation) {
                if ($classAnnotation instanceof Environment) {
                    $classEnvironment = $classAnnotation;
                    break;
                }
            }
            $isClassBanned = $classEnvironment !== null && ! in_array($environmentName, $classEnvironment->names);

            foreach ($this->methodsOf($className) as [$methodName, $isPublic, $methodEnvironmentNames]) {
                if (! $isPublic) {
                    continue;
                }

                if ($methodEnvironmentNames !== null) {
                    if (! in_array($environmentName, $methodEnvironmentNames)) {
                        $this->bannedEnvironmentClassMethods[$className][$methodName] = true;
                    }
                } elseif ($isClassBanned) {
                    $this->bannedEnvironmentClassMethods[$className][$methodName] = true;
                }
            }
        }
    }

    public function registeredClasses(): array
    {
        return $this->registeredClasses;
    }

    private function init(string $rootProjectDir, array $namespacesToUse, string $catalogToLoad, AutoloadNamespaceParser $autoloadNamespaceParser, array $systemClassesToRegister, array $userClassesToRegister, bool $isRunningForTesting)
    {
        if (! $catalogToLoad && $namespacesToUse == [] && $userClassesToRegister == [] && ! $isRunningForTesting) {
            throw ConfigurationException::create('Loading catalog was turned off and no namespaces were provided. Please provide namespaces manually via configuration or turn on catalog loading. Read related Module section at https://docs.ecotone.tech');
        }

        $registeredClasses = array_merge($systemClassesToRegister, $userClassesToRegister);
        if ($catalogToLoad) {
            $registeredClasses = array_merge(
                $registeredClasses,
                $this->getClassesIn([$rootProjectDir . DIRECTORY_SEPARATOR . $catalogToLoad], null)
            );
        }

        $registeredClasses = array_merge(
            $registeredClasses,
            self::getRegisteredClassesForNamespaces($rootProjectDir, $autoloadNamespaceParser, $namespacesToUse)
        );

        $this->registeredClasses = array_unique($registeredClasses);
    }

    private static function getDirContents(string $dir, array &$results = []): array
    {
        if (! is_dir($dir)) {
            return [];
        }

        $files = scandir($dir);

        foreach ($files as $key => $value) {
            $fullPath = realpath($dir . DIRECTORY_SEPARATOR . $value);
            Assert::isTrue($fullPath !== false, "Can't parse contents of " . $dir . DIRECTORY_SEPARATOR . $value);

            if (! is_dir($fullPath)) {
                if (pathinfo($fullPath, PATHINFO_EXTENSION) === self::FILE_EXTENSION) {
                    $results[] = $fullPath;
                }
            } elseif ($value != '.' && $value != '..') {
                self::getDirContents($fullPath, $results);
            }
        }

        return $results;
    }

    /**
     * @param array $namespaces
     * @param       $namespace
     *
     * @return bool
     */
    private static function isInAvailableNamespaces(array $namespaces, $namespace): bool
    {
        foreach ($namespaces as $namespaceToUse) {
            if (strpos($namespace, $namespaceToUse) === 0) {
                $namespaceSuffix = str_replace($namespaceToUse, '', $namespace);

                if ($namespaceSuffix === '' || $namespaceSuffix[0] === '\\') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @inheritDoc
     */
    public function findAnnotatedClasses(string $annotationClassName): array
    {
        if ($annotationClassName == '*') {
            return $this->registeredClasses;
        }

        $classesWithAnnotations = [];
        foreach ($this->registeredClasses as $class) {
            if ($this->hasAnnotation($class, $annotationClassName)) {
                $classesWithAnnotations[] = $class;
            }
        }

        return $classesWithAnnotations;
    }

    public function findClassesWithAnnotatedProperties(string $annotationClassName): array
    {
        if (isset($this->cachedClassesWithAnnotatedProperties[$annotationClassName])) {
            return $this->cachedClassesWithAnnotatedProperties[$annotationClassName];
        }

        $this->cachedClassesWithAnnotatedProperties[$annotationClassName] = [];
        foreach ($this->registeredClasses as $class) {
            foreach ($this->propertyAttributesOf($class) as $propertyAnnotation) {
                if ($propertyAnnotation instanceof $annotationClassName) {
                    $this->cachedClassesWithAnnotatedProperties[$annotationClassName][] = $class;
                }
            }
        }

        return $this->cachedClassesWithAnnotatedProperties[$annotationClassName];
    }

    private function hasAnnotation(string $className, string $annotationClassNameToFind): bool
    {
        if ($this->readsAttributesFromTheClassItself) {
            return self::$loadedClassesCarryingAnAttribute[$annotationClassNameToFind][$className] ??= $this->carriesAttribute($className, $annotationClassNameToFind);
        }

        return $this->carriesAttribute($className, $annotationClassNameToFind);
    }

    private function carriesAttribute(string $className, string $annotationClassNameToFind): bool
    {
        foreach ($this->getCachedAnnotationsForClass($className) as $annotationForClass) {
            if (is_a($annotationForClass, $annotationClassNameToFind)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return object[]
     */
    private function propertyAttributesOf(string $className): array
    {
        if ($this->readsAttributesFromTheClassItself && isset(self::$propertyAttributesOfLoadedClasses[$className])) {
            return self::$propertyAttributesOfLoadedClasses[$className];
        }

        $propertyAttributes = [];
        foreach ((new ReflectionClass($className))->getProperties() as $property) {
            foreach ($this->annotationResolver->getAnnotationsForProperty($className, $property->getName()) as $propertyAttribute) {
                $propertyAttributes[] = $propertyAttribute;
            }
        }
        if ($this->readsAttributesFromTheClassItself) {
            self::$propertyAttributesOfLoadedClasses[$className] = $propertyAttributes;
        }

        return $propertyAttributes;
    }

    private function getAnnotationForClass(string $className, string $annotationClassNameToFind): ?object
    {
        $annotationsForClass = $this->getAnnotationsForClass($className);
        $resolvedAnnotations = [];
        foreach ($annotationsForClass as $annotationForClass) {
            if (is_a($annotationForClass, $annotationClassNameToFind)) {
                $resolvedAnnotations[] = $annotationForClass;
            }
        }

        if (count($resolvedAnnotations) > 1) {
            throw new ConfigurationException("Expects to be single {$annotationClassNameToFind} annotation for class {$className}, but found more.");
        }

        return empty($resolvedAnnotations) ? null : $resolvedAnnotations[0];
    }

    /**
     * @param string $className
     * @param string|null $attributeClassName
     * @inheritDoc
     */
    public function getAnnotationsForClass(string $className, ?string $attributeClassName = null): array
    {
        $attributes = $this->getCachedAnnotationsForClass($className);
        if ($attributeClassName) {
            return array_values(array_filter($attributes, fn (object $attribute) => $attribute instanceof $attributeClassName));
        } else {
            return $attributes;
        }
    }

    /**
     * @inheritDoc
     */
    private function getCachedAnnotationsForClass(string $className): array
    {
        if (isset($this->cachedClassAnnotations[$className])) {
            return $this->cachedClassAnnotations[$className];
        }

        $classAnnotations = $this->readsAttributesFromTheClassItself
            ? self::$classAttributesOfLoadedClasses[$className] ??= $this->annotationResolver->getAnnotationsForClass($className)
            : $this->annotationResolver->getAnnotationsForClass($className);
        $this->cachedClassAnnotations[$className] = $classAnnotations;

        return $classAnnotations;
    }

    /**
     * @return object[]
     */
    private function getCachedMethodAnnotations(string $className, string $methodName): array
    {
        if (isset($this->cachedMethodAnnotations[$className . $methodName])) {
            return $this->cachedMethodAnnotations[$className . $methodName];
        }

        $annotations = $this->readsAttributesFromTheClassItself
            ? self::$methodAttributesOfLoadedClasses[$className][$methodName] ??= $this->annotationResolver->getAnnotationsForMethod($className, $methodName)
            : $this->annotationResolver->getAnnotationsForMethod($className, $methodName);
        $this->cachedMethodAnnotations[$className . $methodName] = $annotations;

        return $annotations;
    }

    /**
     * @inheritDoc
     */
    public function getAnnotationsForMethod(string $className, string $methodName): array
    {
        return $this->getCachedMethodAnnotations($className, $methodName);
    }

    private static function throwNotFound(string $originalRootProjectDir)
    {
        throw RootCatalogNotFound::create(sprintf("Can't find autoload file in given path `%s` and any preceding ones.", rtrim($originalRootProjectDir, '/')));
    }

    /**
     * @inheritDoc
     */
    public function findAnnotatedMethods(string $methodAnnotationClassName): array
    {
        $registrations = [];
        foreach ($this->getMethodsWithAnnotations() as [$className, $method, $isPublic, $classAnnotations, $methodAnnotations]) {
            foreach ($methodAnnotations as $methodAnnotation) {
                if (get_class($methodAnnotation) === $methodAnnotationClassName || $methodAnnotation instanceof $methodAnnotationClassName) {
                    // Validate that endpoint annotations are on public methods
                    if (
                        ($methodAnnotation instanceof IdentifiedAnnotation
                            || $methodAnnotation instanceof MessageConsumer)
                        && ! $isPublic
                    ) {
                        $handlerType = match (true) {
                            $methodAnnotation instanceof CommandHandler => 'Command handler',
                            $methodAnnotation instanceof EventHandler => 'Event handler',
                            $methodAnnotation instanceof QueryHandler => 'Query handler',
                            $methodAnnotation instanceof MessageConsumer => 'Message consumer',
                            default => 'Handler',
                        };
                        throw ConfigurationException::create(sprintf('%s attribute on %s::%s should be placed on public method, to be available for execution.', $handlerType, $className, $method));
                    }

                    if (! $isPublic) {
                        continue;
                    }

                    $registrations[] = AnnotatedMethod::create(
                        $methodAnnotation,
                        $className,
                        $method,
                        $classAnnotations,
                        $methodAnnotations
                    );
                }
            }
        }

        return $registrations;
    }

    /**
     * @return array<int, array{0: class-string, 1: string, 2: bool, 3: object[], 4: object[]}>
     */
    private function getMethodsWithAnnotations(): array
    {
        if ($this->methodsWithAnnotations !== null) {
            return $this->methodsWithAnnotations;
        }

        $this->methodsWithAnnotations = [];
        foreach ($this->registeredClasses as $className) {
            $classAnnotations = $this->getCachedAnnotationsForClass($className);
            if ($this->isAbstractClass($classAnnotations)) {
                continue;
            }

            foreach ($this->methodsOf($className) as [$method, $isPublic]) {
                if ($this->isMethodBannedFromCurrentEnvironment($className, $method)) {
                    continue;
                }

                $methodAnnotations = $this->getCachedMethodAnnotations($className, $method);
                if ($methodAnnotations !== []) {
                    $this->methodsWithAnnotations[] = [$className, $method, $isPublic, $classAnnotations, $methodAnnotations];
                }
            }
        }

        return $this->methodsWithAnnotations;
    }

    /**
     * @return array<int, array{0: string, 1: bool, 2: string[]|null}>
     */
    private function methodsOf(string $className): array
    {
        if (isset(self::$methodsOfLoadedClasses[$className])) {
            return self::$methodsOfLoadedClasses[$className];
        }

        $methods = [];
        foreach ((new ReflectionClass($className))->getMethods() as $reflectionMethod) {
            $methodEnvironments = $reflectionMethod->isPublic() ? $reflectionMethod->getAttributes(Environment::class, ReflectionAttribute::IS_INSTANCEOF) : [];
            $methods[] = [$reflectionMethod->getName(), $reflectionMethod->isPublic(), $methodEnvironments !== [] ? $methodEnvironments[0]->newInstance()->names : null];
        }

        return self::$methodsOfLoadedClasses[$className] = $methods;
    }

    private function isMethodBannedFromCurrentEnvironment(string $className, string $methodName): bool
    {
        return isset($this->bannedEnvironmentClassMethods[$className][$methodName]);
    }

    public function getAttributeForClass(string $className, string $attributeClassName): object
    {
        return $this->findAttributeForClass($className, $attributeClassName) ?? throw InvalidArgumentException::create("Can't find attribute {$attributeClassName} for {$className}");
    }

    public function findAttributeForClass(string $className, string $attributeClassName): ?object
    {
        $attributes = $this->getAnnotationsForClass($className);
        foreach ($attributes as $attributeToVerify) {
            if ($attributeToVerify instanceof $attributeClassName) {
                return $attributeToVerify;
            }
        }

        return null;
    }

    /**
     * @inheritDoc
     */
    public function findCombined(string $classAnnotationName, string $methodAnnotationClassName): array
    {
        $registrations = [];
        foreach ($this->findAnnotatedClasses($classAnnotationName) as $className) {
            foreach (get_class_methods($className) as $method) {
                if ($this->isMethodBannedFromCurrentEnvironment($className, $method)) {
                    continue;
                }

                $methodAnnotations = $this->getCachedMethodAnnotations($className, $method);
                foreach ($methodAnnotations as $methodAnnotation) {
                    if (get_class($methodAnnotation) === $methodAnnotationClassName || $methodAnnotation instanceof $methodAnnotationClassName) {
                        $annotationRegistration = AnnotatedDefinition::create(
                            $this->getAnnotationForClass($className, $classAnnotationName),
                            $methodAnnotation,
                            $className,
                            $method,
                            $this->getCachedAnnotationsForClass($className),
                            $methodAnnotations
                        );

                        $registrations[] = $annotationRegistration;
                    }
                }
            }
        }

        usort(
            $registrations,
            function (AnnotatedDefinition $annotationRegistration, AnnotatedDefinition $annotationRegistrationToCheck) {
                if ($annotationRegistration->getClassName() == $annotationRegistrationToCheck->getClassName()) {
                    return 0;
                }

                return $annotationRegistration->getClassName() > $annotationRegistrationToCheck->getClassName() ? 1 : -1;
            }
        );

        return $registrations;
    }

    /**
     * @inheritDoc
     */
    public function getAnnotationsForProperty(string $className, string $propertyName): array
    {
        return $this->annotationResolver->getAnnotationsForProperty($className, $propertyName);
    }

    /**
     * @param string[] $paths
     * @param string[]|null $namespacesToUse
     */
    private static function getClassesIn(array $paths, ?array $namespacesToUse): array
    {
        $classes = [];
        foreach ($paths as $path) {
            $files = self::getDirContents($path);

            foreach ($files as $file) {
                if (preg_match_all(self::CLASS_NAMESPACE_REGEX, file_get_contents($file), $results)) {
                    $namespace = isset($results[1][0]) ? trim($results[1][0]) : '';
                    $namespace = trim($namespace, "\t\n\r\\");

                    if (is_null($namespacesToUse) || self::isInAvailableNamespaces($namespacesToUse, $namespace)) {
                        $classes[] = $namespace . '\\' . basename($file, '.php');
                    }
                }
            }
        }
        return $classes;
    }

    private static function getRegisteredClassesForNamespaces(
        string $rootProjectDir,
        AutoloadNamespaceParser $autoloadNamespaceParser,
        array $namespacesToUse
    ): array {
        if ($namespacesToUse === []) {
            return [];
        }

        $rootProjectDir = self::getRealRootCatalog($rootProjectDir, $rootProjectDir);
        $namespacesToUse = array_map(fn (string $namespace) => trim($namespace, "\t\n\r\\"), $namespacesToUse);

        /** @var ClassLoader $autoloader */
        $autoloader = require($rootProjectDir . '/vendor/autoload.php');

        if ($autoloader->isClassMapAuthoritative()) {
            return array_values(
                \array_filter(
                    array_keys($autoloader->getClassMap()),
                    fn (string $className) => self::isInAvailableNamespaces($namespacesToUse, $className)
                )
            );
        } else {
            $paths = [];

            $autoloadPsr4 = require($rootProjectDir . '/vendor/composer/autoload_psr4.php');
            $autoloadPsr0 = require($rootProjectDir . '/vendor/composer/autoload_namespaces.php');
            $paths = array_merge($paths, $autoloadNamespaceParser->getFor($namespacesToUse, $autoloadPsr4, true));
            $paths = array_merge($paths, $autoloadNamespaceParser->getFor($namespacesToUse, $autoloadPsr0, false));

            $paths = array_unique($paths);

            return self::getClassesIn($paths, $namespacesToUse);
        }
    }

    private function isAbstractClass(array $classAnnotations): bool
    {
        foreach ($classAnnotations as $classAnnotation) {
            if ($classAnnotation == $this->isAbstractAnnotation) {
                return true;
            }
        }

        return false;
    }

    public static function getRealRootCatalog(string $rootProjectDir, string $originalRootProjectDir): string
    {
        $rootProjectDir = realpath(rtrim($rootProjectDir, '/'));
        while ($rootProjectDir !== false && ! file_exists($rootProjectDir . DIRECTORY_SEPARATOR . '/vendor/autoload.php')) {
            if ($rootProjectDir === DIRECTORY_SEPARATOR) {
                self::throwNotFound($originalRootProjectDir);
            }

            $rootProjectDir = realpath($rootProjectDir . DIRECTORY_SEPARATOR . '..');
        }

        if ($rootProjectDir === false) {
            self::throwNotFound($originalRootProjectDir);
        }

        return $rootProjectDir;
    }

    public function getCacheMessagingFileNameBasedOnConfig(
        string $pathToRootCatalog,
        BootstrapConfiguration $bootstrapConfiguration,
        array $configurationVariables,
        bool $enableTesting
    ): string {
        $fileSha = '';

        foreach ($this->registeredClasses() as $class) {
            $fileSha .= $class . (self::$fileContentHashesOfLoadedClasses[$class] ??= self::fileContentHashOf($class));
        }

        $composerLockPath = rtrim($pathToRootCatalog, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'composer.lock';
        if (file_exists($composerLockPath)) {
            $fileSha .= hash_file(self::FILE_CONTENT_HASH_ALGORITHM, $composerLockPath);
        }

        $fileSha .= sha1(serialize($bootstrapConfiguration));
        $fileSha .= sha1(serialize($this->skipClosures($configurationVariables)));
        $fileSha .= $enableTesting ? 'true' : 'false';

        return 'ecotone' . DIRECTORY_SEPARATOR . sha1($fileSha);
    }

    private static function fileContentHashOf(string $class): string
    {
        $filePath = (new ReflectionClass($class))->getFileName();

        return $filePath !== false && is_file($filePath) && is_readable($filePath) ? hash_file(self::FILE_CONTENT_HASH_ALGORITHM, $filePath) : '';
    }

    /**
     * @param array<string, mixed> $configuration
     */
    private function skipClosures(iterable $configuration): array
    {
        $configurationVariables = [];
        foreach ($configuration as $key => $value) {
            if (is_iterable($value)) {
                $configurationVariables[$key] = $this->skipClosures($value);
            } elseif ($value instanceof Closure) {
                $configurationVariables[$key] = 'Closure';
            } else {
                $configurationVariables[$key] = $value;
            }
        }

        return $configurationVariables;
    }
}
