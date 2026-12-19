<?php

declare(strict_types=1);

namespace Coronet;

use ArrayIterator;
use Countable;
use IteratorAggregate;
use JsonSerializable;
use Traversable;

/**
 * @implements IteratorAggregate<int, Record>
 */
class ResultList implements IteratorAggregate, Countable, JsonSerializable
{
    /** @var list<Record> */
    public array $items;

    /**
     * @param list<Record|array<string, mixed>> $items
     */
    public function __construct(
        public int $page = 0,
        public int $perPage = 0,
        public int $totalItems = 0,
        public int $totalPages = 0,
        array $items = [],
    ) {
        $this->items = [];
        foreach ($items as $item) {
            $this->items[] = $item instanceof Record ? $item : new Record($item);
        }
    }

    public function count(): int
    {
        return count($this->items);
    }

    /**
     * @return Traversable<int, Record>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->items);
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'page' => $this->page,
            'perPage' => $this->perPage,
            'totalItems' => $this->totalItems,
            'totalPages' => $this->totalPages,
            'items' => array_map(static fn (Record $record): array => $record->toArray(), $this->items),
        ];
    }
}
