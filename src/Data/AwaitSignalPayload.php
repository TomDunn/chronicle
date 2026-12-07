<?php

declare(strict_types=1);

namespace Faest\Chronicle\Data;

use DateTimeImmutable;
use Faest\Chronicle\Contracts\Payload;
use InvalidArgumentException;

final readonly class AwaitSignalPayload implements Payload
{
    public const string TYPE = '__chronicle_await_signal_payload';

    public const string FORMAT = 'Y-m-d\TH:i:s.uP';

    public function __construct(
        public ?DateTimeImmutable $deadline = null,
    ) {}

    public static function type(): string
    {
        return self::TYPE;
    }

    /**
     * @return array{deadline: string|null}
     */
    public function jsonSerialize(): array
    {
        return [
            'deadline' => $this->deadline?->format(self::FORMAT),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromPayload(array $data): static
    {
        $deadline = $data['deadline'] ?? null;

        if ($deadline === null) {
            return new self;
        }

        if (! is_string($deadline) || ($date = DateTimeImmutable::createFromFormat(self::FORMAT, $deadline)) === false) {
            throw new InvalidArgumentException('Invalid deadline in signal wait payload.');
        }

        return new self($date);
    }
}
