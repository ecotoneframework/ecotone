<?php

namespace Ecotone\Api\Messaging;

use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\Gateway\EcotoneClockInterface;
use Ecotone\Messaging\MessageHeaderDoesNotExistsException;
use Ecotone\Messaging\Support\Assert;
use Ecotone\Messaging\Support\GenericMessage;
use Ecotone\Messaging\Support\HeaderAccessor;
use Ecotone\Messaging\Support\InvalidArgumentException;
use Symfony\Component\Uid\Uuid;

/**
 * licence Apache-2.0
 */
final class MessageBuilder
{
    private mixed $payload = null;
    private HeaderAccessor $headerAccessor;

    public function __construct(private EcotoneClockInterface $clock)
    {
        $this->headerAccessor = HeaderAccessor::create();
    }

    public function withPayload(mixed $payload): self
    {
        return $this->draft($payload, HeaderAccessor::create());
    }

    public function fromMessage(Message $message): self
    {
        return $this->draft($message->getPayload(), HeaderAccessor::createFrom($message->getHeaders()));
    }

    public function fromParentMessage(Message $message): self
    {
        return $this->fromMessage($message)
            ->setHeader(MessageHeaders::MESSAGE_ID, Uuid::v7()->toRfc4122())
            ->removeHeader(MessageHeaders::TIMESTAMP);
    }

    private function draft(mixed $payload, HeaderAccessor $headerAccessor): self
    {
        Assert::notNull($payload, 'Trying to configure message with null payload');
        if ($payload instanceof Message) {
            throw InvalidArgumentException::create("Payload for building message can not be another message for {$payload}");
        }

        $draft = new self($this->clock);
        $draft->payload = $payload;
        $draft->headerAccessor = $headerAccessor;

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
        $this->headerAccessor->setHeader($headerName, $headerValue);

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
        if (! $this->headerAccessor->hasHeader(MessageHeaders::ROUTING_SLIP)) {
            return [];
        }

        return explode(',', $this->headerAccessor->getHeader(MessageHeaders::ROUTING_SLIP));
    }

    public function setContentTypeIfAbsent(MediaType $mediaType): self
    {
        $this->setHeaderIfAbsent(MessageHeaders::CONTENT_TYPE, $mediaType->toString());

        return $this;
    }

    public function setHeaderIfAbsent(string $headerName, $headerValue): self
    {
        $this->headerAccessor->setHeaderIfAbsent($headerName, $headerValue);

        return $this;
    }

    /**
     * @param array|string[] $headers
     */
    public function setMultipleHeaders(array $headers): self
    {
        foreach ($headers as $headerName => $header) {
            $this->headerAccessor->setHeader($headerName, $header);
        }

        return $this;
    }

    public function removeHeaders(array $headerNames): self
    {
        foreach ($headerNames as $headerName) {
            $this->headerAccessor->removeHeader($headerName);
        }

        return $this;
    }

    public function removeHeader(string $headerName): self
    {
        $this->headerAccessor->removeHeader($headerName);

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
        return array_key_exists($headerName, $this->getCurrentHeaders());
    }

    public function getCurrentHeaders(): array
    {
        return $this->headerAccessor->headers();
    }

    public function getHeaderWithName(string $name)
    {
        if (! array_key_exists($name, $this->getCurrentHeaders())) {
            throw MessageHeaderDoesNotExistsException::create("Tries to retrieve not existing header with name {$name}");
        }

        return $this->getCurrentHeaders()[$name];
    }

    public function build(): Message
    {
        Assert::notNull($this->payload, 'MessageBuilder is the container service; call withPayload(), fromMessage() or fromParentMessage() on it before build().');
        $this->headerAccessor->setHeaderIfAbsent(MessageHeaders::TIMESTAMP, $this->clock->now()->unixTime()->inSeconds());

        return GenericMessage::create(
            $this->payload,
            MessageHeaders::create(
                $this->headerAccessor->headers()
            )
        );
    }
}
