<?php

declare(strict_types=1);

namespace Coronet;

use Throwable;

class AuthStore
{
    protected string $baseToken = '';

    protected ?Record $baseModel = null;

    /** @var array<int, callable(string, ?Record): void> */
    private array $onChangeCallbacks = [];

    private int $nextCallbackId = 1;

    public function token(): string
    {
        return $this->baseToken;
    }

    public function record(): ?Record
    {
        return $this->baseModel;
    }

    public function isValid(): bool
    {
        return !Jwt::isTokenExpired($this->token());
    }

    public function isSuperuser(): bool
    {
        $payload = Jwt::getTokenPayload($this->token());
        if (($payload['type'] ?? null) !== 'auth') {
            return false;
        }
        $record = $this->record();
        $collectionName = $record !== null ? $record->collectionName : '';
        if ($collectionName === '_superusers') {
            return true;
        }
        if ($collectionName === '' && isset($payload['collectionId']) && is_string($payload['collectionId'])) {
            return $payload['collectionId'] === 'pbc_3142635823';
        }

        return false;
    }

    /**
     * @param Record|array<string, mixed>|null $record
     */
    public function save(string $token, Record|array|null $record = null): void
    {
        $this->baseToken = $token;
        if (is_array($record)) {
            $record = new Record($record);
        }
        $this->baseModel = $record;
        $this->triggerChange();
    }

    public function clear(): void
    {
        $this->baseToken = '';
        $this->baseModel = null;
        $this->triggerChange();
    }

    /**
     * Registers a change callback and returns an unsubscribe callable.
     *
     * @param callable(string, ?Record): void $callback
     * @return callable(): void
     */
    public function onChange(callable $callback, bool $fireImmediately = false): callable
    {
        $id = $this->nextCallbackId++;
        $this->onChangeCallbacks[$id] = $callback;
        if ($fireImmediately) {
            $callback($this->token(), $this->record());
        }

        return function () use ($id): void {
            unset($this->onChangeCallbacks[$id]);
        };
    }

    protected function triggerChange(): void
    {
        foreach ($this->onChangeCallbacks as $callback) {
            try {
                $callback($this->token(), $this->record());
            } catch (Throwable) {
                // listener errors must not break the store
            }
        }
    }
}
