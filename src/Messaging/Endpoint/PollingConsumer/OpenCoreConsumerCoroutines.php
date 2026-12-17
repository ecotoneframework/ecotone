<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Endpoint\PollingConsumer;

use Closure;
use Ecotone\Messaging\Support\LicensingException;

/**
 * licence Apache-2.0
 */
final class OpenCoreConsumerCoroutines implements ConsumerCoroutines
{
    public function consume(string $endpointId, int $coroutines, Closure $createConsumer): void
    {
        throw self::refusalWithoutEnterpriseLicence(endpointId: $endpointId, coroutines: $coroutines);
    }

    public static function refusalWithoutEnterpriseLicence(string $endpointId, int $coroutines): LicensingException
    {
        return LicensingException::create(
            "Consumer `{$endpointId}` is set to consume on {$coroutines} coroutines, which is available only with an Ecotone Enterprise licence, and this application runs without one. "
            . 'Either provide a licence key (see https://docs.ecotone.tech/enterprise), '
            . 'or consume one message at a time: leave out the `coroutines` option of ecotone:run, ExecutionPollingMetadata::withCoroutines() and PollingMetadata::withCoroutines(). '
            . 'To handle more messages at once without a licence, start more processes of this consumer.'
        );
    }
}
