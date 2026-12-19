<?php

declare(strict_types=1);

namespace Coronet;

class MemoryAuthStore extends AuthStore
{
    /**
     * @param array<string, mixed>|Record|null $initialRecord
     */
    public function __construct(string $initialToken = '', array|Record|null $initialRecord = null)
    {
        $this->baseToken = $initialToken;
        if (is_array($initialRecord)) {
            $initialRecord = new Record($initialRecord);
        }
        $this->baseModel = $initialRecord;
    }
}
