<?php

declare(strict_types=1);

namespace Coronet;

use JsonException;

/**
 * Auth store backed by framework load/save callbacks. The save callback
 * receives the JSON-serialised state {"token": ..., "record": ...}.
 */
class CallbackAuthStore extends AuthStore
{
    /** @var callable(): (string|array<string, mixed>|null) */
    private $load;

    /** @var callable(string): void */
    private $save;

    public function __construct(callable $load, callable $save)
    {
        $this->load = $load;
        $this->save = $save;
        $this->loadInitialState();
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
        $this->persist($token, $record);
        $this->triggerChange();
    }

    public function clear(): void
    {
        $this->baseToken = '';
        $this->baseModel = null;
        $this->persist('', null);
        $this->triggerChange();
    }

    private function loadInitialState(): void
    {
        $raw = ($this->load)();
        if (is_string($raw) && $raw !== '') {
            try {
                $raw = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $raw = null;
            }
        }
        if (!is_array($raw)) {
            return;
        }
        $this->baseToken = isset($raw['token']) && is_string($raw['token']) ? $raw['token'] : '';
        $recordRaw = $raw['record'] ?? ($raw['model'] ?? null);
        if ($recordRaw instanceof Record) {
            $this->baseModel = $recordRaw;
        } elseif (is_array($recordRaw)) {
            $this->baseModel = new Record($recordRaw);
        }
    }

    private function persist(string $token, ?Record $record): void
    {
        try {
            $serialized = Util::jsonEncode([
                'token' => $token,
                'record' => $record?->toArray(),
            ]);
        } catch (JsonException) {
            $serialized = '{"token":"","record":null}';
        }
        ($this->save)($serialized);
    }
}
