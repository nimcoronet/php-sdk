# Frameworks

The SDK is framework-agnostic. In a web framework, register one `Coronet\Client` service and back it with a
session-aware `AuthStore` so each user's auth state stays in their own session.

- `SessionAuthStore` reads/writes `$_SESSION[$key]` and never starts the session itself; use it with plain PHP or
  frameworks that expose native sessions.
- `CallbackAuthStore(load, save)` reads and writes the JSON state through callbacks; use it with framework session
  services (Symfony RequestStack, Laravel session, etc.).

## Symfony

Service registration in `config/services.yaml`, with credentials configured from environment variables:

```yaml
services:
    _defaults:
        autowire: true
        autoconfigure: true

    App\:
        resource: '../src/'
        exclude:
            - '../src/Kernel.php'

    App\Service\CoronetClientFactory:
        arguments:
            $coronetUrl: '%env(CORONET_URL)%'

    Coronet\Client:
        factory: ['@App\Service\CoronetClientFactory', 'create']
```

The factory builds a `CallbackAuthStore` bound to the current request's session:

```php
<?php

declare(strict_types=1);

namespace App\Service;

use Coronet\CallbackAuthStore;
use Coronet\Client;
use Symfony\Component\HttpFoundation\RequestStack;

final class CoronetClientFactory
{
    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly string $coronetUrl,
    ) {
    }

    public function create(): Client
    {
        $requestStack = $this->requestStack;

        $store = new CallbackAuthStore(
            static function () use ($requestStack): ?string {
                $request = $requestStack->getCurrentRequest();
                if ($request === null || !$request->hasSession()) {
                    return null;
                }
                $value = $request->getSession()->get('coronet_auth');

                return is_string($value) ? $value : null;
            },
            static function (string $json) use ($requestStack): void {
                $request = $requestStack->getCurrentRequest();
                if ($request === null) {
                    return;
                }
                $request->getSession()->set('coronet_auth', $json);
            },
        );

        return new Client($this->coronetUrl, $store);
    }
}
```

Inject `Coronet\Client` into controllers/services as usual. Calling `$pb->collection('users')->authWithPassword(...)`
saves the token and record into the Symfony session; later requests create a client that loads that state.
The full working app is in [Examples](examples.md#symfony-7-notes-app).

## Laravel

In `config/services.php` add the server URL:

```php
'coronet' => [
    'url' => env('CORONET_URL', 'http://127.0.0.1:8090'),
],
```

Register the client in a service provider (`app/Providers/AppServiceProvider.php`). Use `scoped` (or a closure bound
per request) so each HTTP request gets a store wired to that request's session:

```php
use Coronet\CallbackAuthStore;
use Coronet\Client;
use Illuminate\Support\ServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(Client::class, function ($app): Client {
            $store = new CallbackAuthStore(
                load: static fn (): ?string => session()->get('coronet_auth'),
                save: static function (string $json): void {
                    session()->put('coronet_auth', $json);
                },
            );

            return new Client(config('services.coronet.url'), $store);
        });
    }
}
```

Resolve the client with `app(Client::class)` or constructor injection. Signing in with a collection's auth methods
persists the token and record in Laravel's session under `coronet_auth`.

!!! note "Queues and long-running workers"
    Session-backed stores only make sense during HTTP requests. In queue workers, console commands or realtime
    workers, create a client with its own `MemoryAuthStore` and authenticate explicitly; do not share a
    `CallbackAuthStore` session across jobs. `SessionAuthStore` is also available if your framework starts and
    manages native PHP sessions.
