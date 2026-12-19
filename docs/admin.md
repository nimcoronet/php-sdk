# Admin services

Admin endpoints require a superuser token. The SDK methods send the current `$pb->authStore->token()` as
`Authorization`; the server validates it.

```php
$superuser = $pb->collection('_superusers')->authWithPassword('admin@example.com', '1234567890');
// $pb->admins() is an alias for $pb->collection('_superusers')
```

All admin methods accept a trailing `array $options = []` (for `expand`, `fields`, `filter`, `sort`, `query`,
`headers` and `skipTotal` where applicable) unless noted otherwise. The returned model classes extend
`Coronet\Record`, so fields are available through `get()`, magic properties, `ArrayAccess` and `toArray()`.

## Collections (`$pb->collections`)

```php
$collectionsPage = $pb->collections->getList(1, 30, ['sort' => 'name']);
$collections = $pb->collections->getFullList(['filter' => "type = 'base'"]);
$usersCollection = $pb->collections->getOne('users');
$scaffolds = $pb->collections->getScaffolds(); // array<string, Collection>: base, auth, view

$created = $pb->collections->create([
    'name' => 'notes',
    'type' => 'base',
    'listRule' => '',
    'viewRule' => '',
    'createRule' => '',
    'updateRule' => '',
    'deleteRule' => '',
    'fields' => [
        ['name' => 'title', 'type' => 'text', 'required' => true],
        ['name' => 'done', 'type' => 'bool'],
    ],
]);
$updated = $pb->collections->update($created->id, ['listRule' => null]);
$truncated = $pb->collections->truncate('notes'); // delete all records in the collection
$deleted = $pb->collections->delete($created->id);

// Import a collections configuration (Collection, Record, JsonSerializable or array items)
$pb->collections->import(
    collections: [
        ['name' => 'tags', 'type' => 'base'],
    ],
    deleteMissing: false,
);

// Extract collection values
echo $created->get('name');
echo $created->get('type');
var_dump($created->get('system'));
var_dump($created->get('listRule'));
print_r($created->get('fields'));
print_r($created->get('indexes'));
```

Methods:

- `getList(int $page = 1, int $perPage = 30, array $options = []): ResultList`
- `getFullList(array $options = [], int $batch = 1000): array` (`list<Collection>`)
- `getOne(string $id, array $options = []): Collection` (synthetic 404 for an empty id)
- `create(array $body = [], array $options = []): Collection`
- `update(string $id, array $body = [], array $options = []): Collection`
- `delete(string $id, array $options = []): bool`
- `truncate(string $collectionIdOrName, array $options = []): bool`
- `import(array $collections, bool $deleteMissing = false, array $options = []): bool`
- `getScaffolds(array $options = []): array` (`array<string, Collection>`)

`Coronet\Collection` extends `Record` and provides `getString($field, $default = '')`,
`getBoolean($field, $default = false)`, `toJson(): array` and the inherited `get()`, `toArray()` and `ArrayAccess`.
Common fields are `id`, `name`, `type`, `system`, `listRule`, `viewRule`, `createRule`, `updateRule`, `deleteRule`,
`fields` and `indexes`.

## Settings (`$pb->settings`)

```php
$settings = $pb->settings->getAll();
$updated = $pb->settings->update(['meta' => ['appName' => 'My App']]);

// S3 filesystem test: filesystem is "storage" (default) or "backups"
$pb->settings->testS3('storage');

// Test email: collection, recipient, template ("verification", "password-reset", "email-change", "otp", "login-alert")
$pb->settings->testEmail('users', 'test@example.com', 'verification');

$secret = $pb->settings->generateAppleClientSecret(
    clientId: 'com.example.web',
    teamId: '1234567890',
    keyId: '1234567891',
    privateKey: "-----BEGIN PRIVATE KEY-----\n...\n-----END PRIVATE KEY-----",
    duration: 3600,
);
echo $secret->get('secret');
```

- `getAll(array $options = []): array`
- `update(array $body = [], array $options = []): array`
- `testS3(string $filesystem = 'storage', array $options = []): bool`
- `testEmail(string $collectionIdOrName, string $toEmail, string $emailTemplate, array $options = []): bool`
- `generateAppleClientSecret(string $clientId, string $teamId, string $keyId, string $privateKey, int $duration, array $options = []): AppleClientSecret`

`Coronet\AppleClientSecret` extends `Record`; its field is `secret`.

## Logs (`$pb->logs`)

```php
$logs = $pb->logs->getList(
    page: 1,
    perPage: 30,
    options: [
        'filter' => 'data.status>=400',
        'sort' => '-created',
        'fields' => 'id,created,level,message',
    ],
);
foreach ($logs->items as $log) {
    echo "{$log->created} [{$log->level}] {$log->message}\n";
}

$log = $pb->logs->getOne('LOG_ID');
$stats = $pb->logs->getStats();                            // list<HourlyStats>
$errorStats = $pb->logs->getStats('level>=8');             // optional filter
$filteredStats = $pb->logs->getStats(['filter' => 'level>=8']);
```

- `getList(int $page = 1, int $perPage = 30, array $options = []): ResultList`
- `getOne(string $id, array $options = []): LogEntry` (throws a synthetic 404 `ClientResponseError` for an empty id)
- `getStats(string|array $filterOrOptions = [], array $options = []): array` (`list<HourlyStats>`)

`Coronet\LogEntry` extends `Record` with fields `id`, `created`, `updated` (empty string fallback), `level`,
`message` and `data` (array). `Coronet\HourlyStats` has fields `total` and `date`.

## Backups (`$pb->backups`)

```php
$backups = $pb->backups->getFullList();
$pb->backups->create('my_backup.zip');

// Upload an existing backup (multipart field must be "file", MIME type application/zip)
use Coronet\FileUpload;

$pb->backups->upload(new FileUpload(
    contents: $zipBytes,
    filename: 'existing_backup.zip',
    contentType: 'application/zip',
));

// Download URL using a superuser file token ($pb->files->getToken())
$downloadUrl = $pb->backups->getDownloadURL($pb->files->getToken(), 'my_backup.zip');

// Restore (server restarts/restores asynchronously) and delete
$pb->backups->restore('my_backup.zip');
$pb->backups->delete('my_backup.zip');
```

- `getFullList(array $options = []): array` (`list<BackupFileInfo>`)
- `create(string $basename = '', array $options = []): bool`
- `upload(FileUpload|CURLFile|string|array $fileOrBody = [], array $filesOrOptions = [], array $options = []): bool`
- `delete(string $key, array $options = []): bool`
- `restore(string $key, array $options = []): bool`
- `getDownloadURL(string $token, string $key, array $query = []): string`

`upload()` accepts a single `FileUpload`/`CURLFile`, a string path, or arrays of body/files for the multipart
upload. `Coronet\BackupFileInfo` fields are `key`, `size` and `modified`.

## Crons (`$pb->crons`)

```php
$jobs = $pb->crons->getFullList();
foreach ($jobs as $job) {
    echo $job->get('id') . ': ' . $job->get('expression') . "\n";
}
$ran = $pb->crons->run('__pbLogsCleanup__');
```

- `getFullList(array $options = []): array` (`list<CronJob>`)
- `run(string $jobId, array $options = []): bool`

`Coronet\CronJob` fields are `id` and `expression`.

## Health (`$pb->health`)

```php
$health = $pb->health->check();
echo "{$health->get('code')} {$health->get('message')}";
print_r($health->get('data'));
```

`check(array $options = []): HealthCheck`. `Coronet\HealthCheck` fields are `code`, `message` and `data` (array).

## SQL (`$pb->sql`)

Superuser-only raw SQL execution against `POST /api/sql`:

```php
$result = $pb->sql->execute('SELECT id, title FROM posts LIMIT 5');
echo $result->execTime;
echo $result->affectedRows;
foreach ($result->columns as $column) {
    echo "{$column->get('name')}:{$column->get('type')} nullable=" . ($column->get('nullable') ? '1' : '0');
}
foreach ($result->rows as $row) {
    echo implode(' | ', array_map(static fn ($cell) => $cell ?? 'NULL', $row)) . "\n";
}

$write = $pb->sql->run('UPDATE posts SET published = 1');
echo "Updated {$write->affectedRows} rows";
```

`execute(string $query, array $options = []): SqlResult` and `run(string $query, array $options = []): SqlResult`
(alias) send the query. `Coronet\SqlResult` extends `Record` and exposes:

- `int $execTime` — milliseconds as reported by the server.
- `int $affectedRows`.
- `list<SqlColumn> $columns` — from `SqlColumn`, fields `name`, `type`, `nullable`.
- `list<list<?string>> $rows` — cell values as strings, or `null` for SQL NULL.

`Coronet\SqlColumn` extends `Record`.
