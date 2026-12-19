# Coronet PHP SDK

[![Packagist](https://img.shields.io/packagist/v/nimcoronet/php-sdk)](https://packagist.org/packages/nimcoronet/php-sdk)
[![CI](https://github.com/nimcoronet/php-sdk/actions/workflows/ci.yml/badge.svg)](https://github.com/nimcoronet/php-sdk/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

A PHP client SDK for [Coronet](https://github.com/nimcoronet/coronet) that also works unchanged against
[PocketBase](https://pocketbase.io) v0.23+ servers. It mirrors the naming and behaviour of the official PocketBase
JS SDK: records and authentication, anonymous auth, blocking realtime SSE subscriptions, files, batch requests, admin
services and raw request/filter helpers. Runtime requirements are only PHP 8.1+ with `ext-curl` and `ext-json`.

## Installation

```bash
composer require nimcoronet/php-sdk
```

## Quick start

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use Coronet\Client;
use Coronet\ClientResponseError;

$pb = new Client('http://127.0.0.1:8090');
$posts = $pb->collection('posts');

$auth = $pb->collection('users')->authWithPassword('user@example.com', 'secret');
echo "Signed in as {$auth->record->id}\n";

$filter = $pb->filter('title ~ {:q}', ['q' => 'hello']);
$page = $posts->getList(1, 20, ['filter' => $filter, 'sort' => '-created']);
foreach ($page->items as $record) {
    echo $record->id . ': ' . $record->get('title', '(untitled)') . "\n";
}

$created = $posts->create(['title' => 'Hello from PHP']);
echo "Created {$created->id}\n";
```

## Documentation

- [Documentation site](https://nimcoronet.github.io/php-sdk/)
- [Client](https://nimcoronet.github.io/php-sdk/client/) — options, URL building, filtering, hooks and errors
- [Authentication](https://nimcoronet.github.io/php-sdk/auth/) — auth stores and all auth flows
- [Records](https://nimcoronet.github.io/php-sdk/records/) — CRUD, list options and file uploads
- [Realtime](https://nimcoronet.github.io/php-sdk/realtime/) — blocking SSE listeners for CLI workers
- [Examples](https://nimcoronet.github.io/php-sdk/examples/) — plain quickstart and the Symfony 7 Notes app
- [Coronet repository](https://github.com/nimcoronet/coronet)
- [Coronet documentation](https://nimcoronet.github.io/coronet/)
- [Packagist package](https://packagist.org/packages/nimcoronet/php-sdk)

## License

[MIT](LICENSE)
