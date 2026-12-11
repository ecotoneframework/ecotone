<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Config\Annotation\ModuleConfiguration;

use Ecotone\Api\Attribute\Delayed;
use Ecotone\Api\Attribute\TimeToLive;
use Ecotone\Api\ExtensionObject\DelayedMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\TimeToLiveMessageChannelBuilder;
use Ecotone\Api\Scheduling\Duration;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Handler\InterfaceToCall;

/**
 * licence Apache-2.0
 * @internal
 */
final class DeliveryAttributesOnChannels
{
    /**
     * @param string[] $channelNames
     * @param MessageChannelBuilder[] $channelBuilders
     */
    public static function refuseUnsupported(InterfaceToCall $handler, string $endpointId, array $channelNames, array $channelBuilders): void
    {
        $firstChannelName = $channelNames[0] ?? null;
        $firstChannel = null;
        foreach ($channelBuilders as $channelBuilder) {
            if ($channelBuilder->getMessageChannelName() === $firstChannelName) {
                $firstChannel = $channelBuilder;
            }
        }
        if ($firstChannel === null) {
            return;
        }
        $described = "Handler {$handler->getInterfaceName()}::{$handler->getMethodName()} (endpoint `{$endpointId}`)";
        $isCombined = count($channelNames) > 1;
        $listed = "message channel `{$firstChannelName}`";
        $combined = $isCombined ? ', and it is the first of the combined message channels `' . implode('`, `', $channelNames) . '`, the only one a message is ' : '';

        if ($handler->hasAnnotation(Delayed::class) && $firstChannel instanceof DelayedMessageChannelBuilder) {
            if (! $firstChannel->supportsDelayedMessages()) {
                throw ConfigurationException::create("{$described} has #[Delayed], but {$listed} does not delay messages" . ($isCombined ? "{$combined}delayed in" : '') . ', so the message would be handled as soon as it is sent. Remove #[Delayed] from this handler, or ' . ($isCombined ? 'put a message channel that delays messages first.' : 'send it through a message channel that delays messages.'));
            }
            $delay = self::fixedDelayOf($handler);
            $maximumDelay = $firstChannel->maximumDelay();
            if ($delay !== null && $maximumDelay !== null && $delay->isGreaterThan($maximumDelay)) {
                throw ConfigurationException::create("{$described} has #[Delayed] of {$delay->inSeconds()} seconds, but {$listed} delays a message for at most {$maximumDelay->inSeconds()} seconds. Lower the delay to {$maximumDelay->inSeconds()} seconds or less, or send it through a message channel without that limit.");
            }
        }

        if ($handler->hasAnnotation(TimeToLive::class) && $firstChannel instanceof TimeToLiveMessageChannelBuilder && ! $firstChannel->supportsTimeToLive()) {
            throw ConfigurationException::create("{$described} has #[TimeToLive], but {$listed} does not expire messages" . ($isCombined ? "{$combined}expired in" : '') . ', so the message would stay in the channel until it is handled. Remove #[TimeToLive] from this handler, or ' . ($isCombined ? 'put a message channel that expires messages first.' : 'send it through a message channel that expires messages.'));
        }
    }

    private static function fixedDelayOf(InterfaceToCall $handler): ?Duration
    {
        foreach ($handler->getAnnotationsByImportanceOrder(Delayed::class) as $delayed) {
            if ($delayed->headerValue instanceof Duration) {
                return $delayed->headerValue;
            }
            if (is_int($delayed->headerValue)) {
                return Duration::milliseconds($delayed->headerValue);
            }

            return null;
        }

        return null;
    }
}
