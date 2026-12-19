# Installation

The SDK is published on [Packagist](https://packagist.org/packages/nimcoronet/php-sdk) as
`nimcoronet/php-sdk`:

```bash
composer require nimcoronet/php-sdk
```

## Requirements

- PHP 8.1 or newer.
- `ext-curl` (the default `CurlTransport` and realtime SSE streaming).
- `ext-json` (request/response and auth store serialization).

No other runtime dependencies are required; the SDK does not depend on Guzzle or PSR-18. If you need a different
HTTP stack, implement the `Coronet\HttpTransport` interface and pass it to the client (see [Client](client.md)).

## VCS repository fallback

If you cannot use Packagist yet, install the SDK directly from its Git repository. Add the repository to your
project's `composer.json` before requiring the package:

```json
{
    "repositories": [
        {
            "type": "vcs",
            "url": "https://github.com/nimcoronet/php-sdk"
        }
    ],
    "require": {
        "nimcoronet/php-sdk": "@dev"
    }
}
```

Then run `composer update nimcoronet/php-sdk` (or `composer install` on a fresh project).

## Autoloading

Composer autoloads the `Coronet\` namespace from `src/`:

```php
require __DIR__ . '/vendor/autoload.php';

use Coronet\Client;
```

## Next steps

- [Client](client.md) — constructor options, hooks and errors
- [Authentication](auth.md) — auth stores and sign-in flows
- [Records](records.md) — CRUD and list options
