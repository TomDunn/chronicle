<?php

declare(strict_types=1);

namespace Faest\Chronicle\Data;

use Faest\Chronicle\Contracts\Payload;

/** @template-covariant TData of array<array-key, mixed> = array<array-key, mixed> */
final class ArrayPayload implements Payload
{
    /**
     * @param  TData  $payload
     */
    public function __construct(
        private array $payload,
    ) {}

    /**
     * @template TInput of array<array-key, mixed>
     *
     * @param  TInput  $payload
     * @return self<TInput>
     */
    public static function make(array $payload): self
    {
        return new self($payload);
    }

    public static function type(): string
    {
        return '__chronicle_array_payload';
    }

    /**
     * @return TData
     */
    public function jsonSerialize(): array
    {
        return $this->payload;
    }

    /**
     * @return TData
     */
    public function value(): array
    {
        return $this->payload;
    }

    /**
     * Deserialize JSON into a typed payload instance.
     *
     * @template TInput of array<array-key, mixed>
     *
     * @param  TInput  $data
     * @return self<TInput>
     */
    public static function fromPayload(array $data): self
    {
        return self::make($data);
    }
}
