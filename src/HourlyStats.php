<?php

declare(strict_types=1);

namespace Coronet;

/**
 * One bucket of `GET /api/logs/stats`.
 *
 * Fields: `date`, `total`.
 */
class HourlyStats extends Record
{
    /**
     * @return array<string, mixed>
     */
    public function toJson(): array
    {
        return $this->toArray();
    }
}
