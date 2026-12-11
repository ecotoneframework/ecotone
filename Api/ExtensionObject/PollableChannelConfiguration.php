<?php

declare(strict_types=1);

namespace Ecotone\Api\ExtensionObject;

use Ecotone\Messaging\Handler\Recoverability\RetryTemplate;

/**
 * licence Apache-2.0
 */
class PollableChannelConfiguration
{
    final private function __construct(
        public readonly string $channelName,
        public readonly RetryTemplate $retryTemplate,
        public readonly bool $collectorEnabled = true,
        public readonly ?string $errorChannelName = null,
    ) {
    }

    public static function createWithDefaults(string $channelName): static
    {
        return new static($channelName, self::defaultRetry());
    }

    public static function create(string $channelName, RetryTemplateBuilder $retryTemplate): static
    {
        return new static($channelName, $retryTemplate->build());
    }

    public static function neverRetry(string $channelName): static
    {
        return new static($channelName, RetryTemplate::createNeverRetry());
    }

    public function withCollector(bool $collectorEnabled): static
    {
        return new static(...[...get_object_vars($this), 'collectorEnabled' => $collectorEnabled]);
    }

    public function withErrorChannel(string $errorChannelName): static
    {
        return new static(...[...get_object_vars($this), 'errorChannelName' => $errorChannelName]);
    }

    private static function defaultRetry(): RetryTemplate
    {
        return RetryTemplateBuilder::exponentialBackOff(1, 20)
            ->maxRetries(2)
            ->build();
    }
}
