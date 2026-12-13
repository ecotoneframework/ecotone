<?php

declare(strict_types=1);

namespace Ecotone\Lite\Test\Configuration;

use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ExtensionObjectResolver;

/**
 * licence Apache-2.0
 */
final class EventStoreKeptInMemory
{
    /**
     * @param object[] $extensionObjects
     */
    public static function isDecidedBy(array $extensionObjects): bool
    {
        return ExtensionObjectResolver::contains(self::class, $extensionObjects);
    }
}
