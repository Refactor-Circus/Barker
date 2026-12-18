# Build log

## Group 1: Foundation
Implemented by an implementer subagent; reviewed by the lead. Gate: phpstan 0, pint pass, type coverage 100 %, 217 tests.
Decisions taken (pending owner review): `->authorization(false)` on the Keystone package (no policies on a public protocol surface); framework 401/403/404/405/413/415/429/503 map to UCP codes `identity_required`/`forbidden`/`not_found`/`method_not_allowed`/`request_too_large`/`unsupported_media_type`/`rate_limited`/`unavailable`; extra config keys `search.default_limit`, `catalog.public_price_disclosure.{policy,description}`, `BARKER_SIGNING_KEY*`, `BARKER_LOCATIONS_JSON`, `BARKER_CURRENCIES`; brick/math narrowed to ^1.0 (Money uses `RoundingMode::HalfUp`).
Outside the file list: `Domains/Identity/Enums/UcpScope.php` (needed by the AC 4 check), `Support/StructuredFields/*` value classes, `tests/Unit/{Protocol,UcpSchema}Test.php`; removed placeholder `lang/en/messages.php`.

## Group 2: Signing
Gate after wave 2: 432 tests (1 skip: Ed25519-without-sodium), phpstan 0, pint pass, type coverage 100 %.
RFC 9421 B.2.4 (ECDSA response) and B.2.6 (Ed25519 request) bases and signatures verified; RFC 7638 §3.1 thumbprint; RFC 9530 examples.
Decisions (pending owner review): contracts take Symfony Request/Response; `verify()` checks Content-Digest first (digest_mismatch precedes signature checks); sha-512 digests also checked; `KeyType`/`KeyStatus` enums; tag/keyid/coverage/time failures report `signature_invalid`, unknown kid or non-verify key `key_not_found` with `unknownKeyId`; `signResponse` is a no-op without an active key.

## Group 3: Identity and throttle
Decisions (pending owner review): Guardian registration deferred to `booted()`; both protected resources always registered, `covers` = plain prefixes; Barker builds its own `BearerChallenge` (Guardian's is final; Domains may not import Guardian) with `realm` = Guardian issuer; `sub` absent or equal to `client_id` = client-credentials (no user), unknown `sub` refused (fail closed); `insufficient_scope` set = the operation's scope; lang keys by enum case name.
Lead fix: `loadTranslationsFrom()` moved to `BarkerServiceProvider::register()` (domain providers boot first).

## Group 4: Agent and negotiation
Decisions (pending owner review): transport-neutral `Support\Negotiator` (REST middleware and MCP share it); with `agent.required=false` an unnegotiated `Negotiated` built from the business capabilities; async discovery answers 503 `discovery_pending`; pre-approved profiles skip the global budget but keep per-URI backoff; profiles cached as arrays, LRU index in one cache entry (not atomic across processes); extra RFC 6890 ranges blocked; `continue_url` = `continue_urls.catalog` else `app.url`; unknown `agent.trust`/`signatures.inbound` throw at read time.
Deviation: `AgentHeader` (static parser) under `Data/`, `Operation` enum under `Support/`, as the spec layout placed them.

## Group 5: Discovery
Decisions (pending owner review): capability `spec` URLs use the per-operation pages (`shopping/catalog/search`, `common/location/lookup`, `common/identity-linking`); endpoints forced to https in production; weak If-None-Match comparison, 304 keeps ETag/Cache-Control/Vary.

## Lead reconciliation after wave 3
`Agent\Support\BusinessCapabilities` is the single capability source: it reads surfaces from `Discovery\Support\Surfaces` (locations only while at least one is configured), and `BuildProfileAction` presents its entries, adding identity-linking `config`. `sha1` (forbidden by the security preset) replaced by sha256 in cache keys. `ext-curl` added to `require` (address pinning uses `CURLOPT_RESOLVE`). Gate: 633 tests, phpstan 0, pint, type coverage 100 %.
