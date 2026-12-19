<?php

declare(strict_types=1);

namespace Coronet;

/**
 * A request log entry returned by the logs admin API.
 *
 * Fields: `id`, `created`, `level`, `message`, `data` (and `updated`, which
 * is present as an empty string for parity with the other SDKs).
 */
class LogEntry extends Record
{
    public function __get(string $name): mixed
    {
        if ($name === 'updated') {
            $value = parent::__get($name);

            return $value ?? '';
        }

        return parent::__get($name);
    }

    /**
     * @return array<string, mixed>
     */
    public function toJson(): array
    {
        return $this->toArray();
    }
}
