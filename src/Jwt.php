<?php

declare(strict_types=1);

namespace Coronet;

use JsonException;

final class Jwt
{
    /**
     * Decodes the (unverified) JWT payload. Returns an empty array on failure.
     *
     * @return array<string, mixed>
     */
    public static function getTokenPayload(string $token): array
    {
        if ($token === '') {
            return [];
        }
        $parts = explode('.', $token);
        if (count($parts) < 2) {
            return [];
        }
        try {
            $decoded = self::base64UrlDecode($parts[1]);
            if ($decoded === null) {
                return [];
            }
            $payload = json_decode($decoded, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($payload)) {
                return [];
            }

            /** @var array<string, mixed> $payload */
            return $payload;
        } catch (JsonException) {
            return [];
        }
    }

    /**
     * Loosely checks whether the token is expired (mirrors JS isTokenExpired).
     */
    public static function isTokenExpired(string $token, float $threshold = 0.0): bool
    {
        $payload = self::getTokenPayload($token);
        if ($payload === []) {
            return true;
        }
        $exp = $payload['exp'] ?? null;
        if ($exp === null || $exp === false || $exp === 0 || $exp === '') {
            return false;
        }
        if (!is_int($exp) && !is_float($exp) && !is_numeric($exp)) {
            return false;
        }
        $expiresAt = (float) $exp;
        $now = microtime(true);

        return !($expiresAt - $threshold > $now);
    }

    private static function base64UrlDecode(string $input): ?string
    {
        $remainder = strlen($input) % 4;
        if ($remainder > 0) {
            $input .= str_repeat('=', 4 - $remainder);
        }
        $decoded = base64_decode(strtr($input, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
