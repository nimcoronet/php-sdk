# Testing

## Unit tests and static analysis

Unit tests use a `MockTransport` that records requests and returns scripted responses, so they run without a server.
They cover the client core, filter escaping, auth stores, multipart encoding, records/auth, the realtime SSE
protocol, files, batch and admin services.

```bash
composer test
composer analyse
```

- `composer test` runs `vendor/bin/phpunit` (the `integration` group is excluded by `phpunit.xml.dist` by default).
- `composer analyse` runs PHPStan at level 8 on `src/`.

## Integration tests

Integration tests are tagged with the `integration` group and skipped unless `CORONET_URL` / `POCKETBASE_URL` are
set. They exercise the real flows (records, auth, files, realtime, batch and admin services) against a running
Coronet and/or reference PocketBase server.

The `scripts/integration.sh` helper starts fresh Coronet (with `--anonymousAuth=users`) and reference PocketBase
instances on free ports in `8650-8699` using temporary data directories, creates superusers through each CLI, runs
the integration tests against both, and stops both servers:

```bash
CORONET_BIN=../nimbase/tmp/coronet-dev \
PB_BIN=../nimbase/tmp/pocketbase-ref \
./scripts/integration.sh
```

Environment overrides used by the script:

| Variable | Default | Description |
| --- | --- | --- |
| `CORONET_BIN` | `../nimbase/tmp/coronet-dev` | Coronet server binary |
| `PB_BIN` | `../nimbase/tmp/pocketbase-ref` | Reference PocketBase binary |
| `CORONET_ADMIN_EMAIL` | `admin@example.com` | Superuser email created in both servers |
| `CORONET_ADMIN_PASSWORD` | `1234567890` | Superuser password created in both servers |

To run the integration tests directly against already-running servers, set `CORONET_URL` and/or `POCKETBASE_URL`
and run PHPUnit with the integration group:

```bash
CORONET_URL=http://127.0.0.1:8090 POCKETBASE_URL=http://127.0.0.1:8091 \
vendor/bin/phpunit --no-configuration --bootstrap vendor/autoload.php \
  --group integration tests/Integration
```

Anonymous-auth tests run only against Coronet, since the anonymous endpoints are a Coronet extension.

## CI

`.github/workflows/ci.yml` runs `composer install --prefer-dist`, `composer test` and `composer analyse` on PHP 8.1,
8.3 and 8.4, plus a job that installs the Symfony Notes example and runs
`php bin/console lint:twig templates` and `php bin/console lint:container`.
