<?php

declare(strict_types=1);

namespace Coronet;

use ArrayAccess;
use ArrayIterator;
use IteratorAggregate;
use JsonSerializable;
use Traversable;

/**
 * A PocketBase/Coronet record.
 *
 * @implements ArrayAccess<string, mixed>
 * @implements IteratorAggregate<string, mixed>
 */
class Record implements ArrayAccess, IteratorAggregate, JsonSerializable
{
    public string $id = '';

    public string $collectionId = '';

    public string $collectionName = '';

    /** @var array<string, mixed> */
    protected array $data;

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(array $data = [])
    {
        $this->data = $data;
        $this->syncIdentity();
    }

    /**
     * Reads a field value (supports dot notation), returning $default when
     * missing or null.
     */
    public function get(string $field, mixed $default = null): mixed
    {
        if ($field === '') {
            return $this->data;
        }
        $current = $this->data;
        foreach (explode('.', $field) as $part) {
            if (is_array($current)) {
                if (!array_key_exists($part, $current)) {
                    return $default;
                }
                $current = $current[$part];
            } elseif ($current instanceof self) {
                if (!array_key_exists($part, $current->data)) {
                    return $default;
                }
                $current = $current->data[$part];
            } else {
                return $default;
            }
        }
        if ($current === null) {
            return $default;
        }
        if (is_array($current) && array_key_exists('id', $current) && self::isAssoc($current)) {
            return new self($current);
        }

        return $current;
    }

    /**
     * Returns the expanded relation for the given name as a Record, a list of
     * Records, or null.
     *
     * @return Record|list<Record>|null
     */
    public function expand(string $name): Record|array|null
    {
        $expand = $this->data['expand'] ?? null;
        if (!is_array($expand) || !array_key_exists($name, $expand)) {
            return null;
        }
        $value = $expand[$name];
        if ($value instanceof self) {
            return $value;
        }
        if (!is_array($value)) {
            return null;
        }
        if (array_is_list($value)) {
            $records = [];
            foreach ($value as $item) {
                if ($item instanceof self) {
                    $records[] = $item;
                } elseif (is_array($item)) {
                    $records[] = new self($item);
                }
            }

            return $records;
        }

        return new self($value);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->data;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->data;
    }

    public function offsetExists(mixed $offset): bool
    {
        return array_key_exists((string) $offset, $this->data);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->data[(string) $offset] ?? null;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        if ($offset === null) {
            $index = count($this->data);
            $key = '_' . $index;
            while (array_key_exists($key, $this->data)) {
                $index++;
                $key = '_' . $index;
            }
            $this->data[$key] = $value;
        } else {
            $this->data[(string) $offset] = $value;
        }
        $this->syncIdentity();
    }

    public function offsetUnset(mixed $offset): void
    {
        unset($this->data[(string) $offset]);
        $this->syncIdentity();
    }

    public function __get(string $name): mixed
    {
        return $this->data[$name] ?? null;
    }

    public function __isset(string $name): bool
    {
        return isset($this->data[$name]);
    }

    /**
     * @return Traversable<string, mixed>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->data);
    }

    private function syncIdentity(): void
    {
        $this->id = isset($this->data['id']) && is_scalar($this->data['id']) ? (string) $this->data['id'] : '';
        $this->collectionId = isset($this->data['collectionId']) && is_scalar($this->data['collectionId'])
            ? (string) $this->data['collectionId']
            : '';
        $this->collectionName = isset($this->data['collectionName']) && is_scalar($this->data['collectionName'])
            ? (string) $this->data['collectionName']
            : '';
    }

    /**
     * @param array<mixed, mixed> $value
     */
    private static function isAssoc(array $value): bool
    {
        return !array_is_list($value);
    }
}
