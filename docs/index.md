# Coronet PHP SDK

A PHP client SDK for [Coronet](https://github.com/nimcoronet/coronet) that also works unchanged against
[PocketBase](https://pocketbase.io) v0.23+ servers. It is designed for server-side PHP (frameworks, scripts and
workers) and mirrors the naming and behaviour of the official PocketBase JS SDK: records and authentication,
anonymous auth, blocking realtime SSE subscriptions, files, batch requests, admin services and raw
request/filter escape hatches.

- Package: `nimcoronet/php-sdk`
- Distribution: [Packagist](https://packagist.org/packages/nimcoronet/php-sdk)
- Namespace: `Coronet\` (PSR-4, `src/`)
- License: [MIT](https://github.com/nimcoronet/php-sdk/blob/main/LICENSE)

## Compatibility

| Server | Status |
| --- | --- |
| PocketBase v0.23+ | Supported using standard PocketBase API paths |
| Coronet | Supported, including the anonymous auth and multi-tenancy extensions |
| PHP | 8.1+ with `ext-curl` and `ext-json` |

!!! note "Coronet extensions"
    `authAnonymous()` and `upgradeAnonymous()` are Coronet-only extensions. Against PocketBase, use the regular
    authentication flows. Multi-tenant base URLs (subdomains or `/t/<slug>` path prefixes) work with any server that
    routes requests that way; the client preserves the prefix automatically.

## Installation

```bash
composer require nimcoronet/php-sdk
```

See [Installation](installation.md) for requirements and the VCS-repository fallback.

## Quick start

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use Coronet\Client;
use Coronet\ClientResponseError;

$pb = new Client('https://example.com');
$users = $pb->collection('users');
$posts = $pb->collection('posts');

// Sign in (successful auth saves the token and record to $pb->authStore)
$auth = $users->authWithPassword('user@example.com', 'secret');
echo "Signed in as {$auth->record->get('email')}\n";

// List with a safely escaped filter
$filter = $pb->filter('title ~ {:q}', ['q' => "O'Reilly"]);
$page = $posts->getList(1, 20, [
    'filter' => $filter,
    'sort' => '-created',
    'expand' => 'author',
]);
foreach ($page->items as $record) {
    echo $record->id . ': ' . $record->get('title', '(untitled)') . "\n";
}

// Create a record
try {
    $created = $posts->create(['title' => 'Hello from PHP', 'published' => true]);
    echo "Created {$created->id}\n";
} catch (ClientResponseError $e) {
    echo $e->getMessage() . " (" . $e->status . ")\n";
    print_r($e->data());
}
```

## Documentation

- [Installation](installation.md) — Composer package, requirements and VCS fallback
- [Client](client.md) — options, URL building, filtering, hooks, transports and errors
- [Authentication](auth.md) — auth stores and password/OTP/OAuth2/MFA flows
- [Anonymous auth](anonymous-auth.md) — Coronet's anonymous sign-in and upgrade flow
- [Records](records.md) — CRUD, list options, models and typed records
- [Realtime](realtime.md) — blocking SSE subscriptions for workers and queue consumers
- [Files](files.md) — file URLs, tokens and multipart uploads
- [Batch](batch.md) — transactional multi-request batches
- [Admin services](admin.md) — collections, settings, logs, backups, crons, health and SQL
- [Multi-tenancy](multi-tenancy.md) — subdomain and path-prefix base URLs
- [Frameworks](frameworks.md) — Symfony and Laravel service and session snippets
- [Examples](examples.md) — plain quickstart and the Symfony 7 Notes app
- [Testing](testing.md) — unit and integration test suites
- [Changelog](changelog.md) — release history

## Related links

- [Coronet repository](https://github.com/nimcoronet/coronet)
- [Coronet documentation](https://nimcoronet.github.io/coronet/)
- [Coronet anonymous auth](https://nimcoronet.github.io/coronet/wiki/concepts/anonymous-auth/)
- [Coronet multi-tenancy](https://nimcoronet.github.io/coronet/wiki/concepts/multi-tenancy/)
- [Coronet type generation](https://nimcoronet.github.io/coronet/wiki/library/typegen/)
- [PHP SDK source](https://github.com/nimcoronet/php-sdk)
