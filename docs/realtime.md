# Realtime

Realtime uses Server-Sent Events (SSE) over curl. Because PHP is request/response and has no built-in event loop,
realtime in this SDK is a **blocking** model: you register subscriptions, then call `listen()` to consume events.

!!! warning "Do not use `listen()` inside a normal web request"
    `listen()` blocks the PHP process until its timeout expires, `$until()` returns true, `stop()` is called, or all
    subscriptions are removed. Running it inside a regular HTTP request will hold a PHP-FPM/Apache worker and the
    user's request open, and may hit `max_execution_time` or buffering limits. Run it from a CLI worker, daemon,
    queue consumer, or a long-running console command instead.

## Collection subscriptions

`RecordService::subscribe($topic, $callback, $options = [])` listens for record events in a collection. The topic is
`"*"` for all records or a specific record id. It returns an unsubscribe callable `callable(): void`:

```php
$posts = $pb->collection('posts');

$unsubscribe = $posts->subscribe('*', static function (array $event): void {
    $action = $event['action'] ?? '';
    $record = $event['record'] ?? [];
    if ($action === 'create') {
        echo "Created {$record['id']}\n";
    } elseif ($action === 'update') {
        echo "Updated {$record['id']}\n";
    } elseif ($action === 'delete') {
        echo "Deleted {$record['id']}\n";
    }
});

// Start the blocking loop (for example in a CLI worker)
try {
    $pb->realtime->listen(30.0); // consume events for up to 30 seconds
} finally {
    $unsubscribe();
}
```

Each collection event callback receives an associative array with `action` (`create`, `update` or `delete`) and
`record` (the record data array).

`RecordService::unsubscribe(?string $topic = null): void` removes subscriptions for `{collection}/{topic}`, or all
subscriptions of that collection when `$topic` is null/empty.

### Subscription options

`posts->subscribe('*', $callback, $options)` forwards `query` and `headers` as subscription options. The SDK encodes
them into the subscription key as a JSON `?options=` query parameter, matching the JS SDK:

```php
$unsubscribeFiltered = $posts->subscribe(
    '*',
    static function (array $event): void {
        echo ($event['record']['title'] ?? '') . "\n";
    },
    [
        'query' => ['filter' => "status = 'published'", 'fields' => 'id,title'],
        'headers' => ['X-Client' => 'php'],
    ],
);
```

### Unsubscribing

```php
$unsubscribe();                    // remove one listener
$posts->unsubscribe();             // all topics of this collection
$posts->unsubscribe('RECORD_ID');  // one topic of this collection
$pb->realtime->unsubscribe('posts/*');
$pb->realtime->unsubscribe();      // all subscriptions
$pb->realtime->unsubscribeByPrefix('posts');
```

- `RealtimeService::subscribe(string $topic, callable $callback, array $options = []): callable` registers a
  listener and returns `callable(): void`. Empty topics throw `InvalidArgumentException`. Multiple listeners on the
  same topic/key share one server subscription.
- `RealtimeService::unsubscribe(?string $topic = null): void` removes all listeners for a topic (including option
  variants) or all subscriptions when the topic is null/empty.
- `RealtimeService::unsubscribeByPrefix(string $prefix): void` removes subscriptions whose key starts with the
  prefix.

## Blocking loop

`$pb->realtime->listen(?float $seconds = null, ?callable $until = null): void` opens `GET /api/realtime`, waits for
the `PB_CONNECT` event (carrying the SSE event id / `clientId`), posts the active subscriptions to
`POST /api/realtime`, and dispatches events until:

- `$seconds` elapses (pass `null` for no total time limit; use a stop signal, `$until` or `stop()`),
- `$until()` returns true (checked after each event),
- `$pb->realtime->stop()` is called (for example from a signal handler or a callback), or
- all subscriptions have been removed.

```php
use Coronet\Client;

$pb = new Client(getenv('CORONET_URL') ?: 'http://127.0.0.1:8090');

$pb->collection('posts')->subscribe('*', static function (array $event): void {
    echo json_encode($event) . "\n";
});

// Long-running worker; stop() can be called from a signal handler
$pb->realtime->listen(seconds: null, until: static function (): bool {
    return false;
});
```

`onDisconnect` (callable) receives the active subscription keys when the connection is closed:

```php
$pb->realtime->onDisconnect = static function (array $activeSubscriptions): void {
    echo 'Disconnected with active subscriptions: ' . implode(', ', $activeSubscriptions);
};
```

`$pb->realtime->isConnected(): bool` reports whether the SSE connection is established and the `PB_CONNECT`
handshake has completed; `$pb->realtime->clientId` is the current connection client id (empty when disconnected).
`$pb->realtime->stop(): void` requests the loop to stop; it is reset when `listen()` is called again.

## Low-level realtime service

For raw topics outside a collection, use `$pb->realtime->subscribe($topic, $callback, $options = [])`:

```php
$rawUnsubscribe = $pb->realtime->subscribe('posts/*', static function (array $data): void {
    echo json_encode($data) . "\n";
});
```

Listener exceptions are caught and ignored so one failing listener does not break the connection or other listeners.

## Connection lifecycle

- **Handshake:** `GET /api/realtime` with `Accept: text/event-stream` (and `Authorization` when signed in); the server
  emits a `PB_CONNECT` event whose event id (or `clientId` field in the data) becomes the connection client id. The
  client then submits `{"clientId": "...", "subscriptions": [...]}` to `POST /api/realtime`.
- **Subscriptions:** Listeners added or removed while connected are re-posted after the next event; removing the last
  subscription ends the loop.
- **Reconnect:** On network or server errors the client disconnects, waits with a backoff (`200`, `300`, `500`,
  `1000`, `1200`, `1500`, then `2000` ms), reconnects and resubmits all current subscriptions.
- **Auth changes:** When `$pb->authStore` changes its token, active subscriptions are re-posted with the new
  `Authorization` header.
- **Initial connect errors:** If the first connection attempt fails before any subscriptions are established,
  `listen()` throws `Coronet\ClientResponseError`. Later failures trigger reconnect attempts.
- **Timeouts:** `$seconds` bounds the listen loop; curl's connect timeout for realtime streaming is 30 seconds.
