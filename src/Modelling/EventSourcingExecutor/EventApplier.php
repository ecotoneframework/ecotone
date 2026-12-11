<?php

declare(strict_types=1);

namespace Ecotone\Modelling\EventSourcingExecutor;

use Ecotone\Modelling\ApplyMethod;

/**
 * licence Apache-2.0
 */
interface EventApplier
{
    public function initialState(): object;

    /**
     * @param array<string, mixed> $metadata
     */
    public function apply(object $state, ApplyMethod $applyMethod, object $event, array $metadata): object;
}
