<?php

declare(strict_types=1);

namespace Coronet;

/**
 * A PocketBase/Coronet collection definition returned by the admin API.
 *
 * Common fields are available as properties (`id`, `name`, `type`, `system`,
 * `listRule`, `viewRule`, `createRule`, `updateRule`, `deleteRule`, `fields`,
 * `indexes`) and through ArrayAccess / get().
 */
class Collection extends Record
{
    public function getString(string $field, string $default = ''): string
    {
        $value = $this->get($field);
        if ($value === null) {
            return $default;
        }
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return $default;
    }

    public function getBoolean(string $field, bool $default = false): bool
    {
        $value = $this->get($field);
        if ($value === null) {
            return $default;
        }
        if (is_bool($value)) {
            return $value;
        }
        if (is_string($value)) {
            if ($value === 'true' || $value === '1') {
                return true;
            }
            if ($value === 'false' || $value === '0' || $value === '') {
                return false;
            }
        }
        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }

        return $default;
    }

    /**
     * @return array<string, mixed>
     */
    public function toJson(): array
    {
        return $this->toArray();
    }
}
