<?php

declare(strict_types=1);

namespace Esimba\Sdk\Webhook;

/**
 * A webhook whose signature was checked: what happened and to what. Made by Webhooks::verify().
 */
final readonly class WebhookEvent
{
    /**
     * @param string|null             $id        the id of the event. A delivery that is tried again carries the same id:
     *                                           remember the ids you have handled and drop the ones you meet again.
     *                                           Null from a server that sends none; a repeat then comes with the same
     *                                           bytes, and the hash of the raw body serves as the id
     * @param string                  $type      one of EventType::*, or a newer kind as the server names it
     * @param \DateTimeImmutable      $timestamp when the server made the event
     * @param array<array-key, mixed> $data      the `data` field: the line, the bundle, the payment
     * @param array<array-key, mixed> $body      the whole body as the server sent it
     *
     * @internal use Webhooks::verify()
     */
    public function __construct(
        public ?string $id,
        public string $type,
        public \DateTimeImmutable $timestamp,
        public array $data,
        private array $body,
    ) {
    }

    /**
     * The whole body as the server sent it, no field renamed or dropped.
     *
     * @return array<array-key, mixed>
     */
    public function toArray(): array
    {
        return $this->body;
    }
}
