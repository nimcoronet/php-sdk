<?php

declare(strict_types=1);

namespace Coronet\Services;

use Coronet\Client;
use InvalidArgumentException;

class RealtimeService
{
    public string $clientId = '';

    public mixed $onDisconnect = null;

    /** @var array<string, array<int, array{callback: callable, options: array<string, mixed>}>> */
    private array $subscriptions = [];

    private int $nextId = 1;

    public function __construct(public Client $client)
    {
    }

    public function isConnected(): bool
    {
        return false;
    }

    /**
     * Registers a subscription listener.
     *
     * @param array<string, mixed> $options
     * @return callable(): void
     */
    public function subscribe(string $topic, callable $callback, array $options = []): callable
    {
        if ($topic === '') {
            throw new InvalidArgumentException('topic must be set.');
        }
        $id = $this->nextId++;
        $this->subscriptions[$topic][$id] = ['callback' => $callback, 'options' => $options];

        return function () use ($topic, $id): void {
            unset($this->subscriptions[$topic][$id]);
            if (isset($this->subscriptions[$topic]) && $this->subscriptions[$topic] === []) {
                unset($this->subscriptions[$topic]);
            }
        };
    }

    public function unsubscribe(?string $topic = null): void
    {
        if ($topic === null || $topic === '') {
            $this->subscriptions = [];

            return;
        }
        foreach (array_keys($this->subscriptions) as $key) {
            if ((string) $key === $topic) {
                unset($this->subscriptions[$key]);
            }
        }
    }

    public function unsubscribeByPrefix(string $prefix): void
    {
        foreach (array_keys($this->subscriptions) as $key) {
            if (str_starts_with((string) $key . '?', $prefix)) {
                unset($this->subscriptions[$key]);
            }
        }
    }

    /**
     * Blocking SSE listen loop (implemented by the realtime worker).
     */
    public function listen(?float $seconds = null, ?callable $until = null): void
    {
        throw new \RuntimeException('Realtime listen() is not implemented yet.');
    }

    public function stop(): void
    {
    }
}
