<?php

declare(strict_types=1);

namespace Ecotone\Mcp;

use Ecotone\AnnotationFinder\AnnotationFinder;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\ConsoleCommand;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\ModuleAnnotation;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\WithoutDatabaseTransaction;
use Ecotone\Api\Console\ConsoleWriter;
use Ecotone\Api\ExtensionObject\ErrorHandlerConfiguration;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Messaging\Channel\TransportTypedMessageChannelBuilder;
use Ecotone\Messaging\Config\Annotation\AnnotationModule;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ConsoleCommandModule;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ExtensionObjectResolver;
use Ecotone\Messaging\Config\Configuration;
use Ecotone\Messaging\Config\Container\AttributeDefinition;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\InterfaceToCallReference;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Config\Flow\MessageFlowGraphBuilder;
use Ecotone\Messaging\Config\ModuleReferenceSearchService;
use Ecotone\Messaging\Config\ServiceCacheConfiguration;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;
use Ecotone\Modelling\MessageHandling\Distribution\Pulse\PulseFeature;
use Ecotone\Modelling\MessageHandling\Distribution\Pulse\PulseModule;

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
#[ModuleAnnotation]
final class McpModule implements AnnotationModule
{
    public const COMMAND_NAME = 'ecotone:mcp';

    private const HANDLER_ATTRIBUTES = [CommandHandler::class, EventHandler::class, QueryHandler::class];

    /**
     * @param list<array{0: class-string, 1: string}> $handlerMethods
     */
    private function __construct(private array $handlerMethods)
    {
    }

    public static function create(AnnotationFinder $annotationRegistrationService, InterfaceToCallRegistry $interfaceToCallRegistry): static
    {
        $handlerMethods = [];
        foreach (self::HANDLER_ATTRIBUTES as $handlerAttribute) {
            foreach ($annotationRegistrationService->findAnnotatedMethods($handlerAttribute) as $finding) {
                $handlerMethods[$finding->getClassName() . '::' . $finding->getMethodName()] = [$finding->getClassName(), $finding->getMethodName()];
            }
        }

        return new self(array_values($handlerMethods));
    }

    public function prepare(Configuration $messagingConfiguration, array $extensionObjects, ModuleReferenceSearchService $moduleReferenceSearchService, InterfaceToCallRegistry $interfaceToCallRegistry): void
    {
        if (! $messagingConfiguration->isRunningForEnterpriseLicence()) {
            $messagingConfiguration->registerServiceDefinition(McpServerWithoutLicence::class, new Definition(McpServerWithoutLicence::class));
            self::registerCommand(messagingConfiguration: $messagingConfiguration, serverClass: McpServerWithoutLicence::class, interfaceToCallRegistry: $interfaceToCallRegistry);

            return;
        }
        $serviceName = ExtensionObjectResolver::resolveUnique(className: ServiceConfiguration::class, extensionObjects: $extensionObjects, default: ServiceConfiguration::createWithDefaults())->serviceName;

        $messagingConfiguration->registerServiceDefinition(McpFlowGraph::class, new Definition(McpFlowGraph::class, [new Reference(MessageFlowGraphBuilder::class), $this->handlerSignatures($interfaceToCallRegistry)]));
        $messagingConfiguration->registerServiceDefinition(McpCatalogueTool::class, new Definition(McpCatalogueTool::class, [new Reference(McpFlowGraph::class), $serviceName, self::asynchronousTransports($extensionObjects), self::configurationInEffect($extensionObjects)]));
        $messagingConfiguration->registerServiceDefinition(McpFlowTool::class, new Definition(McpFlowTool::class, [new Reference(McpFlowGraph::class), $serviceName]));

        $messagingConfiguration->registerServiceDefinition(McpApiTool::class, new Definition(McpApiTool::class));
        $tools = [McpCatalogueTool::class, McpFlowTool::class, McpApiTool::class];
        foreach (ExtensionObjectResolver::resolve(McpToolRegistration::class, $extensionObjects) as $registration) {
            $tools[] = $registration->serviceReference;
        }
        $messagingConfiguration->registerServiceDefinition(McpServer::class, new Definition(McpServer::class, [
            array_map(fn (string $tool): Reference => new Reference($tool), $tools),
            $serviceName,
            new Reference(ConsoleWriter::class),
            new Reference(ServiceCacheConfiguration::REFERENCE_NAME),
        ]));
        self::registerCommand(messagingConfiguration: $messagingConfiguration, serverClass: McpServer::class, interfaceToCallRegistry: $interfaceToCallRegistry);
    }

    /**
     * @param class-string $serverClass
     */
    private static function registerCommand(Configuration $messagingConfiguration, string $serverClass, InterfaceToCallRegistry $interfaceToCallRegistry): void
    {
        [$messageHandlerBuilder, $consoleCommandConfiguration] = ConsoleCommandModule::prepareConsoleCommandForReference(
            reference: new Reference($serverClass),
            interfaceToCallReference: new InterfaceToCallReference($serverClass, 'serve'),
            commandName: self::COMMAND_NAME,
            interfaceToCallRegistry: $interfaceToCallRegistry,
            description: 'Runs the Ecotone MCP server on standard input and output, so a coding agent can ask this service for its message catalogue, message flows, failed messages and recorded traces. With cached configuration (production mode), answers after a code change show the configuration from before the change until the Ecotone cache is cleared, and the server says so',
        );
        $messagingConfiguration
            ->registerMessageHandler($messageHandlerBuilder->withEndpointAnnotations([
                new AttributeDefinition(ConsoleCommand::class, [self::COMMAND_NAME]),
                new AttributeDefinition(WithoutDatabaseTransaction::class),
            ]))
            ->registerConsoleCommand($consoleCommandConfiguration);
    }

    /**
     * @return array<string, array{returnsValue: bool, parameters: list<array{0: string, 1: string}>, returnType: ?string}>
     */
    private function handlerSignatures(InterfaceToCallRegistry $interfaceToCallRegistry): array
    {
        $signatures = [];
        foreach ($this->handlerMethods as [$class, $method]) {
            $interface = $interfaceToCallRegistry->getFor($class, $method);
            $returnType = $interface->getReturnType();
            $parameters = [];
            foreach (array_values([...$interface->getInterfaceParameters()]) as $position => $parameter) {
                if ($position === 0 || $parameter->getAnnotations() === []) {
                    $parameters[] = [$parameter->getTypeDescriptor()->toString(), $parameter->getName()];
                }
            }
            $signatures["{$class}::{$method}"] = [
                'returnsValue' => $returnType !== null && ! $returnType->isVoid() && ! in_array($returnType->toString(), ['never', 'null'], true),
                'parameters' => $parameters,
                'returnType' => $returnType?->toString(),
            ];
        }

        return $signatures;
    }

    /**
     * @param object[] $extensionObjects
     * @return array<string, string>
     */
    private static function asynchronousTransports(array $extensionObjects): array
    {
        $transports = [];
        $pulseReplyChannel = PulseModule::replyRouteOf($extensionObjects)['channel'] ?? null;
        foreach (ExtensionObjectResolver::resolve(MessageChannelBuilder::class, $extensionObjects) as $channelBuilder) {
            if ($channelBuilder->isPollable() && $channelBuilder->getMessageChannelName() !== $pulseReplyChannel) {
                $transports[$channelBuilder->getMessageChannelName()] = $channelBuilder instanceof TransportTypedMessageChannelBuilder ? $channelBuilder->transportType() : substr((string) strrchr('\\' . $channelBuilder::class, '\\'), 1);
            }
        }

        return $transports;
    }

    /**
     * @param object[] $extensionObjects
     * @return list<string>
     */
    private static function configurationInEffect(array $extensionObjects): array
    {
        $features = [];
        foreach (ExtensionObjectResolver::resolve(PulseFeature::class, $extensionObjects) as $feature) {
            if (! $feature->enabled) {
                continue;
            }
            $settings = array_map(
                fn ($key, $value): string => $key . ': ' . (is_scalar($value) ? (string) $value : json_encode($value)),
                array_keys($feature->settings),
                $feature->settings,
            );
            $handlers = $feature->handlers === [] ? '' : ' (on ' . implode(', ', array_slice(array_map(fn ($handler): string => is_string($handler) ? $handler : (string) json_encode($handler), $feature->handlers), 0, 8)) . (count($feature->handlers) > 8 ? ', …' : '') . ')';
            $features[] = $feature->name . ($settings === [] ? '' : ' — ' . implode('; ', $settings)) . $handlers;
        }
        $defaultErrorChannel = ExtensionObjectResolver::resolveUnique(className: ServiceConfiguration::class, extensionObjects: $extensionObjects, default: ServiceConfiguration::createWithDefaults())->defaultErrorChannel;
        if ($defaultErrorChannel !== null) {
            foreach (ExtensionObjectResolver::resolve(ErrorHandlerConfiguration::class, $extensionObjects) as $errorHandler) {
                if ($errorHandler->getErrorChannelName() !== $defaultErrorChannel) {
                    $features[] = "Retry schedule of channel {$errorHandler->getErrorChannelName()} is NOT applied to failures, which go to the default error channel {$defaultErrorChannel}";
                }
            }
        }

        return array_values(array_unique($features));
    }

    public function getModuleExtensions(ServiceConfiguration $serviceConfiguration, array $serviceExtensions): array
    {
        return [];
    }

    public function getModulePackageName(): string
    {
        return ModulePackageList::CORE_PACKAGE;
    }
}
