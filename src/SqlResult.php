<?php

declare(strict_types=1);

namespace Coronet;

/**
 * Response of `POST /api/sql`.
 */
class SqlResult extends Record
{
    public int $execTime = 0;

    public int $affectedRows = 0;

    /** @var list<SqlColumn> */
    public array $columns = [];

    /** @var list<list<?string>> */
    public array $rows = [];

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(array $data = [])
    {
        parent::__construct($data);

        $this->execTime = isset($data['execTime']) && is_numeric($data['execTime']) ? (int) $data['execTime'] : 0;
        $this->affectedRows = isset($data['affectedRows']) && is_numeric($data['affectedRows'])
            ? (int) $data['affectedRows']
            : 0;

        $this->columns = [];
        if (isset($data['columns']) && is_array($data['columns'])) {
            foreach ($data['columns'] as $column) {
                if ($column instanceof SqlColumn) {
                    $this->columns[] = $column;
                } elseif (is_array($column)) {
                    /** @var array<string, mixed> $column */
                    $this->columns[] = new SqlColumn($column);
                }
            }
        }

        $this->rows = [];
        if (isset($data['rows']) && is_array($data['rows'])) {
            foreach ($data['rows'] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $normalizedRow = [];
                foreach ($row as $cell) {
                    $normalizedRow[] = self::cellToString($cell);
                }
                $this->rows[] = $normalizedRow;
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toJson(): array
    {
        return $this->toArray();
    }

    private static function cellToString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return Util::numberToString($value);
        }

        try {
            return Util::jsonEncode($value);
        } catch (\JsonException) {
            return (string) $value;
        }
    }
}
