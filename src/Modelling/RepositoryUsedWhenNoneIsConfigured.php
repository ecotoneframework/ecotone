<?php

declare(strict_types=1);

namespace Ecotone\Modelling;

/**
 * licence Apache-2.0
 */
interface RepositoryUsedWhenNoneIsConfigured extends RepositoryBuilder
{
    public function isUsedOnlyWhenNoRepositoryIsConfigured(): bool;
}
