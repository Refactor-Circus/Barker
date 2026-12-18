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

## Groups 6 (catalog) and 7 (locations)

Built in parallel by implementer subagents; gate run by the lead after both: 927 tests (926 passed, 1 skipped), PHPStan 0, Pint pass, type coverage 100%.

### Group 6 decisions (decided during build, pending owner review)

- Actions take `(Data, Negotiated, ?Identity, bool $tokenPresented)`; the action runs the scope gate and picks the buyer. The controller asks `ScopePolicy::buyer()` again for Cache-Control (BuyerResolver runs twice per REST request; acceptable for v0.1, memoise later if costly).
- Cache headers: `private, no-store` for a linked buyer, `private, no-cache` otherwise; `Vary: Authorization, UCP-Agent`.
- Response signed when `signatures.responses` lists the operation.
- The four built-in product extensions are always tagged `barker.product_extension` and read their `extensions.*.enabled` flag at run time; provider and option-source calls are gated on the same flags.
- Batching: one `prices()` per source page read; lookup and get_product make one `prices()` and one `availability()` call; `quantityPrices()` once per requested quantity; `questionsFor()` once per response.
- Unpriced: price null, or 0 without `isFree`. Unpriced items go to `actions["{ns}.resolve_pricing"]` with a `warning pricing_unavailable`. An unpriced get_product answers a 200 error envelope `pricing_unavailable` (requires_buyer_review) with `continue_url`, because `error_response` cannot carry actions and `get_product_response` requires a priced product.
- not_found: get_product answers `not_found` (unrecoverable); lookup adds `info not_found` per unknown id; hidden or filtered products are dropped silently (no existence leak).
- `identity_optional` only to a public caller, only when identity linking is advertised and `optional_message` is on, and only when the response has products or actions.
- Option relaxation: `preferences` order first, then the rest in request order, dropped from the end; nothing survives means the featured variant's options become `selected`. Option signals are `{label, available, exists}` against the rest of the selection.
- `limits.lookup_ids` counts distinct ids; over it is a 400 `request_too_large` at `$.ids` before any dependency is called.
- Cursor: base64url JSON `{v:1, fp, page, offset, sig}`, HMAC-SHA256; fingerprint covers query, filters (recursively ksorted), limit and currency.
- Price filter compares the presented price in `context.currency`; with none it assumes `barker.currency` plus `info filter_currency_assumed`; an unsupported currency skips the filter with `warning filter_ignored`.
- Pricing metadata `{basis, source, observed_at, source_updated_at?, requires_revalidation: true}`; inventory metadata `{locations}`.
- An extension that writes outside its namespace or throws is reported and its block omitted; the request does not fail.
- Quantity pricing quantities validated by hand (dotted context key): 1-3 distinct integers 1..10000, else 400 at `$.context['{ns}.quantities']`.
- `context` is validated as an array only; a nested `context.currency` rule made Keystone `validated()` drop dotted context keys. Currency is checked in `CatalogFilters::make`.

### Group 7 decisions (decided during build, pending owner review)

- `LocationCriteria` and `LocationMatcher` split filtering from the source, so any `LocationSource` gets the same matching.
- Unsupported filters are reported at `$.filters` rather than failing the request.
- Offset cursor for locations (no stable source paging to fingerprint against beyond the config list).
- Request bodies decoded raw to keep dotted extension keys.
- `ConfigLocationSource` detects config changes so Octane workers see edits.
- Exception days that run overnight close at the exception day's close, not the regular day's.
- `Surfaces` advertises locations only when the source has entries (`rescue(fn () => $this->locations->all() !== [], false)`).

### Deviations

- `CatalogPipeline` and `CatalogRun` are shared orchestration in Support, not Actions; the three Actions stay thin.
- `PriceSheet` is a mutable final class with `public private(set)` properties, filled step by step during one request.
- Location value objects: one is final non-readonly for the same reason (see group 7 report).
