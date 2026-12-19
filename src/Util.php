<?php

declare(strict_types=1);

namespace Coronet;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use JsonException;
use JsonSerializable;
use stdClass;
use Stringable;
use UnitEnum;

/**
 * Internal helpers shared by the client and services.
 *
 * @internal
 */
final class Util
{
    private const ENCODE_SAFE = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_.!~*\'()';

    /** JS-compatible encodeURIComponent. */
    public static function encodeURIComponent(string $value): string
    {
        $result = '';
        $length = strlen($value);
        for ($i = 0; $i < $length; $i++) {
            $char = $value[$i];
            if (strpos(self::ENCODE_SAFE, $char) !== false) {
                $result .= $char;
            } else {
                $result .= '%' . strtoupper(bin2hex($char));
            }
        }

        return $result;
    }

    /** Formats a number like JS String()/JSON.stringify() for the common cases. */
    public static function numberToString(int|float $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_nan($value) || is_infinite($value)) {
            return (string) $value;
        }
        $encoded = json_encode($value);
        if (!is_string($encoded)) {
            return (string) $value;
        }

        return $encoded;
    }

    /** Formats a date like JS Date.toISOString() (UTC, milliseconds, Z). */
    public static function formatDateIso(DateTimeInterface $value): string
    {
        $immutable = DateTimeImmutable::createFromInterface($value);
        return $immutable->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    /** Formats a date like the JS SDK's query/filter form (space instead of T). */
    public static function formatDateQuery(DateTimeInterface $value): string
    {
        return str_replace('T', ' ', self::formatDateIso($value));
    }

    /**
     * Recursively converts values to JSON-friendly representations.
     */
    public static function normalizeJsonValue(mixed $value): mixed
    {
        if ($value instanceof DateTimeInterface) {
            return self::formatDateIso($value);
        }
        if ($value instanceof UnitEnum) {
            return $value instanceof \BackedEnum ? $value->value : $value->name;
        }
        if ($value instanceof JsonSerializable) {
            return self::normalizeJsonValue($value->jsonSerialize());
        }
        if ($value instanceof stdClass) {
            $object = new stdClass();
            foreach (get_object_vars($value) as $key => $item) {
                $object->{$key} = self::normalizeJsonValue($item);
            }

            return $object;
        }
        if (is_array($value)) {
            $normalized = [];
            foreach ($value as $key => $item) {
                $normalized[$key] = self::normalizeJsonValue($item);
            }

            return $normalized;
        }
        if (is_object($value)) {
            if ($value instanceof Stringable) {
                return (string) $value;
            }
            $object = new stdClass();
            foreach (get_object_vars($value) as $key => $item) {
                $object->{$key} = self::normalizeJsonValue($item);
            }

            return $object;
        }

        return $value;
    }

    /**
     * Encodes a value as JSON compatible with JS JSON.stringify for common
     * PHP values (dates become ISO strings, assoc arrays become objects).
     *
     * @throws JsonException
     */
    public static function jsonEncode(mixed $value, bool $emptyArrayAsObject = false): string
    {
        $normalized = self::normalizeJsonValue($value);
        if ($emptyArrayAsObject && $normalized === []) {
            return '{}';
        }
        $encoded = json_encode(
            $normalized,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        return $encoded;
    }

    /**
     * Serializes query parameters following the JS SDK's serializeQueryParams.
     *
     * @param array<string, mixed> $params
     */
    public static function serializeQueryParams(array $params): string
    {
        $parts = [];
        foreach ($params as $key => $value) {
            if ($value === null) {
                continue;
            }
            $encodedKey = self::encodeURIComponent((string) $key);
            $isList = is_array($value) && array_is_list($value);
            $values = $isList ? $value : [$value];
            foreach ($values as $item) {
                $prepared = self::prepareQueryParamValue($item);
                if ($prepared === null) {
                    continue;
                }
                $parts[] = $encodedKey . '=' . $prepared;
            }
        }

        return implode('&', $parts);
    }

    private static function prepareQueryParamValue(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof DateTimeInterface) {
            return self::encodeURIComponent(self::formatDateQuery($value));
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value) || is_float($value)) {
            return self::encodeURIComponent(self::numberToString($value));
        }
        if (is_string($value)) {
            return self::encodeURIComponent($value);
        }
        if ($value instanceof Stringable && !$value instanceof JsonSerializable) {
            return self::encodeURIComponent((string) $value);
        }

        return self::encodeURIComponent(self::jsonEncode($value));
    }
}
