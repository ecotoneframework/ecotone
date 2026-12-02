<?php

declare(strict_types=1);

namespace Ecotone\Modelling\MessageHandling\Distribution\Pulse;

use Closure;
use Composer\InstalledVersions;
use DateTimeInterface;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\Gateway\DistributedBusHeader;
use Ecotone\Api\Gateway\EcotoneClockInterface;
use Ecotone\Api\Messaging\ConfiguredMessagingSystem;
use Ecotone\Api\Messaging\Flow\FlowEdge;
use Ecotone\Api\Messaging\Flow\FlowEdgeKind;
use Ecotone\Api\Messaging\Flow\FlowNodeKind;
use Ecotone\Api\Messaging\Flow\MessageFlowGraph;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Messaging\Support\InvalidArgumentException;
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
final class PulseSnapshot
{
    public const SCHEMA_VERSION = 2;
    public const ROUTING_KEY = 'ecotone.pulse.snapshot';
    public const REPLY_ROUTING_KEY = 'ecotone.pulse.snapshot_received';
    public const PROBE_BUDGET_IN_MILLISECONDS = 2000;
    public const CORE_KEYS = ['schemaVersion', 'serviceName', 'takenAt', 'overview', 'flowGraph', 'topology', 'channels', 'tenancy', 'tenant', 'sectionErrors', 'packages', 'consumers', 'digests', 'partial'];

    /**
     * @param array<array{referenceName: string, commandMapping: array<string, string>, eventSubscriptions: array<array{channel: string, subscriptionKeys: string[], excludePublishingServices: string[], includePublishingServices: string[]}>, asynchronousChannel: string|null}> $serviceMaps
     * @param list<array{name: string, kind: string, transport: string|null, probeGroup: string|null, destination: string|null, tenantScoped: bool}> $channels
     * @param array<string, PulseChannelProbe> $probes
     * @param array<string, PulseSnapshotSection> $tenantIndependentSections
     * @param array<string, PulseSnapshotSection> $tenantScopedSections
     * @param array{header: string, tenants: list<string>}|array{} $tenancy
     * @param array{enterprise: bool, expiresAt: string, testing: bool} $licence
     * @param list<array{name: string, composerPackage: string, features: list<array<string, mixed>>}> $packages
     * @param list<array{name: string, value: string, scope: string, target: ?string}> $consumerFeatures
     * @param array<string, list<string>> $endpointsByChannel
     */
    public function __construct(
        private string $serviceName,
        private string $pulseServiceName,
        private string $framework,
        private array $serviceMaps,
        private array $channels,
        private array $probes,
        private array $tenantIndependentSections,
        private array $tenantScopedSections,
        private array $tenancy,
        private array $licence,
        private array $packages,
        private array $consumerFeatures,
        private array $endpointsByChannel,
        private ConfiguredMessagingSystem $messagingSystem,
        private EcotoneClockInterface $clock,
        private PulseSectionIsolation $sectionIsolation,
    ) {
    }

    /**
     * @param array<string, mixed> $headers
     */
    public function snapshotJson(string $payload, ?string $sourceService, array $headers): string
    {
        $this->authorizeRequestFrom($sourceService);

        return self::encoded($this->answer(tenant: $this->tenantOfScopedRequest($headers), onlySections: null, knownDigests: $this->knownDigestsOf($payload)));
    }

    /**
     * @param list<string> $sections
     * @param array<string, mixed> $actionResult
     * @param array<string, mixed> $headers
     */
    public function sectionsJson(array $sections, array $actionResult, ?string $sourceService, array $headers): string
    {
        $this->authorizeRequestFrom($sourceService);

        return self::encoded([...$this->answer(tenant: $this->tenantOfScopedRequest($headers), onlySections: $sections, knownDigests: []), ...$actionResult]);
    }

    /**
     * @param array<string, mixed> $headers
     */
    public function tenantOfScopedRequest(array $headers): ?string
    {
        if (! $this->isMultiTenant() || ! isset($headers[$this->tenancy['header']])) {
            return null;
        }

        return $this->advertisedTenant($headers[$this->tenancy['header']]);
    }

    private function isMultiTenant(): bool
    {
        return $this->tenancy !== [];
    }

    private function advertisedTenant(mixed $tenant): string
    {
        if (! is_string($tenant) || ! in_array($tenant, $this->tenancy['tenants'], true)) {
            $named = is_scalar($tenant) ? (string) $tenant : get_debug_type($tenant);
            throw InvalidArgumentException::create("Service {$this->serviceName} was asked by Pulse for tenant `{$named}`, but it advertises only " . implode(', ', $this->tenancy['tenants']) . ", so the answer would come from the default connection and be shown as that tenant. Ask for one of the advertised tenants, or add `{$named}` to the tenant mapping of MultiTenantConfiguration.");
        }

        return $tenant;
    }

    /**
     * @return array<string, string>
     */
    private function knownDigestsOf(string $payload): array
    {
        $request = json_decode($payload, true);
        if (! is_array($request) || ! array_key_exists('known', $request)) {
            return [];
        }

        $known = $request['known'];
        if (! is_array($known) || ($known !== [] && array_is_list($known)) || array_filter($known, static fn (mixed $digest): bool => ! is_string($digest)) !== []) {
            throw InvalidArgumentException::create("A Pulse snapshot request names the sections Pulse already holds as `known`, a JSON object of section name to the digest of that section, but `{$payload}` was sent. Send {\"known\": {\"flowGraph\": \"<digest>\"}}, taking each digest from `digests` of an earlier snapshot, or send {} to receive every section.");
        }

        return $known;
    }

    /**
     * @param list<string>|null $onlySections
     * @param array<string, string> $knownDigests
     * @return array<string, mixed>
     */
    private function answer(?string $tenant, ?array $onlySections, array $knownDigests): array
    {
        $asked = static fn (string $sectionName): bool => $onlySections === null || in_array($sectionName, $onlySections, true);
        $sections = [];
        $digests = [];
        $sectionErrors = [];

        foreach ($this->describedSections($tenant) as $sectionName => $describe) {
            if ($asked($sectionName)) {
                $section = $describe();
                $digests[$sectionName] = self::digestOf($section);
                $sections[$sectionName] = $section;
            }
        }
        foreach ($this->registeredSections($tenant) as $sectionName => $parts) {
            if (! $asked($sectionName)) {
                continue;
            }
            try {
                $revision = $this->revisionOf($parts);
                if ($revision !== null && ($knownDigests[$sectionName] ?? null) === $revision) {
                    $digests[$sectionName] = $revision;
                    continue;
                }
                $section = $this->readOf($parts);
                $digests[$sectionName] = $revision ?? self::digestOf($section);
                $sections[$sectionName] = $section;
            } catch (Throwable $exception) {
                $sectionErrors[$sectionName] = $exception->getMessage();
            }
        }

        return [
            'schemaVersion' => self::SCHEMA_VERSION,
            'serviceName' => $this->serviceName,
            'takenAt' => $this->clock->now()->format(DateTimeInterface::ATOM),
            ...($tenant === null ? [] : ['tenant' => $tenant]),
            ...self::differingFrom($knownDigests, $sections, $digests),
            ...($sectionErrors === [] ? [] : ['sectionErrors' => $sectionErrors]),
            'digests' => $digests,
            ...($onlySections === null ? [] : ['partial' => true]),
        ];
    }

    /**
     * @param array<string, string> $knownDigests
     * @param array<string, array<mixed>> $sections
     * @param array<string, string> $digests
     * @return array<string, array<mixed>>
     */
    private static function differingFrom(array $knownDigests, array $sections, array $digests): array
    {
        return array_filter($sections, static fn (string $sectionName): bool => ($knownDigests[$sectionName] ?? null) !== $digests[$sectionName], ARRAY_FILTER_USE_KEY);
    }

    /**
     * @param list<PulseSnapshotSection> $parts
     * @return array<mixed>
     */
    private function readOf(array $parts): array
    {
        $section = [];
        foreach ($parts as $part) {
            $section = [...$section, ...$this->sectionIsolation->readOnly($part->snapshot(...))];
        }

        return $section;
    }

    /**
     * @return array<string, Closure(): array<mixed>>
     */
    private function describedSections(?string $tenant): array
    {
        if ($tenant !== null) {
            return ['channels' => fn (): array => $this->channelsWithDepth(forTenant: true)];
        }

        return [
            'overview' => fn (): array => [
                'ecotoneVersion' => InstalledVersions::isInstalled('ecotone/ecotone') ? InstalledVersions::getPrettyVersion('ecotone/ecotone') : null,
                'phpVersion' => PHP_VERSION,
                'framework' => $this->framework,
                'licence' => $this->licence,
            ],
            'flowGraph' => fn (): array => $this->messagingSystem->getMessageFlowGraph()->toArray(),
            'topology' => fn (): array => ['serviceMaps' => $this->serviceMaps],
            'channels' => fn (): array => $this->channelsWithDepth(forTenant: false),
            'consumers' => fn (): array => $this->consumers(),
            'packages' => fn (): array => array_map(
                static fn (array $package): array => [...$package, 'version' => InstalledVersions::isInstalled($package['composerPackage']) ? InstalledVersions::getPrettyVersion($package['composerPackage']) : null],
                $this->packages,
            ),
            ...($this->isMultiTenant() ? ['tenancy' => fn (): array => $this->tenancy] : []),
        ];
    }

    /**
     * @return array<string, list<PulseSnapshotSection>>
     */
    private function registeredSections(?string $tenant): array
    {
        if ($tenant !== null) {
            return array_map(static fn (PulseSnapshotSection $section): array => [$section], $this->tenantScopedSections);
        }

        $sections = array_map(static fn (PulseSnapshotSection $section): array => [$section], $this->tenantIndependentSections);
        if (! $this->isMultiTenant()) {
            foreach ($this->tenantScopedSections as $sectionName => $section) {
                $sections[$sectionName][] = $section;
            }
        }

        return $sections;
    }

    /**
     * @param list<PulseSnapshotSection> $sections
     */
    private function revisionOf(array $sections): ?string
    {
        $revisions = [];
        foreach ($sections as $section) {
            $revision = $this->sectionIsolation->readOnly(static fn (): array => ['revision' => $section->revision()])['revision'];
            if ($revision === null) {
                return null;
            }
            $revisions[] = $revision;
        }

        return md5(implode("\n", $revisions));
    }

    /**
     * @param array<mixed> $section
     */
    private static function digestOf(array $section): string
    {
        return md5(self::encoded($section));
    }

    /**
     * @param array<mixed> $value
     */
    private static function encoded(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function channelsWithDepth(bool $forTenant): array
    {
        $measuredHere = fn (array $channel): bool => ! $this->isMultiTenant() || $channel['tenantScoped'] === $forTenant;
        $namesByGroup = [];
        foreach ($this->channels as $channel) {
            if ($channel['probeGroup'] !== null && $measuredHere($channel)) {
                $namesByGroup[$channel['probeGroup']][$channel['name']] = $channel['destination'];
            }
        }

        $depths = [];
        foreach ($namesByGroup as $group => $destinationByChannel) {
            $depths = [...$depths, ...$this->probe($this->probes[$group], $destinationByChannel)];
        }

        $consumers = $this->messagingSystem->list();
        $handlersByChannel = $this->handlersByChannel();
        $listed = $forTenant ? array_filter($this->channels, static fn (array $channel): bool => $channel['tenantScoped']) : $this->channels;

        return array_values(array_map(
            fn (array $channel): array => [
                'name' => $channel['name'],
                'kind' => $channel['kind'],
                'transport' => $channel['transport'],
                'consumerToRun' => in_array($channel['name'], $consumers, true) ? $channel['name'] : null,
                'handlers' => $handlersByChannel[$channel['name']] ?? [],
                ...($depths[$channel['name']] ?? PulseChannelDepth::unmeasured())->toArray(),
            ],
            $listed
        ));
    }

    /**
     * @return list<array{name: string, kind: string, handlers: list<string>, features: list<array{name: string, value: string, scope: string, handler: ?string}>}>
     */
    private function consumers(): array
    {
        $channelNames = array_column($this->channels, 'name');
        $consumers = [];
        foreach ($this->messagingSystem->list() as $consumerName) {
            $handlers = $this->endpointsByChannel[$consumerName] ?? [];
            $features = [];
            foreach ([[null, PulseConsumerFeature::GLOBAL], [$consumerName, PulseConsumerFeature::GLOBAL], [$consumerName, PulseConsumerFeature::CONSUMER_LEVEL]] as [$target, $scope]) {
                foreach ($this->consumerFeatures as $feature) {
                    if ($feature['target'] === $target && ($target === null || $feature['scope'] === $scope)) {
                        $features[$feature['name']] = ['name' => $feature['name'], 'value' => $feature['value'], 'scope' => $feature['scope'], 'handler' => null];
                    }
                }
            }
            $features = array_values($features);
            foreach ($this->consumerFeatures as $feature) {
                if ($feature['target'] !== null && in_array($feature['target'], $handlers, true)) {
                    $features[] = ['name' => $feature['name'], 'value' => $feature['value'], 'scope' => $feature['scope'], 'handler' => $feature['target']];
                }
            }
            $consumers[] = [
                'name' => $consumerName,
                'kind' => isset($this->endpointsByChannel[$consumerName]) || in_array($consumerName, $channelNames, true) ? 'polling' : 'inbound',
                'handlers' => $handlers,
                'features' => $features,
            ];
        }

        return $consumers;
    }

    /**
     * @return array<string, list<string>>
     */
    private function handlersByChannel(): array
    {
        $graph = $this->messagingSystem->getMessageFlowGraph();
        $handlers = [];
        foreach ($graph->edgesOfKind(FlowEdgeKind::ASYNCHRONOUS) as $edge) {
            $channel = $graph->node($edge->from);
            if ($channel->kind === FlowNodeKind::CHANNEL) {
                $handlers[(string) $channel->attributes['name']][] = $this->handlerDescription($graph, $edge->to);
            }
        }

        return $handlers;
    }

    private function handlerDescription(MessageFlowGraph $graph, string $handlerId): string
    {
        $method = (string) $graph->node($handlerId)->attributes['method'];
        $messages = array_map(static fn (FlowEdge $edge): string => $graph->node($edge->from)->label, $graph->edgesOfKind(FlowEdgeKind::ROUTED_TO, to: $handlerId));

        return $messages === [] ? $method : implode(', ', array_unique($messages)) . ' → ' . $method;
    }

    /**
     * @param array<string, string> $destinationByChannel
     * @return array<string, PulseChannelDepth>
     */
    private function probe(PulseChannelProbe $probe, array $destinationByChannel): array
    {
        $startedAt = hrtime(true);
        try {
            $depths = $probe->depthsOf($destinationByChannel, self::PROBE_BUDGET_IN_MILLISECONDS);
        } catch (Throwable $exception) {
            return array_fill_keys(array_keys($destinationByChannel), PulseChannelDepth::failed($exception->getMessage()));
        }

        $tookInMilliseconds = intdiv(hrtime(true) - $startedAt, 1_000_000);
        if ($tookInMilliseconds > self::PROBE_BUDGET_IN_MILLISECONDS) {
            return array_fill_keys(array_keys($destinationByChannel), PulseChannelDepth::failed('Measuring the channel depth took ' . $tookInMilliseconds . ' ms, over the ' . self::PROBE_BUDGET_IN_MILLISECONDS . ' ms budget, so the result was dropped.'));
        }

        return $depths;
    }

    public function isRequestFromPulse(Message $message): bool
    {
        $headers = $message->getHeaders();

        return $headers->containsKey(DistributedBusHeader::DISTRIBUTED_SOURCE_SERVICE_NAME)
            && $headers->get(DistributedBusHeader::DISTRIBUTED_SOURCE_SERVICE_NAME) === $this->pulseServiceName
            && $headers->containsKey(DistributedBusHeader::DISTRIBUTED_ROUTING_KEY)
            && PulseRequest::isRoutedToPulse($headers->get(DistributedBusHeader::DISTRIBUTED_ROUTING_KEY));
    }

    /**
     * @return array{payload: string, headers: array<string, mixed>}|null
     */
    public function failureReplyTo(Message $request, Throwable $cause): ?array
    {
        if (! $this->isRequestFromPulse($request)) {
            return null;
        }

        $headers = $request->getHeaders();
        $payload = json_encode([
            'requestKind' => $headers->get(DistributedBusHeader::DISTRIBUTED_ROUTING_KEY),
            'serviceName' => $this->serviceName,
            'tenant' => $this->tenantRequestedBy($request),
            'message' => $cause->getMessage(),
            'queryId' => $headers->containsKey(PulseRequest::QUERY_ID_HEADER) ? $headers->get(PulseRequest::QUERY_ID_HEADER) : null,
            'tracingId' => $headers->containsKey(MessageHeaders::TRACING_ID) ? $headers->get(MessageHeaders::TRACING_ID) : null,
            'failedAt' => $this->clock->now()->format('c'),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return [
            'payload' => $payload,
            'headers' => [
                ...($headers->containsKey(PulseRequest::QUERY_ID_HEADER) ? [PulseRequest::QUERY_ID_HEADER => $headers->get(PulseRequest::QUERY_ID_HEADER)] : []),
                MessageHeaders::CONTENT_TYPE => MediaType::TEXT_PLAIN,
                MessageHeaders::MESSAGE_CORRELATION_ID => $headers->get(MessageHeaders::MESSAGE_CORRELATION_ID),
                MessageHeaders::PARENT_MESSAGE_ID => $headers->get(MessageHeaders::MESSAGE_ID),
                MessageHeaders::ROUTING_SLIP => DistributedBusHeader::DISTRIBUTED_ROUTING_SLIP_VALUE,
                DistributedBusHeader::DISTRIBUTED_PAYLOAD_TYPE => 'message',
                DistributedBusHeader::DISTRIBUTED_ROUTING_KEY => $headers->containsKey(DistributedBusHeader::DISTRIBUTED_REPLY_ROUTING_KEY) ? $headers->get(DistributedBusHeader::DISTRIBUTED_REPLY_ROUTING_KEY) : self::REPLY_ROUTING_KEY,
                DistributedBusHeader::DISTRIBUTED_SOURCE_SERVICE_NAME => $this->serviceName,
                DistributedBusHeader::DISTRIBUTED_TARGET_SERVICE_NAME => $this->pulseServiceName,
            ],
        ];
    }

    private function tenantRequestedBy(Message $request): ?string
    {
        if (! $this->isMultiTenant() || ! $request->getHeaders()->containsKey($this->tenancy['header'])) {
            return null;
        }
        $tenant = $request->getHeaders()->get($this->tenancy['header']);

        return is_scalar($tenant) ? (string) $tenant : null;
    }

    public function authorizeRequestFrom(?string $sourceService): void
    {
        if ($sourceService === $this->pulseServiceName) {
            return;
        }

        $received = $sourceService ?? 'no service';
        throw InvalidArgumentException::create("Service {$this->serviceName} was asked for its Pulse snapshot by {$received}, but it only answers the configured Pulse service {$this->pulseServiceName}. Send the request from the Pulse service, or change the accepted service with PulseConfiguration::createWithDefaults(pulseServiceName: '{$received}') in a #[ServiceContext].");
    }
}
