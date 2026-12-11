<?php

namespace Test\Ecotone\Modelling\Fixture\CommandHandler\MultiMethod;

use Ecotone\Api\Attribute\CommandHandler;

/**
 * licence Apache-2.0
 */
class MultiMethodServiceCommandHandlerExample
{
    #[CommandHandler('register', '1')]
    public function doAction1(array $data): void
    {
    }

    #[CommandHandler('register', '2')]
    public function doAction2(array $data): void
    {
    }
}
