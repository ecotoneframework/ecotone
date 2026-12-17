<?php

namespace Ecotone\Api\Messaging;

use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\Gateway\EcotoneClockInterface;
use Ecotone\Messaging\MessageHeaderDoesNotExistsException;
use Ecotone\Messaging\Support\Assert;
use Ecotone\Messaging\Support\GenericMessage;
use Ecotone\Messaging\Support\InvalidArgumentException;
use Symfony\Component\Uid\Uuid;

/**
 * licence Apache-2.0
 */
final class MessageBuilder
{
    private mixed $payload = null;
    /** @var array<string, mixed> */
    private array $headers = [];

    public function __construct(private EcotoneClockInterface $clock)
    {
    }

    public function withPayload(mixed $payload): self
    {
        return $this->draft($payload, []);
    }

    public function fromMessage(Message $message): self
    {
        return $this->draft($message->getPayload(), $message->getHeaders()->headers());
    }

    public function fromParentMessage(Message $message): self
    {
        return $this->fromMessage($message)
            ->setHeader(MessageHeaders::MESSAGE_ID, Uuid::v7()->toRfc4122())
            ->removeHeader(MessageHeaders::TIMESTAMP);
    }

    /**
     * @param array<string, mixed> $headers
     */
    private function draft(mixed $payload, array $headers): self
    {
        Assert::notNull($payload, 'Trying to configure message with null payload');
        if ($payload instanceof Message) {
            throw InvalidArgumentException::create("Payload for building message can not be another message for {$payload}");
        }

        $draft = clone $this;
        $draft->payload = $payload;
        $draft->headers = $headers;

        return $draft;
    }

    public function getPayload()
    {
        return $this->payload;
    }

    public function setPayload($payload): self
    {
        Assert::notNull($payload, 'Trying to configure message with null payload');
        if ($payload instanceof Message) {
            throw InvalidArgumentException::create("Payload for building message can not be another message for {$payload}");
        }

        $this->payload = $payload;

        return $this;
    }

    public function setContentType(MediaType $mediaType): self
    {
        $this->setHeader(MessageHeaders::CONTENT_TYPE, $mediaType->toString());

        return $this;
    }

    public function setHeader(string $headerName, $headerValue): self
    {
        if ($headerValue === null) {
            return $this->removeHeader($headerName);
        }

        $this->headers[$headerName] = $headerValue;

        return $this;
    }

    /**
     * @param string[] $routingSlip
     */
    public function setRoutingSlip(array $routingSlip): self
    {
        if (! $routingSlip) {
            return $this->removeHeader(MessageHeaders::ROUTING_SLIP);
        }

        $this->setHeader(MessageHeaders::ROUTING_SLIP, implode(',', $routingSlip));

        return $this;
    }

    public function prependRoutingSlip(array $routingSlip): self
    {
        if (! $routingSlip) {
            return $this;
        }

        $this->setHeader(MessageHeaders::ROUTING_SLIP, implode(',', array_merge($routingSlip, $this->getRoutingSlip())));

        return $this;
    }

    /**
     * @return string[]
     */
    public function getRoutingSlip(): array
    {
        if (! array_key_exists(MessageHeaders::ROUTING_SLIP, $this->headers)) {
            return [];
        }

        return explode(',', $this->headers[MessageHeaders::ROUTING_SLIP]);
    }

    public function setContentTypeIfAbsent(MediaType $mediaType): self
    {
        $this->setHeaderIfAbsent(MessageHeaders::CONTENT_TYPE, $mediaType->toString());

        return $this;
    }

    public function setHeaderIfAbsent(string $headerName, $headerValue): self
    {
        if (! array_key_exists($headerName, $this->headers)) {
            $this->headers[$headerName] = $headerValue;
        }

        return $this;
    }

    /**
     * @param array|string[] $headers
     */
    public function setMultipleHeaders(array $headers): self
    {
        foreach ($headers as $headerName => $header) {
            $this->setHeader($headerName, $header);
        }

        return $this;
    }

    public function removeHeaders(array $headerNames): self
    {
        foreach ($headerNames as $headerName) {
            unset($this->headers[$headerName]);
        }

        return $this;
    }

    public function removeHeader(string $headerName): self
    {
        unset($this->headers[$headerName]);

        return $this;
    }

    public function setReplyChannel(MessageChannel $replyChannel): self
    {
        $this->setHeader(MessageHeaders::REPLY_CHANNEL, $replyChannel);

        return $this;
    }

    public function setErrorChannel(MessageChannel $messageChannel): self
    {
        $this->setHeader(MessageHeaders::ERROR_CHANNEL, $messageChannel);

        return $this;
    }

    public function containsKey(string $headerName): bool
    {
        return array_key_exists($headerName, $this->headers);
    }

    public function getCurrentHeaders(): array
    {
        return $this->headers;
    }

    public function getHeaderWithName(string $name)
    {
        if (! array_key_exists($name, $this->headers)) {
            throw MessageHeaderDoesNotExistsException::create("Tries to retrieve not existing header with name {$name}");
        }

        return $this->headers[$name];
    }

    public function build(): Message
    {
        Assert::notNull($this->payload, 'MessageBuilder is the container service; call withPayload(), fromMessage() or fromParentMessage() on it before build().');
        if (! array_key_exists(MessageHeaders::TIMESTAMP, $this->headers)) {
            $this->headers[MessageHeaders::TIMESTAMP] = $this->clock->now()->unixTime()->inSeconds();
        }

        return GenericMessage::create(
            $this->payload,
            MessageHeaders::create($this->headers)
        );
    }
}
