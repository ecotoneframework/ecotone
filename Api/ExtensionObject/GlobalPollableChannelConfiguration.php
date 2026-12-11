<?php

declare(strict_types=1);

namespace Ecotone\Api\ExtensionObject;

use Ecotone\Messaging\Handler\Recoverability\RetryTemplate;

/**
 * licence Apache-2.0
 */
final class GlobalPollableChannelConfiguration
{
    private function __construct(
        public readonly RetryTemplate $retryTemplate,
        public readonly bool $collectorEnabled = true,
        public readonly ?string $errorChannelName = null,
    ) {
    }

    public static function createWithDefaults(): self
    {
        return new self(self::defaultRetry());
    }

    public static function create(RetryTemplateBuilder $retryTemplate): self
    {
        return new self($retryTemplate->build());
    }

    public static function neverRetry(): self
    {
        return new self(RetryTemplate::createNeverRetry());
    }

    public function withCollector(bool $collectorEnabled): self
    {
        return new self(...[...get_object_vars($this), 'collectorEnabled' => $collectorEnabled]);
    }

    public function withErrorChannel(string $errorChannelName): self
    {
        return new self(...[...get_object_vars($this), 'errorChannelName' => $errorChannelName]);
    }

    private static function defaultRetry(): RetryTemplate
    {
        return RetryTemplateBuilder::exponentialBackOff(1, 20)
            ->maxRetries(2)
            ->build();
    }
}
