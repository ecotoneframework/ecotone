<?php

declare(strict_types=1);

namespace Ecotone\Api\ExtensionObject;

/**
 * licence Apache-2.0
 */
interface TimeToLiveMessageChannelBuilder
{
    public function supportsTimeToLive(): bool;
}
