# Batch

Batch requests are queued with `$pb->createBatch()` and sent transactionally to `POST /api/batch`.

## Building and sending a batch

```php
$batch = $pb->createBatch();
$batch->collection('posts')->create(['title' => 'First']);
$batch->collection('posts')->update('RECORD_ID', ['title' => 'Updated']);
$batch->collection('posts')->upsert(['id' => 'RECORD_ID', 'title' => 'Upserted']);
$batch->collection('posts')->delete('OTHER_RECORD_ID');

/** @var list<\Coronet\Batch\BatchResult> $results */
$results = $batch->send();
foreach ($results as $result) {
    echo $result->status . ': ' . json_encode($result->body) . "\n";
}
```

`$pb->createBatch(): Coronet\Services\BatchService`. `$batch->collection($nameOrId)` returns a
`Coronet\Batch\SubBatchService` (cached per collection on the batch) with four request builders that queue requests:

| Method | HTTP request |
| --- | --- |
| `create(array $body = [], array $options = [])` | `POST /api/collections/{collection}/records` |
| `update(string $id, array $body = [], array $options = [])` | `PATCH /api/collections/{collection}/records/{id}` |
| `upsert(array $body = [], array $options = [])` | `PUT /api/collections/{collection}/records` |
| `delete(string $id, array $options = [])` | `DELETE /api/collections/{collection}/records/{id}` |

Sub-request `$options` support `expand`, `fields`, `filter`, `sort`, `skipTotal`, `query`/`params` (serialized into
the sub-request URL), `headers` (sent as the sub-request's headers, separate from the outer batch request headers)
and `files`.

`$batch->send(array $options = []): array` posts the queued requests and returns the response array parsed into
`BatchResult` objects, in request order. The outer options support `query`, `headers`, `timeout` and the usual raw
request options. Each `Coronet\Batch\BatchResult` has:

- public `int $status` — the sub-request HTTP status code.
- public `mixed $body` — the parsed sub-request response body (`null` when absent).
- `toArray(): array`, `jsonSerialize(): array` and `ArrayAccess` for `status` / `body`.

## Batch payload format

Without files, the request body is JSON of the form:

```json
{
  "requests": [
    {
      "method": "POST",
      "url": "/api/collections/posts/records",
      "headers": {},
      "body": { "title": "First" }
    }
  ]
}
```

## File uploads in a batch

When a batched request includes files, the SDK sends the batch as `multipart/form-data`: the request metadata is in
an `@jsonPayload` part and each file is a part named `requests.N.field` (where `N` is the request index), matching
the official SDKs.

Files can be supplied either in the body or through the `files` option:

```php
use Coronet\FileUpload;

$batch = $pb->createBatch();
$batch->collection('posts')->create([
    'title' => 'With photo',
    // A FileUpload in the body is extracted into the batch files automatically
    'photo' => new FileUpload(
        contents: $jpegBytes,
        filename: 'photo.jpg',
        contentType: 'image/jpeg',
    ),
]);
$batch->collection('posts')->update(
    'RECORD_ID',
    ['title' => 'Updated photo'],
    [
        'files' => [
            'photo' => new FileUpload(
                contents: $newJpegBytes,
                filename: 'new.jpg',
                contentType: 'image/jpeg',
            ),
        ],
    ],
);
$results = $batch->send();
```

A body value that is a `FileUpload`/`CURLFile` (or a non-empty list consisting only of files) is moved out of the
JSON body and uploaded as a file part for that field. Lists mixing files and non-files keep the non-file items in
the body and upload the files under a `field+` part name.
