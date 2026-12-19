# Records

`$pb->collection($nameOrId)` returns a cached `Coronet\Services\RecordService` for a collection. It handles CRUD,
realtime subscription delegation and auth endpoints for that collection.

```php
use Coronet\Client;

$pb = new Client('https://example.com');
$posts = $pb->collection('posts');
```

## List options and record options

Options are associative arrays passed to the record methods:

```php
$listOptions = [
    'filter' => '...',                  // list endpoints only
    'sort' => '-created',               // list endpoints only
    'expand' => 'author',
    'fields' => 'id,title,created,expand.author.name',
    'skipTotal' => false,               // list endpoints only
    'query' => ['custom' => 'value'],   // extra query parameters
    'headers' => ['X-Trace' => '1'],    // extra per-request headers
    'batch' => 1000,                    // page size used by getFullList
];

$recordOptions = [
    'expand' => 'author',
    'fields' => 'id,title',
    'query' => ['custom' => 'value'],
    'headers' => ['X-Trace' => '1'],
];
```

| Option | Type | Description |
| --- | --- | --- |
| `filter` | `string` | Filter expression (list endpoints) |
| `sort` | `string` | Sort expression (list endpoints) |
| `skipTotal` | `bool` | Sent as `skipTotal=1`/`skipTotal=0` (list endpoints) |
| `batch` | `int` | Page size used by `getFullList`, default `1000` |
| `expand` | `string` | Comma-separated relations to expand |
| `fields` | `string` | Comma-separated field mask |
| `query` | `array<string, mixed>` | Extra query parameters |
| `headers` | `array<string, string>` | Extra per-request headers |
| `files` | `array<string, mixed>` | File uploads for `create`/`update` (see [Files](files.md)) |

## Listing

```php
// Paginated list
$page = $posts->getList(
    1,
    30,
    [
        'filter' => $pb->filter('published = true && title ~ {:q}', ['q' => 'php']),
        'sort' => '-created',
        'expand' => 'author',
    ],
);
echo "{$page->page}/{$page->totalPages} ({$page->totalItems} items)\n";
foreach ($page->items as $record) {
    echo $record->id . ': ' . $record->get('title') . "\n";
}

// Fetch all pages (batch defaults to 1000)
$all = $posts->getFullList(['sort' => 'title'], batch: 500);
// Or pass batch inside the options:
$all2 = $posts->getFullList(['sort' => 'title', 'batch' => 500]);

// First matching record (throws a 404 ClientResponseError when none match)
$first = $posts->getFirstListItem(
    $pb->filter('slug = {:slug}', ['slug' => 'hello']),
);
```

`getFullList` requests pages with `skipTotal=1` until a page has fewer items than the batch size. `getFirstListItem`
requests `page=1&perPage=1` and throws a synthetic 404 `ClientResponseError` (`status = 404`, message
`"The requested resource wasn't found."`) when the list is empty.

`Coronet\ResultList` has public properties `page`, `perPage`, `totalItems`, `totalPages` and `items`
(`Record[]`). It implements `IteratorAggregate`, `Countable` and `JsonSerializable`, so you can `foreach` over it and
call `count($page)`.

## Single record, create, update, delete

```php
$one = $posts->getOne('RECORD_ID', ['expand' => 'author', 'fields' => 'id,title']);

$created = $posts->create(
    ['title' => 'Hello', 'count' => 1, 'published' => true],
    ['expand' => 'author'],
);

$updated = $posts->update(
    'RECORD_ID',
    ['title' => 'Updated'],
    ['fields' => 'id,title'],
);

$deleted = $posts->delete('RECORD_ID');
```

Signatures:

- `getList(int $page = 1, int $perPage = 30, array $options = []): ResultList`
- `getFullList(array $options = [], int $batch = 1000): array` (`list<Record>`)
- `getFirstListItem(string $filter, array $options = []): Record`
- `getOne(string $id, array $options = []): Record`
- `create(array $body = [], array $options = []): Record`
- `update(string $id, array $body = [], array $options = []): Record`
- `delete(string $id, array $options = []): bool`

`getOne('')` throws a synthetic 404 `ClientResponseError`. `update` merges the returned fields into the stored auth
record (including `expand`) when the updated record is the currently signed-in record, and `delete` clears the auth
store when the deleted record is the signed-in one.

## Record model

`Coronet\Record` wraps the raw array in `toArray()` and exposes common identity properties plus field access:

```php
$record = $posts->getOne('RECORD_ID');

$record->id;
$record->collectionId;
$record->collectionName;

$record->get('title');                       // any field, supports dot notation
$record->get('count', 0);                    // default when missing/null
$record->title;                              // magic property access
$record['title'];                            // ArrayAccess

$record->expand('author');                   // Record|Record[]|null
$record->toArray();                          // raw associative array
json_encode($record);                        // JsonSerializable
```

- `get(string $field, mixed $default = null)` supports dotted field paths such as `expand.author.name` through
  nested arrays/records, returns a `Record` for associative sub-objects containing an `id`, and returns `$default`
  when a value is missing or `null`.
- `expand(string $name): Record|array|null` returns the expanded relation as a `Record`, a list of `Record`s, or
  `null`.
- `toArray(): array` and `jsonSerialize(): array` return the full record data.
- The class implements `ArrayAccess`, `IteratorAggregate` and `JsonSerializable`; you can iterate over its fields.
- `Coronet\Collection` extends `Record` and adds `getString(string $field, string $default = ''): string`,
  `getBoolean(string $field, bool $default = false): bool` and `toJson(): array`.

## File uploads on records

`create` and `update` accept files either directly in the body or in the `files` option. See [Files](files.md) for
`FileUpload` and multipart details:

```php
use Coronet\FileUpload;

$record = $posts->create([
    'title' => 'Photo',
    'photo' => new FileUpload(
        contents: file_get_contents('/path/photo.jpg'),
        filename: 'photo.jpg',
        contentType: 'image/jpeg',
    ),
]);
```

## Type generation

Coronet can generate typed models from your collections and migrations; see the
[Coronet type generation guide](https://nimcoronet.github.io/coronet/wiki/library/typegen/) for the available
targets. In PHP, the SDK returns associative arrays and `Coronet\Record` objects, which you can map into your own
typed classes.
