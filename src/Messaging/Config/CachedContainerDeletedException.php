<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Config;

use Throwable;

/**
 * licence Apache-2.0
 * @internal
 */
final class CachedContainerDeletedException extends ConfigurationException
{
    public static function at(string $cachePath, Throwable $failure): self
    {
        return self::createFromPreviousException(
            "Ecotone's cached container at \"{$cachePath}\" was deleted while this process was using it, for example by a cache clear or a deploy, so the services this process has not loaded yet can no longer be loaded. Restart the process: it builds the cache again when it boots. In Symfony, if the cache was deleted by hand, run bin/console cache:clear before restarting it.",
            $failure,
        );
    }

    public static function isReasonOf(Throwable $failure): bool
    {
        for ($reason = $failure; $reason !== null; $reason = $reason->getPrevious()) {
            if ($reason instanceof self) {
                return true;
            }
        }

        return false;
    }
}
