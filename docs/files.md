# Files

File URLs, file tokens and uploads are handled by `$pb->files` and `Coronet\FileUpload`.

## Building file URLs

`$pb->files->getURL($record, $filename, $options = [])` builds an absolute URL for a record file:

```php
$record = $pb->collection('posts')->getOne('RECORD_ID');
$filename = $record->get('attachment');

$url = $pb->files->getURL($record, $filename);
$thumbUrl = $pb->files->getURL($record, $filename, ['thumb' => '100x100']);
$downloadUrl = $pb->files->getURL($record, $filename, ['download' => true]);
$tokenizedUrl = $pb->files->getURL($record, $filename, ['token' => $privateToken]);
```

The URL uses `$record->collectionId` (falling back to `$record->collectionName`) and `$record->id`:

```
{baseURL}/api/files/{collection}/{recordId}/{filename}
```

Supported options are `thumb`, `download` and `token`. `download=false` is omitted; other query parameters are
serialized with the shared query rules. The method returns an empty string when the filename, record id, or
collection reference is missing.

## Private file tokens

```php
$privateToken = $pb->files->getToken();
```

`getToken(array $options = []): string` sends `POST /api/files/token` with the current auth state and returns the
short-lived file access token string (or an empty string when the response has no token). Pass it to `getURL` via
the `token` option, or use it as the superuser token for backup downloads.

## Uploading files

Uploads happen through record `create` and `update` by passing `FileUpload` objects in the body or in the `files`
option. `CURLFile` and `CURLStringFile` are also accepted:

```php
use Coronet\FileUpload;

$fileRecord = $pb->collection('posts')->create([
    'title' => 'Photo',
    'photo' => new FileUpload(
        contents: file_get_contents('/path/photo.jpg'),
        filename: 'photo.jpg',
        contentType: 'image/jpeg',
    ),
]);

// Equivalent using the files option (keyed by field name)
$fileRecord = $pb->collection('posts')->create(
    body: ['title' => 'Photo'],
    options: [
        'files' => [
            'photo' => new FileUpload(
                contents: file_get_contents('/path/photo.jpg'),
                filename: 'photo.jpg',
                contentType: 'image/jpeg',
            ),
        ],
    ],
);
```

`Coronet\FileUpload` constructor:

```php
new FileUpload(
    ?string $path = null,
    ?string $filename = null,
    ?string $contentType = null,
    ?string $contents = null,
);
```

Common forms:

```php
// From a file path (filename defaults to basename($path))
new FileUpload('/path/photo.jpg');
new FileUpload('/path/photo.jpg', contentType: 'image/jpeg');
new FileUpload('/path/photo.jpg', 'renamed.jpg', 'image/jpeg');

// From raw contents
new FileUpload(contents: $bytes, filename: 'photo.jpg', contentType: 'image/jpeg');

// Multi-file field: pass an array of FileUploads as the field value
$uploads = [
    new FileUpload(contents: $bytes1, filename: 'a.txt', contentType: 'text/plain'),
    new FileUpload(contents: $bytes2, filename: 'b.txt', contentType: 'text/plain'),
];
```

- `$filename` is the uploaded file name (defaults to `basename($path)` for a path, or `upload` for contents).
- `$contentType` is the MIME content type (default `application/octet-stream`).
- The public properties are `filename`, `contents` and `contentType`.

When a request includes files (either in the body or through the `files` option), the SDK sends
`multipart/form-data`:

- String, boolean and numeric body fields are sent as plain form parts.
- Non-primitive values (`null`, arrays, associative arrays, nested objects, JSON objects/arrays, dates, objects) are
  collected into a single `@jsonPayload` JSON part, matching the official JS SDK behaviour.
- Each `FileUpload` / `CURLFile` is sent as a file part named after its field. For multi-file fields, pass a list of
  uploads; if a list mixes files and non-files, the non-files stay in `@jsonPayload` under the field name and the
  files use a `field+` part name.

```php
use Coronet\FileUpload;

$updated = $pb->collection('posts')->update(
    'RECORD_ID',
    [
        'title' => 'With attachment',
        'tags' => ['a', 'b'],                    // sent in @jsonPayload
        'published' => true,                    // sent as a plain form field
        'attachment' => new FileUpload(
            contents: 'hello',
            filename: 'notes.txt',
            contentType: 'text/plain',
        ),
    ],
);
```

The same multipart encoding is used for raw `$pb->send(..., ['files' => ...])`, batch file uploads, and backup
uploads.
