<?php

declare(strict_types=1);

namespace Ecotone\Test\Flow\Fixture;

use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\DecisionModel;
use Ecotone\Api\Attribute\InitialState;

/**
 * licence Apache-2.0
 */
#[DecisionModel]
final readonly class FlowReadonlyCourseCapacity
{
    public function __construct(
        public int $capacity,
        public int $seatsTaken,
    ) {
    }

    #[InitialState]
    public static function initialState(): self
    {
        return new self(0, 0);
    }

    #[Apply]
    public static function defined(FlowCourseDefined $event, self $state): self
    {
        return new self($event->capacity, $state->seatsTaken);
    }

    #[Apply]
    public static function enrolled(FlowStudentEnrolled $event, self $state): self
    {
        return new self($state->capacity, $state->seatsTaken + 1);
    }
}
