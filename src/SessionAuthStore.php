<?php

declare(strict_types=1);

namespace Coronet;

use JsonException;

/**
 * Auth store persisted in $_SESSION under the configured key. It never calls
 * session_start() itself; the application/framework owns the session.
 */
class SessionAuthStore extends AuthStore
{
    private string $key;

    public function __construct(string $key = 'coronet_auth')
    {
        $this->key = $key;
        $state = self::decodeState($_SESSION[$key] ?? null);
        $this->baseToken = $state['token'];
        $this->baseModel = $state['record'];
    }

    public function token(): string
    {
        return $this->readState()['token'];
    }

    public function record(): ?Record
    {
        return $this->readState()['record'];
    }

    /**
     * @param Record|array<string, mixed>|null $record
     */
    public function save(string $token, Record|array|null $record = null): void
    {
        if (is_array($record)) {
            $record = new Record($record);
        }
        $this->baseToken = $token;
        $this->baseModel = $record;
        $_SESSION[$this->key] = $this->serializeState($token, $record);
        $this->triggerChange();
    }

    public function clear(): void
    {
        $this->baseToken = '';
        $this->baseModel = null;
        if (isset($_SESSION)) {
            unset($_SESSION[$this->key]);
        }
        $this->triggerChange();
    }

    /**
     * @return array{token: string, record: ?Record}
     */
    private function readState(): array
    {
        return self::decodeState($_SESSION[$this->key] ?? null);
    }

    private function serializeState(string $token, ?Record $record): string
    {
        try {
            return Util::jsonEncode([
                'token' => $token,
                'record' => $record?->toArray(),
            ]);
        } catch (JsonException) {
            return '{"token":"","record":null}';
        }
    }

    /**
     * @return array{token: string, record: ?Record}
     */
    private static function decodeState(mixed $raw): array
    {
        if (is_string($raw) && $raw !== '') {
            try {
                $raw = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $raw = null;
            }
        }
        if (!is_array($raw)) {
            return ['token' => '', 'record' => null];
        }
        $token = isset($raw['token']) && is_string($raw['token']) ? $raw['token'] : '';
        $recordRaw = $raw['record'] ?? ($raw['model'] ?? null);
        $record = null;
        if ($recordRaw instanceof Record) {
            $record = $recordRaw;
        } elseif (is_array($recordRaw)) {
            $record = new Record($recordRaw);
        }

        return ['token' => $token, 'record' => $record];
    }
}
