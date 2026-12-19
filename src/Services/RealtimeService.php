<?php

declare(strict_types=1);

namespace Coronet\Services;

use Coronet\Client;
use Coronet\ClientResponseError;
use Coronet\HttpRequest;
use Coronet\Util;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class RealtimeService
{
    private const KNOWN_OPTIONS = [
        'query',
        'params',
        'headers',
        'requestKey',
        '$cancelKey',
        '$autoCancel',
        'fetch',
        'body',
        'cache',
        'credentials',
        'integrity',
        'keepalive',
        'method',
        'mode',
        'redirect',
        'referrer',
        'referrerPolicy',
        'signal',
        'window',
    ];

    private const RECONNECT_INTERVALS = [0.2, 0.3, 0.5, 1.0, 1.2, 1.5, 2.0];

    public string $clientId = '';

    public mixed $onDisconnect = null;

    /** @var array<string, array<int, array{callback: callable, options: array<string, mixed>}>> */
    private array $subscriptions = [];

    private int $nextId = 1;

    /** @var list<string> */
    private array $lastSentSubscriptions = [];

    private int $reconnectAttempts = 0;

    private bool $connected = false;

    private bool $stopRequested = false;

    private bool $disconnectRequested = false;

    private bool $subscriptionsDirty = false;

    private string $lastAuthToken = '';

    public function __construct(public Client $client)
    {
    }

    public function isConnected(): bool
    {
        return $this->connected && $this->clientId !== '';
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
        $key = $this->buildSubscriptionKey($topic, $options);
        $id = $this->nextId++;
        if (!isset($this->subscriptions[$key])) {
            $this->subscriptions[$key] = [];
        }
        $this->subscriptions[$key][$id] = ['callback' => $callback, 'options' => $options];
        if ($this->connected) {
            $this->subscriptionsDirty = true;
        }

        return function () use ($key, $id): void {
            if (!isset($this->subscriptions[$key][$id])) {
                return;
            }
            unset($this->subscriptions[$key][$id]);
            if ($this->subscriptions[$key] === []) {
                unset($this->subscriptions[$key]);
            }
            if ($this->connected) {
                $this->subscriptionsDirty = true;
            }
        };
    }

    public function unsubscribe(?string $topic = null): void
    {
        if ($topic === null || $topic === '') {
            $this->subscriptions = [];
            if ($this->connected) {
                $this->subscriptionsDirty = true;
            }

            return;
        }
        $removed = false;
        foreach ($this->matchingTopicKeys($topic) as $key) {
            unset($this->subscriptions[$key]);
            $removed = true;
        }
        if ($removed && $this->connected) {
            $this->subscriptionsDirty = true;
        }
    }

    public function unsubscribeByPrefix(string $prefix): void
    {
        $removed = false;
        foreach (array_keys($this->subscriptions) as $key) {
            $stringKey = (string) $key;
            if (str_starts_with($stringKey . '?', $prefix)) {
                unset($this->subscriptions[$stringKey]);
                $removed = true;
            }
        }
        if ($removed && $this->connected) {
            $this->subscriptionsDirty = true;
        }
    }

    /**
     * Blocking SSE listen loop. Opens GET /api/realtime, waits for PB_CONNECT,
     * posts the active subscriptions and dispatches events until the timeout
     * expires, $until returns true, stop() is called or all subscriptions are
     * removed. Reconnects on drop using the JS SDK backoff.
     */
    public function listen(?float $seconds = null, ?callable $until = null): void
    {
        $this->stopRequested = false;
        $this->disconnectRequested = false;
        $this->subscriptionsDirty = false;
        $this->reconnectAttempts = 0;
        $this->lastAuthToken = $this->client->authStore->token();

        if ($seconds !== null && $seconds <= 0) {
            return;
        }
        $deadline = $seconds !== null ? microtime(true) + $seconds : null;
        $url = $this->client->buildUrl('/api/realtime');

        try {
            while (true) {
                if ($this->stopRequested || $this->disconnectRequested || $this->deadlineReached($deadline)) {
                    break;
                }
                if ($this->subscriptionKeys() === []) {
                    break;
                }

                $this->connectAndStream($deadline, $until);

                if ($this->stopRequested || $this->disconnectRequested || $this->deadlineReached($deadline)) {
                    break;
                }
                if ($this->clientId === '' && $this->reconnectAttempts === 0) {
                    throw new ClientResponseError(
                        $url,
                        0,
                        [],
                        false,
                        new RuntimeException('Failed to establish realtime connection.'),
                    );
                }
                if ($this->subscriptionKeys() === []) {
                    $this->disconnectRequested = true;
                    break;
                }

                $hadClientId = $this->clientId !== '';
                $activeKeys = $this->subscriptionKeys();
                $this->connected = false;
                $this->clientId = '';
                $this->lastSentSubscriptions = [];
                if ($hadClientId) {
                    $this->invokeOnDisconnect($activeKeys);
                }

                $attempt = $this->reconnectAttempts;
                $delay = self::RECONNECT_INTERVALS[min($attempt, count(self::RECONNECT_INTERVALS) - 1)];
                $this->reconnectAttempts = $attempt + 1;
                if ($deadline !== null) {
                    $remaining = $deadline - microtime(true);
                    if ($remaining <= 0) {
                        break;
                    }
                    $delay = min($delay, $remaining);
                }
                usleep((int) round($delay * 1_000_000));
            }
        } finally {
            $this->closeConnection(true);
            $this->stopRequested = false;
            $this->disconnectRequested = false;
            $this->subscriptionsDirty = false;
            $this->reconnectAttempts = 0;
        }
    }

    public function stop(): void
    {
        $this->stopRequested = true;
    }

    private function connectAndStream(?float $deadline, ?callable $until): void
    {
        $url = $this->client->buildUrl('/api/realtime');
        $headers = [
            'Accept' => 'text/event-stream',
            'Accept-Language' => $this->client->lang,
        ];
        $token = $this->client->authStore->token();
        if ($token !== '') {
            $headers['Authorization'] = $token;
        }
        $timeout = 0.0;
        if ($deadline !== null) {
            $timeout = max(0.001, $deadline - microtime(true));
        }
        $request = new HttpRequest('GET', $url, $headers, null, $timeout);

        $buffer = '';
        $eventType = '';
        $eventId = '';
        /** @var list<string> $dataLines */
        $dataLines = [];
        $streamError = null;

        $onChunk = function (string $chunk) use (
            &$buffer,
            &$eventType,
            &$eventId,
            &$dataLines,
            &$streamError,
            $deadline,
            $until,
        ): bool {
            if ($this->stopRequested || $this->disconnectRequested) {
                return false;
            }
            if ($this->deadlineReached($deadline)) {
                $this->stopRequested = true;

                return false;
            }

            $buffer .= $chunk;
            while (($pos = strpos($buffer, "\n")) !== false) {
                $line = substr($buffer, 0, $pos);
                $buffer = substr($buffer, $pos + 1);
                if (str_ends_with($line, "\r")) {
                    $line = substr($line, 0, -1);
                }
                if ($line === '') {
                    if ($eventType !== '' || $eventId !== '' || $dataLines !== []) {
                        $type = $eventType !== '' ? $eventType : 'message';
                        $data = implode("\n", $dataLines);
                        $id = $eventId;
                        $eventType = '';
                        $eventId = '';
                        $dataLines = [];
                        try {
                            $this->handleEvent($type, $id, $data, $deadline, $until);
                        } catch (Throwable $e) {
                            $streamError = $e;

                            return false;
                        }
                        if ($this->stopRequested || $this->disconnectRequested) {
                            return false;
                        }
                        if ($this->deadlineReached($deadline)) {
                            $this->stopRequested = true;

                            return false;
                        }
                    }
                    continue;
                }
                if ($line[0] === ':') {
                    continue;
                }
                $colon = strpos($line, ':');
                if ($colon === false) {
                    $field = $line;
                    $value = '';
                } else {
                    $field = substr($line, 0, $colon);
                    $value = substr($line, $colon + 1);
                    if ($value !== '' && $value[0] === ' ') {
                        $value = substr($value, 1);
                    }
                }
                if ($field === 'event') {
                    $eventType = $value;
                } elseif ($field === 'data') {
                    $dataLines[] = $value;
                } elseif ($field === 'id') {
                    $eventId = $value;
                }
            }

            return true;
        };

        try {
            $response = $this->client->transport->stream($request, $onChunk);
        } catch (Throwable $e) {
            if ($this->stopRequested || $this->disconnectRequested || $this->deadlineReached($deadline)) {
                return;
            }
            if ($this->reconnectAttempts === 0) {
                $this->connected = false;
                $this->clientId = '';
                $this->lastSentSubscriptions = [];

                throw new ClientResponseError($url, 0, [], false, $e);
            }

            return;
        }

        if ($streamError !== null) {
            if ($this->reconnectAttempts === 0) {
                $this->connected = false;
                $this->clientId = '';
                $this->lastSentSubscriptions = [];
                if ($streamError instanceof ClientResponseError) {
                    throw $streamError;
                }

                throw new ClientResponseError($url, 0, [], false, $streamError);
            }

            return;
        }

        if ($response->status >= 400) {
            $data = [];
            if (trim($response->body) !== '') {
                $decoded = json_decode($response->body, true);
                if (is_array($decoded)) {
                    $data = $decoded;
                }
            }
            if ($this->reconnectAttempts === 0) {
                $this->connected = false;
                $this->clientId = '';
                $this->lastSentSubscriptions = [];

                throw new ClientResponseError($url, $response->status, $data);
            }

            return;
        }

        if ($this->deadlineReached($deadline)) {
            $this->stopRequested = true;
        }
    }

    private function handleEvent(
        string $type,
        string $id,
        string $data,
        ?float $deadline,
        ?callable $until,
    ): void {
        $parsed = $this->parseEventData($data);

        if ($type === 'PB_CONNECT') {
            $dataClientId = '';
            if (isset($parsed['clientId']) && is_scalar($parsed['clientId'])) {
                $dataClientId = (string) $parsed['clientId'];
            }
            $newClientId = $id !== '' ? $id : $dataClientId;
            $this->clientId = $newClientId;
            $this->connected = $newClientId !== '';
            $this->lastSentSubscriptions = [];
            $this->reconnectAttempts = 0;
            $this->sendSubscriptions();
            $this->dispatchToKeys($this->matchingTopicKeys('PB_CONNECT'), $parsed);
            $this->afterEvent($deadline, $until);

            return;
        }

        $listeners = $this->subscriptions[$type] ?? [];
        foreach ($listeners as $entry) {
            try {
                ($entry['callback'])($parsed);
            } catch (Throwable) {
                // listener errors must not break the connection
            }
        }
        $this->afterEvent($deadline, $until);
    }

    private function afterEvent(?float $deadline, ?callable $until): void
    {
        $this->syncSubscriptionsIfDirty();
        if ($this->stopRequested || $this->disconnectRequested) {
            return;
        }
        $this->checkAuthTokenChange();
        if ($this->deadlineReached($deadline)) {
            $this->stopRequested = true;

            return;
        }
        if ($until !== null && $until()) {
            $this->stopRequested = true;
        }
    }

    /**
     * @param list<string> $keys
     * @param array<mixed, mixed> $data
     */
    private function dispatchToKeys(array $keys, array $data): void
    {
        foreach ($keys as $key) {
            if (!isset($this->subscriptions[$key])) {
                continue;
            }
            foreach ($this->subscriptions[$key] as $entry) {
                try {
                    ($entry['callback'])($data);
                } catch (Throwable) {
                    // listener errors must not break other listeners
                }
            }
        }
    }

    /**
     * @return array<mixed, mixed>
     */
    private function parseEventData(string $data): array
    {
        if ($data === '') {
            return [];
        }
        try {
            $decoded = json_decode($data, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }

    private function sendSubscriptions(): void
    {
        if (!$this->connected || $this->clientId === '') {
            return;
        }
        $keys = $this->subscriptionKeys();
        if ($keys === []) {
            return;
        }
        if ($keys === $this->lastSentSubscriptions) {
            return;
        }
        $this->client->send('/api/realtime', [
            'method' => 'POST',
            'body' => [
                'clientId' => $this->clientId,
                'subscriptions' => $keys,
            ],
        ]);
        $this->lastSentSubscriptions = $keys;
    }

    private function syncSubscriptionsIfDirty(): void
    {
        if (!$this->subscriptionsDirty) {
            return;
        }
        $this->subscriptionsDirty = false;
        if (!$this->connected || $this->clientId === '') {
            return;
        }
        if ($this->subscriptionKeys() === []) {
            $this->disconnectRequested = true;
            $this->stopRequested = true;

            return;
        }
        $this->sendSubscriptions();
    }

    private function checkAuthTokenChange(): void
    {
        $token = $this->client->authStore->token();
        if ($token === $this->lastAuthToken) {
            return;
        }
        $this->lastAuthToken = $token;
        if (!$this->connected || $this->clientId === '' || $this->subscriptionKeys() === []) {
            return;
        }
        $this->lastSentSubscriptions = [];
        try {
            $this->sendSubscriptions();
        } catch (Throwable) {
            // failed auth resubmission will be retried on reconnect
        }
    }

    private function closeConnection(bool $notify): void
    {
        $activeKeys = $this->subscriptionKeys();
        $hadClient = $this->clientId !== '';
        $this->connected = false;
        $this->clientId = '';
        $this->lastSentSubscriptions = [];
        if ($notify && $hadClient) {
            $this->invokeOnDisconnect($activeKeys);
        }
    }

    /**
     * @param list<string> $activeSubscriptions
     */
    private function invokeOnDisconnect(array $activeSubscriptions): void
    {
        $callback = $this->onDisconnect;
        if ($callback !== null && is_callable($callback)) {
            try {
                $callback($activeSubscriptions);
            } catch (Throwable) {
                // user callback errors must not break cleanup
            }
        }
    }

    private function deadlineReached(?float $deadline): bool
    {
        return $deadline !== null && microtime(true) >= $deadline;
    }

    /**
     * @return list<string>
     */
    private function subscriptionKeys(): array
    {
        $keys = [];
        foreach (array_keys($this->subscriptions) as $key) {
            if ($this->subscriptions[(string) $key] !== []) {
                $keys[] = (string) $key;
            }
        }

        return $keys;
    }

    /**
     * @return list<string>
     */
    private function matchingTopicKeys(string $topic): array
    {
        $prefix = str_contains($topic, '?') ? $topic : $topic . '?';
        $result = [];
        foreach (array_keys($this->subscriptions) as $key) {
            $stringKey = (string) $key;
            if (str_starts_with($stringKey . '?', $prefix)) {
                $result[] = $stringKey;
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function buildSubscriptionKey(string $topic, array $options): string
    {
        $normalized = $this->normalizeSubscribeOptions($options);
        $query = $normalized['query'];
        $headers = $normalized['headers'];
        if ($query === [] && $headers === []) {
            return $topic;
        }
        $payload = [
            'query' => (object) $query,
            'headers' => (object) $headers,
        ];
        $encoded = 'options=' . Util::encodeURIComponent(Util::jsonEncode($payload));

        return $topic . (str_contains($topic, '?') ? '&' : '?') . $encoded;
    }

    /**
     * @param array<string, mixed> $options
     * @return array{query: array<string, mixed>, headers: array<string, mixed>}
     */
    private function normalizeSubscribeOptions(array $options): array
    {
        $query = [];
        if (isset($options['query']) && is_array($options['query'])) {
            foreach ($options['query'] as $key => $value) {
                $query[(string) $key] = $value;
            }
        }
        $headers = [];
        if (isset($options['headers']) && is_array($options['headers'])) {
            foreach ($options['headers'] as $key => $value) {
                $headers[(string) $key] = $value;
            }
        }
        foreach ($options as $key => $value) {
            if (!is_string($key) || in_array($key, self::KNOWN_OPTIONS, true)) {
                continue;
            }
            $query[$key] = $value;
        }

        return ['query' => $query, 'headers' => $headers];
    }
}
