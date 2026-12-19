# Client

The main entry point is `Coronet\Client`.

```php
use Coronet\Client;

$pb = new Client('https://example.com');
```

## Constructor options

```php
use Coronet\Client;
use Coronet\MemoryAuthStore;

$pb = new Client(
    baseURL: 'https://example.com',
    authStore: new MemoryAuthStore(), // default in-memory store
    lang: 'en-US',                    // sent as Accept-Language
    transport: null,                  // defaults to CurlTransport
    timeout: 30,                      // seconds, also used as connect timeout
);
```

| Parameter | Default | Description |
| --- | --- | --- |
| `$baseURL` | `'/'` | Server URL; may include a subdomain or path prefix such as `https://example.com/t/acme` |
| `$authStore` | `MemoryAuthStore()` | Auth store holding the token and record |
| `$lang` | `'en-US'` | Value sent in the `Accept-Language` header |
| `$transport` | `CurlTransport()` | HTTP transport implementing `HttpTransport` |
| `$timeout` | `30` | Request timeout in seconds (`int` or `float`) |

The public properties `baseURL`, `authStore`, `lang`, `transport` and `timeout` can be read and changed on the
client; changing `baseURL` affects subsequent requests. `baseURL` is also the property used by the services and
`buildUrl()`.

## Services and helpers

```php
$pb->collection('posts');   // RecordService, cached per collection id/name
$pb->admins();              // alias for $pb->collection('_superusers')
$pb->collections;           // CollectionService
$pb->settings;              // SettingsService
$pb->logs;                  // LogService
$pb->backups;               // BackupService
$pb->crons;                 // CronService
$pb->health;                // HealthService
$pb->sql;                   // SqlService
$pb->files;                 // FileService
$pb->realtime;              // RealtimeService
$pb->createBatch();         // BatchService builder
```

## URL building

```php
$pb->buildUrl('/api/health');
// https://example.com/api/health

$pb->buildUrl('/api/logs', ['perPage' => 10]);
// https://example.com/api/logs?perPage=10
```

`buildUrl(string $path, array $query = []): string` joins `baseURL` and `path` while preserving path prefixes.
The optional query array is serialized using the same rules as the official JS SDK:

- `null` values are skipped.
- Arrays repeat the key (`tag=a&tag=b`).
- Booleans become `true` / `false`.
- Dates (`DateTimeInterface`) are formatted in UTC as `YYYY-MM-DD HH:MM:SS.SSSZ` and URL-encoded.
- Nested arrays/objects are JSON-encoded and URL-encoded.

## Filtering

`$pb->filter(string $raw, array $params = []): string` replaces `{:name}` placeholders using the same escaping
rules as the official JS SDK:

```php
use DateTimeImmutable;

$filter = $pb->filter(
    "title ~ {:q} && created > {:d}",
    ['q' => "O'Reilly", 'd' => new DateTimeImmutable('2024-01-01T00:00:00Z')],
);
```

- Strings are wrapped in single quotes and `'` is escaped as `\'`.
- `null` becomes `null`.
- Booleans and numbers are unquoted.
- `DateTimeInterface` values become UTC `'YYYY-MM-DD HH:MM:SS.SSSZ'` strings.
- Other values are JSON-encoded, wrapped in single quotes, with `'` escaped.

## Raw requests

```php
$response = $pb->send('/api/collections/posts/records', [
    'method' => 'GET',
    'query' => ['page' => 1, 'perPage' => 10, 'sort' => '-created'],
    'headers' => ['X-Custom' => 'value'],
]);
$raw = $pb->send('/api/health');
$data = $pb->send('/api/collections/posts/records', [
    'method' => 'POST',
    'body' => ['title' => 'Hello'],
]);
```

`send(string $path, array $options = []): mixed` accepts:

| Option | Description |
| --- | --- |
| `method` | HTTP method, default `GET` (case-insensitive) |
| `body` | JSON-encodable array/object, or a pre-encoded string; becomes multipart when files are present |
| `query` (or `params`) | Query parameters merged into the URL |
| `headers` | Additional request headers |
| `files` | Associative array of field name to `FileUpload` / `CURLFile` (or list of them) |
| `timeout` | Per-request timeout in seconds |

Any other top-level keys passed to `send()` are treated as extra query parameters. An empty body array `[]` is
encoded as `{}` so an empty JSON object is sent rather than an array. Responses are decoded from JSON into
associative arrays; empty or non-JSON bodies are returned as `[]` or the raw string.

The client automatically sends:

- `Content-Type: application/json`, unless you provide a different value or the request is multipart.
- `Accept-Language: <lang>`, unless already set.
- `Authorization: <authStore token>`, when a token is present and no `Authorization` header is set.

### Hooks

```php
$pb->beforeSend = static function (string $url, array $options): ?array {
    $options['headers']['X-Trace'] = 'abc';
    return ['url' => $url, 'options' => $options];
};

$pb->afterSend = static function (
    \Coronet\HttpResponse $response,
    mixed $data,
    array $options,
): mixed {
    return $data;
};
```

- `beforeSend` is called with the built URL and normalized send options before the request is sent. Return an
  array with `url` and/or `options` keys to replace them, a plain options array to replace the options, or `null` /
  an empty array to leave everything unchanged.
- `afterSend` runs after the response body is parsed and before error-status handling. Its arguments are
  `(HttpResponse $response, mixed $data, array $options)`. If it returns a non-null value, that value replaces the
  parsed response data.

## Transports

The SDK ships with `Coronet\CurlTransport`, which implements `Coronet\HttpTransport`:

```php
interface HttpTransport
{
    public function send(HttpRequest $request): HttpResponse;
    public function stream(HttpRequest $request, callable $onChunk): HttpResponse;
}
```

- `send(HttpRequest $request): HttpResponse` performs a normal request.
- `stream(HttpRequest $request, callable $onChunk): HttpResponse` performs a streaming request (used by realtime
  SSE), invoking `$onChunk(string $chunk)` for each received body chunk. Returning `false` from the callback aborts
  the transfer early. For error responses (status >= 400) the raw body is returned in `HttpResponse::$body` and the
  callback is not invoked.

`Coronet\HttpRequest` has public properties `method`, `url`, `headers`, `body` and `timeout`, plus helper methods
`header($name)`, `withHeader($name, $value)`, `queryParams()`, `queryParam($name)`, `path()` and `json()`.
`Coronet\HttpResponse` has public properties `status`, `body`, `headers` and `url`, plus `header($name)`.

To use a custom transport, implement the interface and pass an instance via `transport:`:

```php
$pb = new Client('https://example.com', transport: new MyTransport());
```

The test suite uses its own `MockTransport` implementing the same interface.

## Errors

Failed requests throw `Coronet\ClientResponseError`, which extends `RuntimeException` and mirrors the JS SDK's
`ClientResponseError`:

```php
use Coronet\ClientResponseError;

try {
    $pb->collection('posts')->create(['title' => '']);
} catch (ClientResponseError $e) {
    echo $e->getMessage();       // server message or transport error message
    echo $e->url;
    echo $e->status;             // HTTP status, 0 for transport failures
    print_r($e->response);       // parsed error response array
    print_r($e->data());         // field errors ($e->response['data'])
    var_dump($e->isAbort);       // true when the request was aborted
    var_dump($e->originalError); // underlying Throwable, if any

    $titleError = $e->data()['title']['code'] ?? null;
    if ($e->status === 400 && $titleError === 'validation_required') {
        // handle validation error
    }
}
```

| Property / method | Type | Description |
| --- | --- | --- |
| `$url` | `string` | Request URL (or locally built URL for synthetic errors) |
| `$status` | `int` | HTTP status, or `0` for transport failures |
| `$response` | `array` | Parsed error response |
| `data()` | `array` | Field-level validation errors (`$response['data']`) |
| `$isAbort` | `bool` | True when the request was aborted |
| `$originalError` | `?Throwable` | Underlying exception, if any |
| `getMessage()` | `string` | Server `message`, or a fallback/transport message |

Synthetic 404 errors are thrown locally for empty record/log ids and for `getFirstListItem()` when no record
matches.

## Token helpers

`Coronet\Jwt::getTokenPayload(string $token): array` decodes the (unverified) JWT payload into an associative
array, and `Coronet\Jwt::isTokenExpired(string $token, float $threshold = 0.0): bool` checks its `exp` claim.
Both are also used by the auth store helpers.
