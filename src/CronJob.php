<?php

declare(strict_types=1);

namespace Coronet;

/**
 * A registered cron job returned by `GET /api/crons`.
 *
 * Fields: `id`, `expression`.
 */
class CronJob extends Record
{
    /**
     * @return array<string, mixed>
     */
    public function toJson(): array
    {
        return $this->toArray();
    }
}
