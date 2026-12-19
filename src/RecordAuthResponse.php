<?php

declare(strict_types=1);

namespace Coronet;

class RecordAuthResponse
{
    /**
     * @param array<string, mixed>|null $meta
     */
    public function __construct(
        public string $token,
        public Record $record,
        public ?array $meta = null,
    ) {
    }
}
