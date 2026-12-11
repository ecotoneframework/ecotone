<?php

namespace Test\Ecotone\Modelling\Fixture\Annotation\QueryHandler\Service;

use Ecotone\Api\Attribute\CommandHandler;
use stdClass;

/**
 * licence Apache-2.0
 */
class ServiceQueryHandlersWithAllowedNotUniqueClassAndInputChannels
{
    #[CommandHandler('some1')]
    public function execute1(stdClass $class): int
    {
    }

    #[CommandHandler('some2')]
    public function execute2(stdClass $class): int
    {
    }
}
