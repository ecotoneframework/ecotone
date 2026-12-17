<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Handler\Logger;

/**
 * licence Apache-2.0
 */
final class LoggedPayloadConversionRegistration
{
    public function __construct(public readonly string $serviceReference)
    {
    }
}
