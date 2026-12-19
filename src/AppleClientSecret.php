<?php

declare(strict_types=1);

namespace Coronet;

/**
 * Response of `POST /api/settings/apple/generate-client-secret`.
 *
 * Fields: `secret`.
 */
class AppleClientSecret extends Record
{
    /**
     * @return array<string, mixed>
     */
    public function toJson(): array
    {
        return $this->toArray();
    }
}
