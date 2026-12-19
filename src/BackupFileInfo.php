<?php

declare(strict_types=1);

namespace Coronet;

/**
 * An available backup file entry returned by `GET /api/backups`.
 *
 * Fields: `key`, `size`, `modified`.
 */
class BackupFileInfo extends Record
{
    /**
     * @return array<string, mixed>
     */
    public function toJson(): array
    {
        return $this->toArray();
    }
}
