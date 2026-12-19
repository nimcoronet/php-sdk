# Changelog

## 0.1.0

Initial release of the Coronet PHP SDK.

- `Coronet\Client` with `CurlTransport`, pluggable `HttpTransport`, `buildUrl()`, JS-compatible
  `filter()` escaping, `send()` raw requests, `beforeSend` / `afterSend` hooks and `ClientResponseError`.
- Auth stores: `MemoryAuthStore`, `SessionAuthStore` and `CallbackAuthStore`, with token/record storage, JWT-based
  `isValid()`, `isSuperuser()` and `onChange()` listeners.
- Authentication flows: password, OAuth2 code, OTP, MFA continuation, token refresh, password reset, email
  verification, email change, impersonation, plus Coronet's `authAnonymous()` and `upgradeAnonymous()` extensions.
- Records: full CRUD, `getList()`, `getFullList()`, `getFirstListItem()`, `Record` and `ResultList` models,
  file uploads with multipart `@jsonPayload` encoding.
- Blocking realtime SSE subscriptions with topic filtering, reconnect backoff, resubscription and `stop()`.
- Files: `getURL()` and `getToken()`.
- Transactional batch requests with per-collection `create`, `update`, `upsert` and `delete` builders.
- Admin services: collections, settings, logs, backups, crons, health and raw SQL.
- Multi-tenancy support through subdomain or `/t/<slug>` base URLs.
- Documentation site, plain quickstart and a Symfony 7 Notes example app.
