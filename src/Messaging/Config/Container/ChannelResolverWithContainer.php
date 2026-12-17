<?php

namespace Ecotone\Messaging\Config\Container;

use Ecotone\Api\Messaging\MessageChannel;
use Ecotone\Messaging\Handler\ChannelResolver;
use Psr\Container\ContainerInterface;

/**
 * licence Apache-2.0
 */
class ChannelResolverWithContainer implements ChannelResolver
{
    public function __construct(private ContainerInterface $container)
    {
    }

    public function resolve(string|MessageChannel $channelName): MessageChannel
    {
        if ($channelName instanceof MessageChannel) {
            return $channelName;
        }

        $channelReference = new ChannelReference($channelName);
        if (! $this->container->has($channelReference)) {
            throw MessageChannelNotFound::create(sprintf('Channel with name "%s" was not found. Have you used correct name and annotated Message Handler correctly?', $channelName));
        }

        return $this->container->get($channelReference);
    }

    public function hasChannelWithName(string $channelName): bool
    {
        $id = (string) new ChannelReference($channelName);
        return $this->container->has($id);
    }
}
