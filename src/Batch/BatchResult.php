<?php

declare(strict_types=1);

namespace Coronet\Batch;

use ArrayAccess;
use JsonSerializable;

/**
 * Result of a single sub-request in a batch response.
 *
 * @implements ArrayAccess<string, mixed>
 */
class BatchResult implements ArrayAccess, JsonSerializable
{
    public function __construct(
        public int $status = 0,
        public mixed $body = null,
    ) {
    }

    public static function fromArray(mixed $data): self
    {
        if (!is_array($data)) {
            return new self();
        }
        $status = 0;
        if (isset($data['status'])) {
            if (is_int($data['status'])) {
                $status = $data['status'];
            } elseif (is_numeric($data['status'])) {
                $status = (int) $data['status'];
            }
        }

        return new self($status, $data['body'] ?? null);
    }

    /**
     * @return array{status: int, body: mixed}
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'body' => $this->body,
        ];
    }

    /**
     * @return array{status: int, body: mixed}
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function offsetExists(mixed $offset): bool
    {
        return $offset === 'status' || $offset === 'body';
    }

    public function offsetGet(mixed $offset): mixed
    {
        return match ($offset) {
            'status' => $this->status,
            'body' => $this->body,
            default => null,
        };
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        if ($offset === 'status') {
            $this->status = is_numeric($value) ? (int) $value : 0;
        } elseif ($offset === 'body') {
            $this->body = $value;
        }
    }

    public function offsetUnset(mixed $offset): void
    {
        if ($offset === 'status') {
            $this->status = 0;
        } elseif ($offset === 'body') {
            $this->body = null;
        }
    }
}
