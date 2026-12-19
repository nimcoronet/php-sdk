<?php

declare(strict_types=1);

namespace Coronet\Tests\Support;

final class TestJwt
{
    public static function fake(string $payload): string
    {
        $header = self::base64UrlEncode('{"alg":"HS256","typ":"JWT"}');
        $body = self::base64UrlEncode($payload);

        return $header . '.' . $body . '.signature';
    }

    public static function future(
        string $id = 'u1',
        string $collectionId = 'c1',
        string $type = 'auth',
        int $expiresInSeconds = 3600,
    ): string {
        $exp = time() + $expiresInSeconds;

        return self::fake(json_encode([
            'id' => $id,
            'collectionId' => $collectionId,
            'type' => $type,
            'exp' => $exp,
        ], JSON_THROW_ON_ERROR));
    }

    public static function expired(string $collectionId = 'c1', string $type = 'auth'): string
    {
        $exp = time() - 60;

        return self::fake(json_encode([
            'id' => 'u1',
            'collectionId' => $collectionId,
            'type' => $type,
            'exp' => $exp,
        ], JSON_THROW_ON_ERROR));
    }

    public static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
