<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Endpoint\PollingConsumer;

use Ecotone\Messaging\Config\ConfigurationException;

/**
 * licence Apache-2.0
 */
final class ConsumerCoroutinesGuard
{
    /**
     * @param string[] $streamsConsumed
     * @param list<array{reason: string, wayToHandleMoreAtOnce: string}> $handlersHandlingOneMessageAtATime
     */
    public static function refuseEndpointWhoseMessagesCannotBeHandledAtOnce(string $endpointId, int $coroutines, bool $drainsAQueue, array $streamsConsumed, array $handlersHandlingOneMessageAtATime): void
    {
        if ($coroutines < 1) {
            throw ConfigurationException::create(
                "Consumer `{$endpointId}` cannot consume on {$coroutines} coroutines: a consumer needs at least one. "
                . 'Pass a positive number as `coroutines` of PollingMetadata, or leave it out to consume one message at a time.'
            );
        }
        if ($coroutines === 1) {
            return;
        }
        self::refuseHandlersHandlingOneMessageAtATime(endpointId: $endpointId, coroutines: $coroutines, handlersHandlingOneMessageAtATime: $handlersHandlingOneMessageAtATime);
        if (! $drainsAQueue) {
            throw ConfigurationException::create(
                "Endpoint `{$endpointId}` is set to run on {$coroutines} coroutines, but it runs on a schedule instead of consuming a channel, so every coroutine would run each scheduled execution again. "
                . 'Leave out the `coroutines` option of ecotone:run, ExecutionPollingMetadata::withCoroutines() and PollingMetadata::withCoroutines() for this endpoint. '
                . 'To do its work on coroutines, let it send messages to an #[Asynchronous] handler and run that channel\'s consumer on coroutines.'
            );
        }
        if ($streamsConsumed !== []) {
            $streamsOtherThanTheConsumer = array_diff($streamsConsumed, [$endpointId]);
            $streamsRead = match (count($streamsOtherThanTheConsumer)) {
                0 => 'a stream',
                1 => 'the stream `' . implode('', $streamsOtherThanTheConsumer) . '`',
                default => 'the streams `' . implode('`, `', $streamsOtherThanTheConsumer) . '`',
            };
            throw ConfigurationException::create(
                "Consumer `{$endpointId}` is set to consume on {$coroutines} coroutines, but it reads {$streamsRead} (a RabbitMQ stream or an in-memory streaming channel read directly or through a dynamic channel, or a Kafka topic read through a dynamic channel; a dynamic channel with a custom receiving strategy counts as reading every stream channel of the application), where the position of the last handled message is what gets committed. "
                . 'A coroutine finishing a later message would commit past an earlier message another coroutine is still handling, so that message is never handled when the process stops, and the messages are handled out of order. A dynamic channel takes turns between the channels it reads, so a coroutine waiting for partitions of one Kafka topic stops reading the others. '
                . 'Leave out the `coroutines` option of ecotone:run, ExecutionPollingMetadata::withCoroutines() and PollingMetadata::withCoroutines() for this consumer. '
                . 'To handle more of its messages at once: a Kafka topic is consumed on coroutines by the consumer of its own channel or #[KafkaConsumer], where each coroutine is given its own partitions; a RabbitMQ stream is read in order by one consumer, so let its handler send the work to an #[Asynchronous] queue channel and consume that channel on coroutines. A dynamic channel whose custom receiving strategy reads only queue channels can consume on coroutines when it receives through DynamicMessageChannelBuilder::createRoundRobin(), createRoundRobinWithDifferentChannels() or createThrottlingStrategy() naming those channels.'
            );
        }
    }

    /**
     * @param list<array{reason: string, wayToHandleMoreAtOnce: string}> $handlersHandlingOneMessageAtATime
     */
    private static function refuseHandlersHandlingOneMessageAtATime(string $endpointId, int $coroutines, array $handlersHandlingOneMessageAtATime): void
    {
        foreach ($handlersHandlingOneMessageAtATime as $handler) {
            throw ConfigurationException::create(
                "Consumer `{$endpointId}` is set to consume on {$coroutines} coroutines, but {$handler['reason']} "
                . 'Leave out the `coroutines` option of ecotone:run, ExecutionPollingMetadata::withCoroutines() and PollingMetadata::withCoroutines() for this consumer. '
                . "To handle more messages at once, {$handler['wayToHandleMoreAtOnce']}"
            );
        }
    }
}
