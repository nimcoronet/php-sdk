# Coronet PHP SDK: Symfony 7 Notes example

A minimal Symfony 7 web app using the Coronet PHP SDK as a service with
session-backed authentication (`CallbackAuthStore`).

Features:

- Email/password sign up and sign in on the `users` auth collection.
- "Continue as guest" using Coronet's anonymous auth (`--anonymousAuth=users`).
  If the server answers 403/404 (e.g. PocketBase, or Coronet without anonymous
  auth enabled), the button is hidden and an explanatory note is shown.
- Notes list scoped to the signed-in user by collection API rules
  (`user = @request.auth.id`), so each user only sees their own notes.
- Create a note with an optional image upload; the list shows a thumbnail
  generated with `files->getURL(..., ['thumb' => '200x200'])`.
- Delete notes and sign out. Server/validation errors are shown as flash messages.

## Run it

1. Start Coronet with anonymous auth enabled for `users` (skip `--anonymousAuth=users`
   to try the "guest unavailable" path; PocketBase works too, minus guest auth):

   ```bash
   coronet serve --http=127.0.0.1:8090 --dir=./coronet-data --anonymousAuth=users
   ```

2. Create a superuser in the same data directory (only needed for `app:setup`):

   ```bash
   coronet superuser upsert admin@example.com 1234567890 --dir=./coronet-data
   ```

3. Install dependencies and configure the example:

   ```bash
   cd examples/symfony-notes
   composer install
   cp .env .env.local   # then edit .env.local to set CORONET_URL / superuser credentials
   export CORONET_SUPERUSER_EMAIL=admin@example.com
   export CORONET_SUPERUSER_PASSWORD=1234567890
   ```

   `.env` defaults `CORONET_URL` to `http://127.0.0.1:8090`; put overrides
   (`CORONET_URL`, `CORONET_SUPERUSER_EMAIL`, `CORONET_SUPERUSER_PASSWORD`) in
   `.env.local` or the environment. With `php -S`, prefer `.env.local` for
   `CORONET_URL` because the built-in server does not populate process
   environment variables into `$_ENV` by default.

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
   The example requires PHP 8.2+ (Symfony 7).

> **Security:** before anything other than local use, set a real, strong
> `APP_SECRET` in `.env.local` (the placeholder in `.env` is only for local
> development). For example:
>
> ```bash
> php -r 'echo "APP_SECRET=".bin2hex(random_bytes(32)).PHP_EOL;' >> .env.local
> ```
>
> All POST forms include Symfony CSRF tokens and handlers reject requests with
> a missing or invalid token.

## How auth is wired

`App\Service\CoronetClientFactory` creates the `Coronet\Client` service with a
`CallbackAuthStore` stored in the Symfony session under `coronet_auth`.
`config/services.yaml` injects `CORONET_URL`; no tokens or user data are kept
outside the session.

## Reset / clean up

Delete the `coronet-data` directory (or the `notes` collection via the admin API/UI)
to start over; application state otherwise lives only in the session cookie and
the Coronet data directory. `vendor/` and `var/` are ignored by git.
