# Authentication

Auth methods live on the collection service returned by `$pb->collection(name)`. Successful auth calls save the
returned token and record to `$pb->authStore` automatically, matching the official SDK semantics.

## Auth store

`$pb->authStore` holds the current token and record and notifies listeners when they change:

```php
$token = $pb->authStore->token();          // string
$record = $pb->authStore->record();        // ?Coronet\Record
$valid = $pb->authStore->isValid();        // checks JWT exp
$superuser = $pb->authStore->isSuperuser();

$unsubscribe = $pb->authStore->onChange(
    static function (string $newToken, ?\Coronet\Record $newRecord): void {
        echo 'Auth changed: ' . ($newRecord?->id ?? 'signed out');
    },
);
// later
$unsubscribe();

$pb->authStore->save($token, $record);     // token string, Record|array|null
$pb->authStore->clear();
```

- `isValid()` checks the token's JWT `exp` claim; an empty or malformed token is invalid.
- `isSuperuser()` is true for an `auth` token whose record belongs to `_superusers` (or whose token
  `collectionId` matches the `_superusers` collection id when no record is stored).
- `onChange($callback, bool $fireImmediately = false)` returns an unsubscribe callable. Pass `true` as the second
  argument to invoke the callback immediately with the current state. Listener errors are ignored so they cannot
  break the store.
- `save($token, $record)` accepts a `Record`, an array, or `null` for the record. All stores persist the JSON payload
  `{"token": "...", "record": {...}}`.

### MemoryAuthStore

`MemoryAuthStore` is the default in-memory implementation:

```php
use Coronet\MemoryAuthStore;

$store = new MemoryAuthStore();                    // empty
$store = new MemoryAuthStore($token, $record);     // optional initial state
$pb = new Coronet\Client('https://example.com', authStore: $store);
```

### SessionAuthStore

`SessionAuthStore(string $key = 'coronet_auth')` persists the JSON state in `$_SESSION[$key]`. It never calls
`session_start()` itself; the application or framework owns the session lifecycle. Start and configure the session
before creating the client:

```php
use Coronet\SessionAuthStore;

session_start();

$pb = new Coronet\Client(
    'https://example.com',
    authStore: new SessionAuthStore('coronet_auth'),
);
```

### CallbackAuthStore

`CallbackAuthStore(callable $load, callable $save)` stores auth state through callbacks, for frameworks with their
own session or cache layer. `$load` returns the stored JSON string (or an array/null) and is called once in the
constructor; `$save` receives the serialized JSON string `{"token": "...", "record": {...}}` (or an empty state on
`clear()`).

```php
use Coronet\CallbackAuthStore;
use Coronet\Client;

$store = new CallbackAuthStore(
    load: static fn (): ?string => $_SESSION['coronet_auth'] ?? null,
    save: static function (string $json): void {
        $_SESSION['coronet_auth'] = $json;
    },
);

$pb = new Client('https://example.com', authStore: $store);
```

See [Frameworks](frameworks.md) for Symfony and Laravel integration snippets.

## Auth methods

```php
$users = $pb->collection('users');

$methods = $users->listAuthMethods();
echo $methods['mfa']['enabled'] ?? '';
echo $methods['otp']['enabled'] ?? '';
echo $methods['password']['enabled'] ?? '';
print_r($methods['password']['identityFields'] ?? []);
echo $methods['oauth2']['enabled'] ?? '';
foreach ($methods['oauth2']['providers'] ?? [] as $provider) {
    echo $provider['name'];
}
```

`listAuthMethods(array $options = []): array` requests the `mfa,otp,password,oauth2` fields by default unless you
supply your own `fields` option. Each OAuth2 provider entry exposes `name`, `displayName`, `state`, `authURL`,
`codeVerifier`, `codeChallenge` and `codeChallengeMethod` for building the browser redirect.

## Password auth

```php
/** @var \Coronet\RecordAuthResponse $auth */
$auth = $users->authWithPassword('user@example.com', 'secret');
// Successful auth updates $pb->authStore automatically

echo $auth->token;
echo $auth->record->id;
print_r($auth->meta); // array or null
```

Superusers sign in through the `_superusers` collection (or `$pb->admins()`):

```php
$superuser = $pb->collection('_superusers')->authWithPassword('admin@example.com', '1234567890');
```

`authWithPassword(string $identity, string $password, array $options = []): RecordAuthResponse`.

## OAuth2 code flow

The SDK accepts the OAuth2 authorization code obtained by your platform redirect handler:

```php
$oauth = $users->authWithOAuth2Code(
    provider: 'google',
    code: 'CODE',
    codeVerifier: 'VERIFIER',
    redirectUrl: 'https://example.com/redirect',
    createData: ['email' => 'user@example.com'],
    options: ['expand' => 'profile'],
);
```

`createData` is optional and is sent as the `createData` body field for new OAuth2 users (sent as `{}` when empty).
`$options` can supply `expand`, `fields`, `query` and `headers`.

## OTP flow

```php
$otp = $users->requestOTP('user@example.com'); // array with 'otpId'
$otpAuth = $users->authWithOTP($otp['otpId'], '123456');
```

`requestOTP(string $email, array $options = []): array` returns the response array (including `otpId`);
`authWithOTP(string $otpId, string $password, array $options = []): RecordAuthResponse` completes sign-in and
saves the auth state.

## MFA flow

When MFA is enabled on the collection, the first auth call (password, OTP or OAuth2) responds with HTTP 401 and an
`mfaId` in the error body, which the SDK surfaces as a `ClientResponseError`:

```php
use Coronet\ClientResponseError;

$mfaId = null;
try {
    $users->authWithPassword('user@example.com', 'secret');
} catch (ClientResponseError $e) {
    if ($e->status === 401) {
        $mfaId = $e->response['mfaId'] ?? null;
    } else {
        throw $e;
    }
}
```

Complete the sign-in with a second, different auth method for the same record, passing `mfaId` as a query option:

```php
if ($mfaId !== null) {
    $otp = $users->requestOTP('user@example.com');
    $auth = $users->authWithOTP(
        $otp['otpId'],
        '123456',
        ['query' => ['mfaId' => $mfaId]],
    );
    echo "Signed in with MFA: {$auth->record->id}";
}
```

The same `['query' => ['mfaId' => $mfaId]]` option works with `authWithPassword` or `authWithOAuth2Code` when those
are the second factor. `authRefresh()` does not require MFA.

## Refresh, verification, reset and email change

```php
// Refresh the current auth token (also saves the updated token/record)
$refreshed = $users->authRefresh();

// Password reset
$users->requestPasswordReset('user@example.com');
$users->confirmPasswordReset('TOKEN', 'newpass', 'newpass');

// Email verification
$users->requestVerification('user@example.com');
$users->confirmVerification('TOKEN');

// Email change
$users->requestEmailChange('new@example.com');
$users->confirmEmailChange('TOKEN', 'secret');
```

Signatures:

- `authRefresh(array $options = []): RecordAuthResponse`
- `requestPasswordReset(string $email, array $options = []): bool`
- `confirmPasswordReset(string $passwordResetToken, string $password, string $passwordConfirm, array $options = []): bool`
- `requestVerification(string $email, array $options = []): bool`
- `confirmVerification(string $verificationToken, array $options = []): bool`
- `requestEmailChange(string $newEmail, array $options = []): bool`
- `confirmEmailChange(string $emailChangeToken, string $password, array $options = []): bool`

Auth store side effects mirror the official SDK:

- `authRefresh()` and the successful login variants save the new token and record.
- `confirmVerification($token)` marks the stored record as `verified = true` when the token belongs to the current
  record and it was not already verified.
- `confirmEmailChange($token, $password)` clears the auth store when the token belongs to the current record.
- `update(...)` merges the updated fields into the stored auth record when the updated record is the signed-in one.
- `delete(...)` clears the auth store when the deleted record is the signed-in one.

All methods accept a trailing `array $options = []` parameter supporting `expand`, `fields`, `query` and `headers`.

## Impersonate

Impersonation is a superuser-only operation that returns a new client configured with the impersonated token:

```php
$impersonatedClient = $pb->collection('users')->impersonate('RECORD_ID', duration: 3600);
echo $impersonatedClient->authStore->record()?->id;
```

`impersonate(string $recordId, int $duration = 0, array $options = []): Client` sends the request with the current
superuser token and returns a new `Client` sharing the base URL, language, transport and timeout with the token
stored in its own `MemoryAuthStore`. The duration is in seconds; the server applies its default when `duration = 0`.
Use the returned client for subsequent requests as the impersonated user.
