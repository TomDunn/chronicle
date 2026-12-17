<?php

declare(strict_types=1);

namespace Faest\Chronicle\Data;

use DateTimeInterface;
use Faest\Chronicle\Contracts\Payload;
use Faest\Chronicle\Exceptions\CorruptJournalException;
use Faest\Chronicle\Facades\Chronicle;
use Faest\Chronicle\Models\JournalEntry;

/** @template-covariant TPayload of Payload|null = Payload|null */
final readonly class SignalReceived
{
    /** @param TPayload $payload */
    public function __construct(
        public DateTimeInterface $receivedAt,
        public mixed $payload,
    ) {
        //
    }

    /** @return self<Payload|null> */
    public static function make(JournalEntry $signal): self
    {
        $payload = $signal->payload;

        $deserialized = $payload === null ? null : Chronicle::deserializePayload(
            $signal->payload_type ?? throw new CorruptJournalException("Signal [{$signal->id}] is missing its payload type"),
            $payload,
        );

        return new self($signal->recorded_at, $deserialized);
    }
}
