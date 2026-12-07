<?php

declare(strict_types=1);

namespace Faest\Chronicle\Data;

use DateTimeInterface;
use Faest\Chronicle\Exceptions\CorruptJournalException;
use Faest\Chronicle\Facades\Chronicle;
use Faest\Chronicle\Models\JournalEntry;

final readonly class SignalReceived
{
    public function __construct(
        public DateTimeInterface $receivedAt,
        public mixed $payload,
    ) {
        //
    }

    public static function make(JournalEntry $signal): static
    {
        $payload = $signal->payload;

        $deserialized = $payload === null ? null : Chronicle::deserializePayload(
            $signal->payload_type ?? throw new CorruptJournalException("Signal [{$signal->id}] is missing its payload type"),
            $payload,
        );

        return new self($signal->recorded_at, $deserialized);
    }
}
