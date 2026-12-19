# Anonymous auth (Coronet extension)

Coronet can sign in anonymous users on an auth collection. The SDK exposes this extension as `authAnonymous()` and
`upgradeAnonymous()`, both on `Coronet\Client` and on the collection's `RecordService`.

!!! note "Coronet only"
    These methods call Coronet's `/api/collections/{collection}/auth-anonymous` and
    `/api/collections/{collection}/upgrade-anonymous` endpoints. They are not part of PocketBase; use the regular
    auth flows when targeting PocketBase.

## Server-side requirements

Enable anonymous auth on the server for the target auth collections, for example by starting Coronet with
`--anonymousAuth=users`. The collection must be an auth collection and must not use MFA. See the
[Coronet anonymous auth guide](https://nimcoronet.github.io/coronet/wiki/concepts/anonymous-auth/) for the CLI
options, the added `anonymous` field and the cleanup behaviour.

## Sign in anonymously

```php
use Coronet\Client;

$guest = new Client('https://example.com');

// Client extension (defaults to collection = "users")
$anonymous = $guest->authAnonymous(collection: 'users');
echo $anonymous->record->id;
var_dump($anonymous->record->get('anonymous'));

// Or via the collection service
$anonymousViaService = $guest->collection('users')->authAnonymous();
```

`Client::authAnonymous(string $collection = 'users', array $options = []): RecordAuthResponse` and
`RecordService::authAnonymous(array $options = []): RecordAuthResponse` both send
`POST /api/collections/{collection}/auth-anonymous`. On success, the token and anonymous record are saved to
`$guest->authStore` just like any other sign-in, so subsequent requests authenticate as the anonymous record.

## Upgrade to email/password

Later, upgrade the anonymous record to a real email/password account:

```php
$upgraded = $guest->upgradeAnonymous(
    email: 'guest@example.com',
    password: 'secret123',
    passwordConfirm: 'secret123',
    collection: 'users',
);
echo $upgraded->record->id;
var_dump($upgraded->record->get('anonymous'));

// Or through the collection service
$upgradedViaService = $guest->collection('users')->upgradeAnonymous(
    email: 'guest@example.com',
    password: 'secret123',
    passwordConfirm: 'secret123',
);
```

`Client::upgradeAnonymous(string $email, string $password, string $passwordConfirm, string $collection = 'users', array $options = []): RecordAuthResponse`
and
`RecordService::upgradeAnonymous(string $email, string $password, string $passwordConfirm, array $options = []): RecordAuthResponse`
send `POST /api/collections/{collection}/upgrade-anonymous` with the email/password fields and update the client's
auth store with the returned token and upgraded record. The signed-in anonymous record is upgraded in place,
keeping its record id and data.

## Notes

- Use one `Client` per anonymous session; the auth token is stored on the client's `authStore`.
- When handling one request per PHP process (normal web requests), persist the anonymous session with a
  `SessionAuthStore` or `CallbackAuthStore` (see [Authentication](auth.md)) so the anonymous token and record are
  restored on the next request.
- The collection defaults to `"users"` on the `Client` extension methods; pass `$collection = '...'` for other auth
  collections.
- Both methods accept trailing `array $options = []` supporting `expand`, `fields`, `query` and `headers`.
