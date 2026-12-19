<?php

declare(strict_types=1);

namespace Coronet;

/**
 * Column metadata returned by the SQL API.
 *
 * Fields: `name`, `type`, `nullable`.
 */
class SqlColumn extends Record
{
    /**
     * @return array<string, mixed>
     */
    public function toJson(): array
    {
        return $this->toArray();
    }
}
