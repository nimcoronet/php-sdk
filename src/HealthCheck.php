<?php

declare(strict_types=1);

namespace Coronet;

/**
 * Response of `GET /api/health`.
 *
 * Fields: `code`, `message`, `data`.
 */
class HealthCheck extends Record
{
    /**
     * @return array<string, mixed>
     */
    public function toJson(): array
    {
        return $this->toArray();
    }
}
