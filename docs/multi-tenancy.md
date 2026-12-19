# Multi-tenancy

Coronet can serve multiple tenants from either subdomains or a path prefix such as `/t/<slug>`. The PHP SDK preserves
any subdomain or path prefix in `baseURL`, so multi-tenancy works without special configuration.

## Subdomain routing

```php
use Coronet\Client;

$acme = new Client('https://acme.example.com');
$globex = new Client('https://globex.example.com');
```

Each client sends all requests to its own host, so its auth store, realtime connection and cached collection
services are naturally isolated.

## Path prefix routing

```php
$acme = new Client('https://example.com/t/acme');

$acme->buildUrl('/api/health'); // https://example.com/t/acme/api/health
$acme->collection('posts')->getList();
```

Every endpoint is requested under `/t/acme/...`: records, auth, realtime (`GET /t/acme/api/realtime`), files, batch
and admin services all go through the client's `buildUrl()`, which joins the prefix and the endpoint path safely.

## Changing the base URL

`baseURL` is a mutable public property, so a client can be pointed at another tenant later:

```php
$tenant = new Client('https://example.com');
$tenant->baseURL = 'https://example.com/t/other';
$tenant->collection('posts')->getList();
```

Changing `baseURL` only affects subsequent requests; it does not swap the auth store or stored realtime
subscriptions. When tenants have separate users, prefer one client per tenant.

## One client per tenant

Use a separate `Client` instance for each tenant, each with its own `AuthStore` (and its own session/callback key
when you persist sessions):

```php
use Coronet\Client;

final class TenantClients
{
    /** @var array<string, Client> */
    private array $clients = [];

    public function forTenant(string $slug): Client
    {
        return $this->clients[$slug] ??= new Client("https://example.com/t/{$slug}");
    }
}
```

This keeps auth tokens, auth listeners, realtime subscriptions and request hooks from leaking between tenants.

Coronet identifies the tenant from the request host or the `/t/<slug>` prefix; see the
[Coronet multi-tenancy guide](https://nimcoronet.github.io/coronet/wiki/concepts/multi-tenancy/).
