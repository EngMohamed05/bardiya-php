# Changelog

## [0.2.0] — 2026-12-25

- Added `getSessionIntegrity` (40/40 contract operations) and excluded `/stream` and `/integrity` from read-plane routing.
- Dedicated `$this->streamHttp` (`timeout => 0`, no retry/read-plane middleware) for `streamSession()`.
- Widened `Route::$geometry` (`mixed`) to deserialize both GeoJSON arrays and encoded `polyline`/`polyline6` strings.

## [0.1.0] — 2026-11-29

- Generated from the shared public contract `1.1.0` (39 operations).
- Maps credential (`X-API-Key`) and Tracking credential
  (`Authorization: Bearer`) are separate and never mixed.
- Tracking reads routed to the read plane.
- Typed `BardiyaException` extending the generated `ApiException`, with envelope
  parsing, request id, `Retry-After` and the terminal sandbox rule.
- Retries only safe-to-repeat operations, honouring `Retry-After`.
- `TrackingStream` over Guzzle's streamed response, with lazy SSE parsing.
- `WebhookSignature` verification with a 300-second replay window and
  `hash_equals`.
- `IngestClient` for short-lived device-scoped ingest credentials.
- Laravel integration sketch.
- Not published to Packagist yet.

Changed:

- `HistoryPoint.event_id` is an integer (`tracking_location_events.id`, a
  PostgreSQL BIGINT) as of contract 1.1.0. Contract 1.0.0 declared it as a
  string while the server always returned a JSON number, so strict decoders
  rejected a populated history page.

Fixed:

- Tracking reads follow an explicit base URL when no read base URL is given,
  instead of silently using the production read host.
- Default `retryPostComputations` to `false` and require explicit opt-in even
  when `Idempotency-Key` is supplied (quota and Free Sandbox debits are not
  idempotent), fall back once from read-plane `409`/`429`
  `X-Billing-Plane: write` refusals, expose rate-limit metadata and
  `isPaymentRequired`/`isAuthError`/`isTerminalSandboxExhaustion` on
  `BardiyaException`, add `BardiyaClient::isDegradedDirections`, and allow 60s
  bounded future clock skew in `WebhookSignature`.
