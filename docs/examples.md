# Examples

The repository ships two runnable examples under
[`examples/`](https://github.com/nimcoronet/php-sdk/tree/main/examples).

## Plain quickstart

[`examples/plain/quickstart.php`](https://github.com/nimcoronet/php-sdk/blob/main/examples/plain/quickstart.php) is
a ~40-line CLI script showing:

- Sign in to the `users` auth collection, or sign up and then sign in if the account does not exist yet.
- List records from a collection with a small page size.
- Create a new record with a timestamped body.
- Handling `ClientResponseError` for a missing collection.

It reads configuration from environment variables:

| Variable | Default | Description |
| --- | --- | --- |
| `CORONET_URL` | `http://127.0.0.1:8090` | Server base URL |
| `CORONET_COLLECTION` | `posts` | Collection to list/create records in |
| `CORONET_EMAIL` | `demo@example.com` | Demo user email |
| `CORONET_PASSWORD` | `12345678` | Demo user password |

Run it after installing dependencies and creating the collection (for example `posts` with a required `title` text
field and an optional `body` text field):

```bash
CORONET_URL=http://127.0.0.1:8090 \
php examples/plain/quickstart.php
```

## Symfony 7 Notes app

[`examples/symfony-notes/`](https://github.com/nimcoronet/php-sdk/tree/main/examples/symfony-notes) is a minimal
Symfony 7 web app using the SDK as a service with session-backed authentication (`CallbackAuthStore`). It
demonstrates:

- Email/password sign up and sign in on the `users` auth collection, plus **Continue as guest** using Coronet's
  anonymous auth. When the server returns 403/404 for anonymous auth (for example PocketBase, or Coronet without
  anonymous auth enabled), the guest button is hidden and an explanatory note is shown.
- A notes list scoped to the signed-in user by collection API rules (`user = @request.auth.id`), so each user only
  sees their own notes.
- Creating a note with an optional image upload; the list shows a thumbnail generated with
  `$pb->files->getURL($record, $filename, ['thumb' => '200x200'])`.
- Deleting notes, signing out, and displaying `ClientResponseError` validation/server errors as flash messages.
- An idempotent console command `app:setup` that creates the `notes` collection (title text required, body editor/text,
  image file, user relation to users) with those API rules, given superuser credentials.
- Plain Twig templates with inline CSS (no asset build). The example requires PHP 8.2+ (Symfony 7).

### Running the Symfony example

1. Start Coronet with anonymous auth enabled for `users` (omit `--anonymousAuth=users` to try the guest-unavailable
   path; PocketBase works too, minus guest auth):

   ```bash
   coronet serve --http=127.0.0.1:8090 --dir=./coronet-data --anonymousAuth=users
   ```

2. Create a superuser in the same data directory (only needed for `app:setup`):

   ```bash
   coronet superuser upsert admin@example.com 1234567890 --dir=./coronet-data
   ```

3. Install dependencies and configure the app:

   ```bash
   cd examples/symfony-notes
   composer install
   cp .env .env.local   # then edit .env.local to set CORONET_URL / superuser credentials
   export CORONET_SUPERUSER_EMAIL=admin@example.com
   export CORONET_SUPERUSER_PASSWORD=1234567890
   ```

   `.env` defaults `CORONET_URL` to `http://127.0.0.1:8090`; put overrides (`CORONET_URL`,
   `CORONET_SUPERUSER_EMAIL`, `CORONET_SUPERUSER_PASSWORD`) in `.env.local` or the environment. With `php -S`, prefer
   `.env.local` for `CORONET_URL` because the built-in server does not populate process environment variables into
   `$_ENV` by default.

4. Create the `notes` collection (idempotent — safe to run again):

   ```bash
   php bin/console app:setup
   ```

5. Serve the app:

   ```bash
   php -S 127.0.0.1:8000 -t public
   # or: symfony serve
   ```

   Open <http://127.0.0.1:8000>, sign up (or continue as guest), and add notes.

Auth is wired by `App\Service\CoronetClientFactory`, which creates the `Coronet\Client` with a `CallbackAuthStore`
stored in the Symfony session under `coronet_auth`; `config/services.yaml` injects `CORONET_URL`. No tokens or user
data are kept outside the session. See [Frameworks](frameworks.md#symfony) for the service and factory code.
