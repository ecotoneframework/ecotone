<?php

declare(strict_types=1);

namespace Ecotone\Api\ExtensionObject;

use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Messaging\Channel\DynamicChannel\DynamicMessageChannel;
use Ecotone\Messaging\Channel\DynamicChannel\InternalChannelResolver;
use Ecotone\Messaging\Channel\DynamicChannel\ReceivingStrategy\CustomReceivingStrategy;
use Ecotone\Messaging\Channel\DynamicChannel\ReceivingStrategy\NoReceivingStrategy;
use Ecotone\Messaging\Channel\DynamicChannel\ReceivingStrategy\RoundRobinReceivingStrategy;
use Ecotone\Messaging\Channel\DynamicChannel\ReceivingStrategy\SkippingReceivingStrategy;
use Ecotone\Messaging\Channel\DynamicChannel\SendingStrategy\CustomSendingStrategy;
use Ecotone\Messaging\Channel\DynamicChannel\SendingStrategy\HeaderSendingStrategy;
use Ecotone\Messaging\Channel\DynamicChannel\SendingStrategy\NoSendingStrategy;
use Ecotone\Messaging\Channel\DynamicChannel\SendingStrategy\RoundRobinSendingStrategy;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\MessagingContainerBuilder;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Gateway\MessagingEntrypointService;
use Ecotone\Messaging\Handler\ChannelResolver;
use Ecotone\Messaging\Handler\Logger\LoggingGateway;
use Ecotone\Messaging\Support\Assert;

/**
 * licence Enterprise
 *
 * Use requires an Ecotone Enterprise licence (see LICENSE-ENTERPRISE; trial: https://ecotone.tech/pricing).
 *
 * @link https://docs.ecotone.tech/modelling/asynchronous-handling/dynamic-message-channels
 */
final class DynamicMessageChannelBuilder implements MessageChannelBuilder
{
    /**
     * @param MessageChannelBuilder[] $internalMessageChannels
     * @param string[] $receivingChannelNames
     * @param string[] $sendingChannelNames
     */
    private function __construct(
        private readonly string     $thisMessageChannelName,
        private readonly Definition $channelSendingStrategy,
        private readonly Definition $channelReceivingStrategy,
        public readonly array       $internalMessageChannels = [],
        public readonly array       $receivingChannelNames = [],
        public readonly array       $sendingChannelNames = [],
    ) {
        Assert::allInstanceOfType($internalMessageChannels, MessageChannelBuilder::class);
    }

    /**
     * @param string[] $receivingChannelNames
     * @param string[] $sendingChannelNames
     */
    public static function createRoundRobinWithDifferentChannels(
        string $thisMessageChannelName,
        array $sendingChannelNames,
        array $receivingChannelNames,
    ): self {
        return new self(
            $thisMessageChannelName,
            new Definition(RoundRobinSendingStrategy::class, [$sendingChannelNames]),
            new Definition(RoundRobinReceivingStrategy::class, [$receivingChannelNames]),
            receivingChannelNames: $receivingChannelNames,
            sendingChannelNames: $sendingChannelNames,
        );
    }

    public function hasReceiveStrategy(): bool
    {
        return ! ($this->channelReceivingStrategy->getClassName() === NoReceivingStrategy::class);
    }

    /**
     * @param string[] $channelNames
     */
    public static function createRoundRobin(
        string $thisMessageChannelName,
        array $channelNames = [],
    ): self {
        return new self(
            $thisMessageChannelName,
            new Definition(RoundRobinSendingStrategy::class, [$channelNames]),
            new Definition(RoundRobinReceivingStrategy::class, [$channelNames]),
            receivingChannelNames: $channelNames,
            sendingChannelNames: $channelNames,
        );
    }

    public static function createNoStrategy(string $thisMessageChannelName): self
    {
        return new self(
            $thisMessageChannelName,
            new Definition(NoSendingStrategy::class, [$thisMessageChannelName]),
            new Definition(NoReceivingStrategy::class, [$thisMessageChannelName]),
        );
    }

    public static function createWithSendOnlyStrategy(MessageChannelBuilder $targetMessageChannel): self
    {
        return (new self(
            $targetMessageChannel->getMessageChannelName(),
            new Definition(RoundRobinSendingStrategy::class, [[$targetMessageChannel->getMessageChannelName()]]),
            new Definition(NoReceivingStrategy::class, [$targetMessageChannel->getMessageChannelName()]),
            sendingChannelNames: [$targetMessageChannel->getMessageChannelName()],
        ))->withInternalChannels([
            $targetMessageChannel->getMessageChannelName() => $targetMessageChannel,
        ]);
    }

    /**
     * @param string[] $headerMapping Mapping of header value to channel name. If null header value wil be taken as channel name
     */
    public static function createWithHeaderBasedStrategy(
        string $thisMessageChannelName,
        string $headerName,
        array $headerMapping,
        ?string $defaultChannelName = null,
    ): self {
        return new self(
            $thisMessageChannelName,
            new Definition(HeaderSendingStrategy::class, [
                $headerName,
                $headerMapping,
                $defaultChannelName,
            ]),
            new Definition(RoundRobinReceivingStrategy::class, [array_unique(array_merge(array_values($headerMapping)))]),
            receivingChannelNames: array_values(array_unique(array_values($headerMapping))),
            sendingChannelNames: array_values(array_unique(array_filter([...array_values($headerMapping), $defaultChannelName]))),
        );
    }

    /**
     * @param string[] $channelNames
     */
    public static function createThrottlingStrategy(
        string $thisMessageChannelName,
        string $requestChannelName,
        array $channelNames = [],
    ): self {
        return new self(
            $thisMessageChannelName,
            new Definition(RoundRobinSendingStrategy::class, [$channelNames]),
            new Definition(SkippingReceivingStrategy::class, [
                Reference::to(MessagingEntrypointService::class),
                $thisMessageChannelName,
                new Definition(RoundRobinReceivingStrategy::class, [$channelNames]),
                $requestChannelName,
            ]),
            receivingChannelNames: $channelNames,
            sendingChannelNames: $channelNames,
        );
    }

    /**
     * @param MessageChannelBuilder[] $internalMessageChannels
     */
    public function withInternalChannels(array $internalMessageChannels): self
    {
        return new self(...[...get_object_vars($this), 'internalMessageChannels' => $internalMessageChannels]);
    }

    public function withCustomSendingStrategy(string $requestChannelName): self
    {
        return new self(...[...get_object_vars($this), 'sendingChannelNames' => [], 'channelSendingStrategy' => new Definition(CustomSendingStrategy::class, [
            Reference::to(MessagingEntrypointService::class),
            $requestChannelName,
            Reference::to(MessageBuilder::class),
        ])]);
    }

    /**
     * @param string[]|null $headerMapping Mapping of header value to channel name. If null header value wil be taken as channel name
     */
    public function withHeaderSendingStrategy(string $headerName, ?array $headerMapping = null, ?string $defaultChannelName = null): self
    {
        return new self(...[...get_object_vars($this), 'sendingChannelNames' => array_values(array_unique(array_filter([...array_values($headerMapping ?? []), $defaultChannelName]))), 'channelSendingStrategy' => new Definition(HeaderSendingStrategy::class, [
            $headerName,
            $headerMapping,
            $defaultChannelName,
        ])]);
    }

    public function withCustomReceivingStrategy(string $requestChannelName): self
    {
        return new self(...[...get_object_vars($this), 'receivingChannelNames' => [], 'channelReceivingStrategy' => new Definition(CustomReceivingStrategy::class, [
            Reference::to(MessagingEntrypointService::class),
            $requestChannelName,
        ])]);
    }

    public function compile(MessagingContainerBuilder $builder): Definition|Reference
    {
        if (! $builder->has(InternalChannelResolver::class)) {
            $builder->register(
                InternalChannelResolver::class,
                new Definition(
                    InternalChannelResolver::class,
                    [
                        Reference::to(ChannelResolver::class),
                        array_map(
                            fn (MessageChannelBuilder $channelBuilder, $key) => ['channel' => $channelBuilder->compile($builder), 'name' => is_int($key) ? $channelBuilder->getMessageChannelName() : $key],
                            $this->internalMessageChannels,
                            array_keys($this->internalMessageChannels)
                        ),
                    ]
                )
            );
        }

        return new Definition(
            DynamicMessageChannel::class,
            [
                $this->thisMessageChannelName,
                Reference::to(InternalChannelResolver::class),
                $this->channelSendingStrategy,
                $this->channelReceivingStrategy,
                Reference::to(LoggingGateway::class),
            ]
        );
    }

    public function getMessageChannelName(): string
    {
        return $this->thisMessageChannelName;
    }

    public function isPollable(): bool
    {
        return true;
    }

    public function isStreamingChannel(): bool
    {
        return false;
    }

    public function hasCustomReceivingStrategy(): bool
    {
        return $this->channelReceivingStrategy->getClassName() === CustomReceivingStrategy::class;
    }
}
