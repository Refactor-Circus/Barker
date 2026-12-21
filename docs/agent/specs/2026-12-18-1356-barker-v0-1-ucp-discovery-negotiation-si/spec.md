# Barker v0.1: UCP discovery, negotiation, signatures, identity linking, catalog and locations

## Goal

Barker lets any Laravel shop serve the business side of the Universal Commerce Protocol `2026-08-25` over REST and MCP. It covers discovery, negotiation, message signatures, identity linking through Guardian, catalog search, lookup and product detail, and locations. Agents get a conformant, fail-closed surface. Hosts bind their own catalog, prices and stock through contracts.

**Sources:**
- Decisions: [shape.md](shape.md), where D-B* decisions are build decisions pending owner review and D-0xx refers to the draft.
- Wire facts: [protocol-notes.md](protocol-notes.md).
- Approved draft: `<host-app>/docs/agent/product/parity/new-packages/ucp/spec.md`. Its numbering differs from this spec's.

**Conventions in this spec:**
- `{ns}` is `barker.extensions.namespace`.
- "Envelope" means `error_response.json`.
- Every config key below is under `barker.`.

## Acceptance criteria

### Foundation

1. `Protocol::VERSION === '2026-08-25'` is the only occurrence of that literal under `src/` and `config/`; an arch test fails on any other. `Protocol` builds `specUrl()`, `schemaUrl()` and `serviceSchemaUrl()` from `https://ucp.dev/{VERSION}/…`.
2. `BarkerServiceProvider` extends Keystone's `PackageServiceProvider` (`Package::make('barker', …)->server(BarkerServer::class)`). It registers one domain provider per domain and the middleware aliases `barker.http`, `barker.identity`, `barker.throttle`, `barker.negotiate` and `barker.mcp-status`, and publishes the tags `barker`, `barker-config` and `barker-lang`.
3. `config/barker.php` documents every section with a banner. `env()` appears only as defaults, booleans use `filter_var(..., FILTER_VALIDATE_BOOLEAN)`, and the banners of the public surfaces (`routes`, `mcp`) say they are public by design and name the identity and throttle middleware. The sections are: `discovery`, `routes`, `mcp`, `http`, `agent`, `signatures`, `signing`, `identity`, `identity_linking`, `catalog`, `pricing`, `currency`, `currencies`, `limits`, `search`, `locations`, `continue_urls`, `errors`, `extensions`, `showroom`, `polycart`, `roster`, `guardian` and `cortex`.
4. Boot throws `InvalidConfigurationException` naming the key when any of these holds:
   - `discovery.max_age` is under 60;
   - more than one signing key is `active`;
   - `extensions.namespace` (default: the reversed `app.url` host) does not match the reverse-domain pattern while the catalog is on;
   - a REST or MCP endpoint is not `https` in production;
   - `identity_linking.scopes` names a scope Barker does not serve;
   - an enabled integration lacks a required setting.
5. `Money` (`final readonly`, `int $amount`, `string $currency`) is built by `fromMinor()` and `fromDecimal(string|int, currency, quantity = 1)`. `fromDecimal` uses brick/math, rounds HALF_UP once and rejects floats. A bundled ISO 4217 exponent table is used. Each of these throws `InvalidMoneyException`: an unknown currency, a negative amount, a result over 2^53 − 1, a quantity under 1.
6. `StructuredFields` parses and serialises RFC 8941 Dictionaries, Inner Lists, Parameters and bare items (String, Token, Integer, Decimal, Boolean, Byte Sequence). It passes the RFC 8941 examples, and rejects malformed input with `InvalidStructuredFieldException`.
7. **`barker.http` (`ProtocolHttp`):**
   - it forces JSON responses;
   - with `http.require_request_id` on (default), a REST request without `Request-Id` answers 400 `invalid_request` with path `$.headers['Request-Id']`;
   - every response echoes `Request-Id`;
   - a REST request body that is not `application/json` answers 415 in the envelope;
   - every exception on the protocol surface becomes the envelope: `ProtocolErrorException` keeps its code and status, `ValidationException` becomes 400 `invalid_request` with one `recoverable` message per field and an RFC 9535 `path`, and anything else is reported and answers 500 `internal_error`;
   - no exception message, trace or class name reaches a body.

   The `mcp` parameter (`barker.http:mcp`) skips the `Request-Id` and content-type requirements.
8. Every non-2xx REST body, and every 200 error result, is the envelope `{ucp:{version, status:"error"}, messages:[{type:"error", code, content, severity, path?}], continue_url?}`. MCP protocol errors are JSON-RPC errors with `data: {code, content, continue_url?, retry_after?}`.

### Discovery and keys

9. `GET /.well-known/ucp` (route `barker.profile`) answers 200 at the host root, whatever `routes.prefix` is, while `discovery.enabled` is on. It sends `Cache-Control: public, max-age={discovery.max_age}` (default 300), a strong `ETag` over the body, and `Vary: Accept-Encoding`. `If-None-Match` answers 304. It never redirects.
10. The body is `{ucp:{version, services, capabilities, payment_handlers:{}}, keys:[…]}` and validates as `profile.json#/$defs/business_schema`.
    - `services["dev.ucp.shopping"]` has one entry per enabled transport: `rest` with `endpoint = url(routes.prefix)`, and `mcp` with `endpoint = url(mcp.web.route)`. Each carries `version`, `spec` and `schema` (the shopping `rest.openapi.json` or `mcp.openrpc.json`).
    - `services["dev.ucp.common"]` has the same pair, pointing at the common service documents, while locations are served.
    - No endpoint has a trailing slash.
11. `capabilities` advertises entries of `{version, spec, schema, config?}` for:
    - `dev.ucp.shopping.catalog.search` and `.lookup` while the catalog is on;
    - `dev.ucp.common.location.search` and `.lookup` while locations are on and the `LocationSource` has at least one location;
    - `dev.ucp.common.identity_linking` while `identity_linking.enabled` is on, with `config.scopes` taken from `identity_linking.scopes` (always present, `{}` by default) and `config.providers` only when configured.

    A feature test switches REST, MCP, the catalog, locations and identity linking off one at a time, and asserts the profile drops exactly those entries. Cart, checkout and order never appear, and `supported_versions` is omitted.
12. `keys` is the JWK Set of every valid configured key, active first.
    - EC P-256 keys appear as `{kid, kty:"EC", crv:"P-256", x, y, use:"sig", alg:"ES256"}`.
    - Ed25519 keys appear as `{kid, kty:"OKP", crv:"Ed25519", x, use:"sig", alg:"EdDSA"}`, and only when ext-sodium is loaded.
    - `kid` is the RFC 7638 thumbprint; a unit test reproduces the RFC 7638 §3.1 example.
    - The output never contains `d` or `PRIVATE KEY`.
13. A key entry is `{pem?|path?, status: active|retiring, created_at?}`, with `pem` winning over `path`. A key that is unreadable or of an unsupported type is skipped with one `Log::warning` naming its index, never its material, and the profile still answers 200. With no keys, `keys` is `[]`.
14. `barker:keys:generate [--type=ec|ed25519]` prints a new private key PEM and its `kid`, writes no file and exits 0. `barker:keys:check` exits 1 with a warning when the active key's `created_at` is older than `signing.rotation_days` (90), and exits 0 otherwise. The README gives the rotation procedure: publish the new key, sign with it, keep the old one `retiring` for at least `max(7 days, discovery.max_age + agent.max_ttl)`, then remove it; on compromise, remove it at once.

### Negotiation

15. Every REST protocol route needs `UCP-Agent`, parsed as an RFC 8941 Dictionary whose `profile` is a String holding an absolute `https` URL, with no userinfo or fragment and at most 2,048 characters. Every MCP `tools/call` needs `arguments.meta["ucp-agent"].profile`. A missing or invalid value answers `invalid_profile_url` (REST 400; MCP -32001 with HTTP 400). With `agent.required = false`, a request without it continues as an unnegotiated caller.
16. **`SafeProfileFetcher` (behind the `ProfileFetcher` contract):**
    - every A and AAAA record (through a swappable `HostResolver`) must be outside the RFC 6890 special-purpose ranges, including `127.0.0.0/8`, `10/8`, `172.16/12`, `192.168/16`, `169.254/16`, `100.64/10`, `0/8`, `::1`, `fc00::/7`, `fe80::/10` and `::ffff:0:0/96`;
    - the connection is pinned to the checked address (`CURLOPT_RESOLVE`), with no redirects, no proxy, a 2 s connect timeout and 3 s in total;
    - the body is streamed into a bound of `agent.max_profile_bytes` (default 1 MiB, minimum 128 KiB);
    - the profile must parse as JSON and validate as a platform profile (`ucp.version`, `ucp.services`, `ucp.payment_handlers`, a capabilities map of arrays). A malformed profile answers `profile_malformed` (422 / -32001), and an unreachable one answers `profile_unreachable` (424 / -32001).

    Unit tests cover the address policy for IPv4 and IPv6, and feature tests use `Http::fake` with a fake resolver; no test makes a real network call.
17. **Profile cache:**
    - TTL is `clamp(max-age, 60, agent.max_ttl)` (default 300), and at least 60 s even with `no-store` or no `Cache-Control`;
    - at most `agent.cache_size` (1,000) entries, evicting the least recently used;
    - uncached fetches share a global budget of `agent.discovery_per_minute` (60). Past the budget, or for a URL in failure backoff (exponential from 30 s up to 15 min), the answer is 503 `discovery_throttled` with `Retry-After`;
    - with `agent.async_discovery` on, an uncached profile answers 503 with `Retry-After: 2` and dispatches `ResolveProfileJob`.
18. **Platform registry:**
    - `agent.trust` is `allow_all` (default) or `allowlist`;
    - `agent.trusted_profiles` lists pre-approved profile URIs, which skip the discovery budget;
    - under `allowlist`, an unlisted profile answers `profile_not_trusted` (403 / -32000).
19. A platform `ucp.version` other than `Protocol::VERSION` answers `version_unsupported` (422 / -32001), and the content names the supported version.
20. Capabilities are intersected by exact version, keeping the highest common version, and extensions are pruned when none of their `extends` parents survive. The operations need these capabilities:
    - `search_catalog`: `dev.ucp.shopping.catalog.search`;
    - `lookup_catalog` and `get_product`: `dev.ucp.shopping.catalog.lookup`;
    - `search_locations` and `lookup_locations`: `dev.ucp.common.location.{search,lookup}`.

    When the needed capability is missing, the answer is HTTP 200, or an MCP result, with `{ucp:{version, status:"error", capabilities:{}}, messages:[{type:"error", code:"capabilities_incompatible", severity:"unrecoverable", content}], continue_url}`. `continue_url` comes from `continue_urls.catalog` (default `app.url`).
21. Every successful protocol response has `ucp: {version, capabilities: {<operation capability>: [{version}]}}`.
22. A negotiated request carries the attributes `barker.platform` (`PlatformProfile`) and `barker.negotiated` (`Negotiated`). One `barker.request` log line is written with `{request_id, profile_host, operation, outcome}`, and never query text or coordinates.
23. **Identity binding (D-B9):** when a bearer token was accepted and no signature was verified, `AgentBinding` decides:
    - `identity.binding.mode = registered` (default) refuses a mapped client whose profile does not match `identity.binding.clients[client_id]`, with 403 `profile_not_trusted`;
    - `strict` also refuses unmapped clients;
    - `off` skips the check.

### Signatures

24. When a request has a body and a `Content-Digest` header, the `sha-256` digest is checked, and a mismatch answers `digest_mismatch` (400 / -32600). Unknown digest algorithms are ignored. If only unknown ones are present, the digest is unverified, and any signature covering `content-digest` is skipped.
25. `signatures.inbound` is `off`, `optional` (default) or `required`.
    - When `Signature` and `Signature-Input` are present, each signature is verified against the `UCP-Agent` profile's signature-capable `keys[]`.
    - The algorithm comes from the JWK: ES256 always, EdDSA when sodium is loaded.
    - ECDSA signatures are raw `r||s`.
    - An unknown `keyid` forces one profile refetch, at most once per 60 s per origin.
    - The request passes when at least one signature verifies.
    - When every signature is skipped or fails, the answer uses the first failure's code: `key_not_found` (401), `algorithm_unsupported` (400 / -32600) or `signature_invalid` (401). MCP uses -32000 for the 401s.
    - Under `required`, an unsigned request answers `signature_missing` (401 / -32000).
26. **Coverage:**
    - A signature is skipped unless it covers `@method`, `@authority` and `@path`, plus each of these when it applies: `@query` (when there is a query), `ucp-agent`, `signature-agent` and `idempotency-key` (each when the header is present), and `content-digest` and `content-type` (when there is a body).
    - Signatures tagged `web-bot-auth`, or with any other `tag`, are skipped in v0.1.
    - An `expires` in the past, or a `created` more than `signatures.max_skew` (300 s) in the future, fails the signature.
    - A verified request sets `barker.signature_verified = true`, which satisfies AC 23.
27. `SignatureBase` reproduces the RFC 9421 signature bases of Appendix B.2.4 and B.2.6. `HttpMessageVerifier` verifies the B.2.4 ECDSA signature with the B.1.3 key, and the B.2.6 Ed25519 signature (when sodium is loaded).
28. `Signer::signResponse($response)` adds `Content-Digest`, `Signature-Input` (`("@status" "content-digest" "content-type");created;keyid`) and `Signature` with the active key. It runs when `signatures.responses` lists the operation (default `[]`). A round-trip test verifies the result with the package's own verifier.

### Identity

29. `UcpScope` is a string-backed enum with `CatalogSearch = 'dev.ucp.shopping.catalog.search:read'` and `CatalogLookup = 'dev.ucp.shopping.catalog.lookup:read'`. Each value matches the identity_linking.json scope-token pattern.
30. With `guardian.enabled` on (default), Barker registers, from `boot()`:
    - the `UcpScope` definitions through `Guardian::oauthScopes()`;
    - the protected resources `barker-rest` (the REST endpoint) and `barker-mcp` (the MCP endpoint) through `Guardian::protectResource()`, with `scopes_supported` and `covers`.

    `Barker::scopes()` and `Barker::protectedResources()` return both lists for hosts without Guardian.
31. **`barker.identity` (`ResolveIdentity`)**: without a bearer, the request continues as public. With a bearer, the `IdentityResolver` validates it:
    - **`GuardianIdentityResolver`:**
      - `AccessTokenVerifier::verify()` checks signature, expiry and revocation;
      - the issuer must be one of the resource's authorization servers, or `Issuer::url()`;
      - when `identity.audience.enforce` is on (default `true`, since Guardian supports RFC 8707), the audience must include the resource identifier;
      - the user is resolved from `sub` through `identity.user_provider` (default the `api` guard's provider).
    - **`GuardIdentityResolver`** (Guardian off): tries `identity.guards` (default `['api']`) and reads scopes from `tokenCan`.
    - An invalid token answers `identity_required` (401) with `WWW-Authenticate: Bearer realm="{issuer}", error="invalid_token", resource_metadata="{prm url}"` and the envelope. Over MCP, the HTTP 401 carries the same header.
32. **Gating:** for operations whose scope is listed in `identity_linking.scopes`:
    - no valid user token answers `identity_required` (401). `WWW-Authenticate` has no `error` when no token was sent.
    - a token without the scope answers `insufficient_scope` (403) with `WWW-Authenticate: Bearer realm, error="insufficient_scope", scope="{full required set}", resource_metadata`.

    Message severity is `requires_buyer_review`. A test asserts that the advertised `config.scopes` and the gates come from the same config.
33. **A linked buyer** is a request where all of these hold:
    - the identity is valid;
    - the scope policy `identity.personalization.scopes` holds: `any_ucp` (default; the token has any `UcpScope`), `operation` (the operation's scope) or `none`;
    - `BuyerResolver::resolve($user)` returns a `Buyer`.

    A dataset covers token absent or valid, scope present or absent under each policy, audience right or wrong, and buyer present or absent, on both transports.

### Rate limiting

34. **`barker.throttle`:**
    - it limits per principal, then per profile host, then per IP, at `limits.per_minute` (default 120);
    - responses carry `RateLimit-Policy: "barker";q={limit};w=60` and `RateLimit: "barker";r={remaining};t={reset}`;
    - a 429 adds `Retry-After` and the envelope with `rate_limited`. Over MCP it is -32000 with `data.retry_after` and HTTP 429.

### Catalog: REST

35. While `routes.enabled` (default) and `catalog.enabled` (default) are on, these routes are registered under `routes.prefix` (`ucp`) with `routes.middleware` (default `['barker.http', 'barker.identity', 'barker.throttle', 'barker.negotiate']`):

    | Method | Path | Name | Operation |
    |---|---|---|---|
    | POST | `catalog/search` | `barker.catalog.search` | `search_catalog` |
    | POST | `catalog/lookup` | `barker.catalog.lookup` | `lookup_catalog` |
    | POST | `catalog/product` | `barker.catalog.product` | `get_product` |

    `lookup` and `product` are registered together.
36. **Search input** (`SearchCatalogData`):
    - fields: `query` (≤ 1,024 characters), `filters.categories[]`, `filters.price.{min,max}` (non-negative integers), `pagination.{cursor (≤ 2,048), limit (1 to limits.page_size_max, 50)}`, `context`, `signals`, `attribution`;
    - unknown fields are ignored;
    - a request with no `query` and no filter answers 400 `invalid_request`;
    - the default limit is 10.
37. **Search response:** `{ucp, products[], pagination:{has_next_page, cursor iff has_next_page}, messages?, actions?, policies?}`. An empty result has `products: []` and no messages.
38. **Read-ahead:** the action reads `CatalogSource::search()` pages from the cursor position, and keeps rows that survive visibility, pricing and filters. It stops at the first of:
    - a full page, with the cursor naming the first unused row;
    - a short source page, with no cursor;
    - `search.read_ahead.max_pages` (10) read;
    - `search.read_ahead.max_seconds` (5).

    It can be switched off (`search.read_ahead.enabled`). No cursor is issued past `search.max_page` (100).
39. **Cursor:** opaque base64url of `{v:1, fp, page, offset, sig}`.
    - `fp` is SHA-256 over the canonical `[query, sorted filters, limit, context.currency]`.
    - `sig` is an HMAC-SHA256 with the app key.
    - A bad `sig`, a different `fp`, a page outside `[1, max_page]` or an offset outside `[0, limit)` answers 400 `invalid_cursor`.
    - Reordered filter keys accept the same cursor.
40. **Lookup:**
    - `ids[]` holds 1 to `limits.lookup_ids` (10) strings of at most 255 characters. More answers 400 `request_too_large` (MCP -32602) before any dependency is called.
    - Ids are deduplicated and resolved in one `CatalogSource::resolve()` call, as product id, variant id or SKU.
    - Every variant carries `inputs[{id, match}]`: `exact` for a variant id or SKU, `featured` for a product id, `alias` for a superseded identifier. A product matched by several ids is returned once, with every matching input.
    - Each unknown id adds `{type:"info", code:"not_found", content:<id>}`.
    - A hidden product adds nothing.
    - Filters apply after resolution.
    - The answer is always 200, with no pagination.
41. **`get_product`:**
    - It takes `id`, `selected[]` (`{name, label}`, each name once), `preferences[]`, `filters` and `context`.
    - A product id returns the featured variant plus the variants matching the effective selection.
    - A variant id puts that variant first, and its options override `selected`.
    - When no variant matches the whole selection, options are dropped from the end of `preferences`, then in reverse request order, until one matches.
    - `product.selected` is the effective selection (or the featured variant's options) whenever the product has options. Each `product.options[].values[]` carries `available` and `exists` relative to it.
    - An unknown or hidden id answers 200 with `ucp.status: "error"` and an `unrecoverable` `not_found` error.

### Catalog: presentation and pricing

42. **Products** validate as `product.json`, and lookup variants as `lookup_variant`. The presented values are:
    - `description.plain` falls back to the title;
    - `price_range` and `list_price_range` (when any variant has a list price) are computed from the presented variants;
    - categories are `{value, taxonomy: catalog.taxonomy}` (default `merchant`);
    - `url`, `handle`, `media` and `tags` are passed through;
    - amounts are integers, at most 2^53 − 1.
43. **Visibility:** items that `CatalogVisibility::visible()` refuses are dropped silently. Read-ahead fills the gap, and lookup or product correlation never reveals them.
44. **A public caller** (no linked buyer):
    - `price` is the item's public price and `list_price` its compare-at price;
    - with `extensions.pricing.enabled` (default), `metadata["{ns}.pricing"] = {basis:"public", source:"catalog", observed_at, source_updated_at?, requires_revalidation:true}`;
    - while identity linking is advertised and `identity.optional_message` is on (default), there is one `info` `identity_optional` message;
    - with `catalog.public_price_disclosure.enabled`, each priced variant gets a `warning` with `presentation:"disclosure"`, `code` equal to the policy type `{ns}.policy.{catalog.public_price_disclosure.policy}` and a `path` to the variant, plus one `policies[]` entry of that type with a `description` and `applies_to`.
45. **Unpriced items:** an item with no price for this caller is not presented. It goes to `actions["{ns}.resolve_pricing"]` as `[{id, config:{product_id, reason:"public_price_unavailable"|"account_price_unavailable"}}]` with unique ids, and a `warning` with code `pricing_unavailable` says the product exists. A price of 0 is shown only when `CatalogVariant::$isFree` is true.
46. **A linked buyer** gets:
    - prices from one batched `PriceProvider::prices($buyer, $variants)` call per presented page, with `metadata["{ns}.pricing"].basis = "account"` and `list_price` set to the public price when that is higher;
    - availability from one `AvailabilityProvider::availability($buyer, $variants)` call, mapped to `availability{available, status}`. With `extensions.inventory.enabled` it is also mapped to `metadata["{ns}.inventory"]` per location;
    - no `identity_optional` message.
47. **Fail closed:**
    - A `PricingUnavailableException`, or any throwable from `PriceProvider::prices()`, answers 503 `pricing_unavailable` with `Retry-After: {errors.retry_after}` (30). Over MCP it is -32000 with `data.retry_after` and HTTP 503. It never falls back to public prices.
    - Availability failures answer 503 `availability_unavailable`.
    - A `CatalogSource` failure answers 503 `catalog_unavailable`.
48. **Quantity pricing** (`extensions.quantity_pricing.enabled`):
    - `context["{ns}.quantities"]` holds 1 to 3 distinct integers from 1 to 10,000, and applies to lookup and product for linked buyers, for items that need no configuration;
    - each quantity makes one `PriceProvider::quantityPrices()` call, giving `metadata["{ns}.quantity_pricing"]` per variant: `available` (with `unit_price`), `temporarily_unavailable` when the call throws, or `price_unavailable`;
    - an unlinked caller gets an `info` `{ns}.quantity_pricing_requires_account` message, and no provider is called.
49. **Configuration** (`extensions.configuration.enabled`): items with `requiresConfiguration` get `metadata["{ns}.configuration"] = {status: required|unavailable|unknown, questions[]}` from `OptionSource::questionsFor()`, and an `info` `{ns}.configuration_review` message. A failing source is reported and gives `unavailable`.
50. **Product extensions:** every service tagged `barker.product_extension` (`ProductExtension::extend(ProductContext): ExtensionResult`) may add `metadata` keys under `{ns}`, plus messages and policies. A key outside `{ns}` throws `InvalidExtensionException`. An extension that throws is reported, and its block is omitted.
51. **Filters** apply after pricing:
    - categories match any `value`;
    - `price.min`/`max` compare the presented price in `context.currency`. Without `context.currency`, they use `currency`, with an `info` `filter_currency_assumed`;
    - a currency outside `currencies` gets a `warning` `filter_ignored`, and the filter is skipped.
52. Catalog responses carry `Cache-Control: private, no-store` for a linked buyer and `private, no-cache` otherwise, plus `Vary: Authorization, UCP-Agent`.

### Locations

53. While `locations.enabled` (default) is on, `POST {prefix}/locations/search` (`barker.locations.search`, `search_locations`) and `POST {prefix}/locations/lookup` (`barker.locations.lookup`, `lookup_locations`) are registered with the protocol middleware.
54. **Search:**
    - inputs: `query`, `distance{center{latitude,longitude}, max ≤ limits.location_radius_m (1,000,000)}`, `serves` (exactly one of `point` or `address`, otherwise 400), `filters{amenities[], hours.open_at, items[]}` and `pagination`. An unknown filter key answers 400.
    - `query` matches `id`, `name`, `address_locality` and `address_region`, case-insensitively.
    - Distance is haversine with R = 6,371,000 m, inclusive, and excludes locations without `geo`.
    - `hours.open_at` is evaluated in the location's timezone, including overnight ranges, `exception_hours` and closures. Unknown hours never match.
    - `items` and `serves` go to `LocationSource::canProvide()` / `serves()`. `ConfigLocationSource` answers `false`.
    - The response is `{ucp, locations[], pagination}`.
55. **Lookup:** `ids[]` with at least one entry and the same criteria. Results come in source order with `inputs:[{id}]`, and unknown ids get an `info` `not_found`. Past `limits.location_ids` (50) distinct ids, the first 50 are processed and an `info` `batch_limit_applied` is added.
56. `ConfigLocationSource` reads `locations.list` (default `[]`; `BARKER_LOCATIONS_JSON`). An entry missing `id` or `name`, an amenity without a `description`, or hours without a timezone is dropped with a warning that names its index. Discovery never breaks.

### MCP

57. `BarkerServer` extends Keystone's `Mcp\Server`. Its flat tools are named exactly `search_catalog`, `lookup_catalog`, `get_product`, `search_locations` and `lookup_locations`, in a fixed order, and a tool is listed only while its surface is enabled. The web transport is at `mcp.web.route` (`ucp/mcp`) with `mcp.web.middleware` (default `['barker.http:mcp', 'barker.mcp-status', 'barker.identity', 'barker.throttle']`); the local transport is off by default. `instructions` are translatable.
58. Each tool's `inputSchema` is `{type:object, required:[meta, catalog|location], properties:{meta:{…ucp-agent…}, catalog|location: <UCP request $def>}}`, built from the vendored schemas with refs resolved, and `outputSchema` is the UCP response `$def`. A test compares them to the OpenRPC method params and result.
59. **`CallUcpTool`** replaces `tools/call` on `BarkerServer`. It negotiates from `meta`, validates `catalog`/`location` against the operation's Data rules (failure: -32602 with per-field `data.messages`), and runs the same action as REST.
    - Results carry the REST body as `structuredContent` and as `content[0].text`.
    - Business outcomes (`not_found`, `capabilities_incompatible`, unpriced items) are results.
    - Protocol failures are JSON-RPC errors with the codes of protocol-notes.md, and `barker.mcp-status` sets the matching HTTP status.
60. A parity test runs every catalog and location dataset on `rest` and `mcp`, and only framing may differ.

### Contracts and adapters

61. Contracts and their default bindings (`bindIf`/`singletonIf`/`scopedIf`):

    | Contract | Default |
    |---|---|
    | `Catalog\Contracts\CatalogSource` | `ShowroomCatalogSource` when `showroom.enabled`, else `NullCatalogSource` |
    | `Catalog\Contracts\CatalogVisibility` | `AllowAllVisibility` |
    | `Catalog\Contracts\PriceProvider` | `pricing.provider`: `null` (default, `NullPriceProvider`), `polycart` (needs `polycart.enabled`) or a class name |
    | `Catalog\Contracts\AvailabilityProvider` | `NullAvailabilityProvider` |
    | `Catalog\Contracts\OptionSource` | `NullOptionSource` |
    | `Location\Contracts\LocationSource` | `ConfigLocationSource` |
    | `Identity\Contracts\BuyerResolver` | `RosterBuyerResolver` when `roster.enabled`, else `NullBuyerResolver` |
    | `Identity\Contracts\IdentityResolver` | `GuardianIdentityResolver` when `guardian.enabled`, else `GuardIdentityResolver` |
    | `Identity\Contracts\AgentBinding` | `ConfigAgentBinding` |
    | `Agent\Contracts\ProfileFetcher` | `SafeProfileFetcher` |
    | `Agent\Contracts\HostResolver` | `DnsHostResolver` |
    | `Agent\Contracts\PlatformRegistry` | `ConfigPlatformRegistry` |
    | `Signing\Contracts\KeyStore` | `ConfigKeyStore` |
    | `Signing\Contracts\Signer`, `Verifier` | `HttpMessageSigner`, `HttpMessageVerifier` |

    The host's own binding wins. An unknown selector value throws when resolved, naming the key.
62. **`ShowroomCatalogSource`:**
    - `search()` uses Showroom's `SearchEngine` with `ProductQuery(search, category, enabled: true, published: showroom.published_only, page, perPage)`.
    - Configured attribute codes (`showroom.attributes.{title,description,price,compare_at_price}`) map products to `CatalogItem`s. Child products under a product model become `CatalogVariant`s, with options taken from the family-variant axes.
    - `resolve()` matches the product or variant id, then the identifier (SKU, case-insensitive) as `exact`. External ids under `showroom.external_source` match as `alias`.
    - It is tested in Testbench against Showroom's migrations.
63. **`PolycartPriceProvider`** prices each variant's `purchasable` through Polycart's `PriceResolver` with an unsaved cart of `polycart.cart_type`. A `null` result means no price, and a throwable becomes `PricingUnavailableException`.
64. **`RosterBuyerResolver`** returns `Buyer(accountId: link.external_id, account: organization, user)` from `currentOrganization()` and its link for `roster.source`, or `null`.
65. **Arch rules:**
    - sibling namespaces (`Showroom`, `Polycart`, `Roster`, `Guardian`) are used only under `Integrations\{Sibling}`, except that `Identity` may use `Integrations\Guardian` only through its provider bindings;
    - `Domains\*` never imports `Integrations\*`;
    - no `D365` or `Erp` string appears under `src/`, `config/` or `lang/`;
    - actions are `final`, extend Keystone `Action` and take Data.

### Conformance, docs and gate

66. A `UcpSchema` test helper validates JSON against the vendored schemas through opis/json-schema, mapping `https://ucp.dev/schemas/` to the fixtures. Every response in the HTTP and MCP feature suites is validated: the profile, search, lookup and product, both locations operations, and the envelope.
67. A test asserts that each Barker REST route matches the vendored `rest.openapi.json` (shopping or common) in method, path and `operationId`, and that `UCP-Agent` and `Request-Id` are required there.
68. The README has these sections: Protocol and version, Install, Discovery, Keys and rotation, Negotiation, Signatures, REST, MCP, Identity linking and personalisation, Pricing and money, Pagination, Locations, Extensions and namespace, Contracts and adapters, Rate limits and errors, Conformance, Known gaps, Roadmap, CORS (`Barker::corsPaths()`), Configuration, Testing and Changelog.
    - **Known gaps:** the D-B5 MCP workarounds, D-B9 binding, the D-B13 official suite, and A2A/embedded/Web Bot Auth not served.
    - **Roadmap:** the planned P2 and P3 ACs.
    - It includes a worked example that binds a `PriceProvider`, an `AvailabilityProvider` and a `ProductExtension`.
69. `resources/boost/skills/barker-development/SKILL.md` covers binding the contracts, fail-closed pricing, the namespace, negotiation errors and conformance testing. `CHANGELOG.md` has "Unreleased (v0.1.0)".
70. `composer test` passes: PHPStan level 7, Pint, 100 % type coverage and Pest.

## Planned acceptance criteria (not built in v0.1)

Phase 2 (v0.2.0) and phase 3 (v0.3.0) are the draft's `P2-1` to `P2-10` and `P3-1` to `P3-8`, verbatim. See `<host-app>/docs/agent/product/parity/new-packages/ucp/spec.md`, "Planned acceptance criteria". Each gets its own spec, re-checked against the then-current UCP release. Its dependencies are Polycart idempotent conversion and totals, Polycart or Barker tax and shipping contracts (draft Q13), and Payments (draft Q12).

## Design

### Layout

```
src/
  BarkerServiceProvider.php   Barker.php (corsPaths, scopes, protectedResources)   Protocol.php
  Exceptions/  BarkerException (extends Keystone PackageException), ProtocolErrorException(code, status, rpcCode, retryAfter?, continueUrl?, path?),
               InvalidConfigurationException, InvalidMoneyException, InvalidStructuredFieldException, InvalidExtensionException,
               PricingUnavailableException, AvailabilityUnavailableException, CatalogUnavailableException, InvalidSigningKeyException
  Data/        Money, Message (error|warning|info factories), Messages (collector), Envelope (error body builder)
  Support/     StructuredFields, JsonPath (field key -> RFC 9535), Base64Url, IsoCurrencies, Ip (CIDR matching)
  Http/Middleware/  ProtocolHttp, McpStatus
  Mcp/         BarkerServer, Methods/CallUcpTool, Tools/UcpTool (base; toArray() schemas) + 5 tools, Support/ToolSchemas
  Domains/
    Discovery/  DiscoveryServiceProvider, Actions/BuildProfileAction, Http/Controllers/ProfileController
    Signing/    SigningServiceProvider, Contracts/{KeyStore,Signer,Verifier}, Data/{SigningKey,VerificationResult},
                Support/{ConfigKeyStore,Jwk,EcdsaSignature,ContentDigest,SignatureBase,HttpMessageSigner,HttpMessageVerifier},
                Console/{GenerateKeyCommand,CheckKeysCommand}
    Agent/      AgentServiceProvider, Contracts/{ProfileFetcher,HostResolver,PlatformRegistry}, Data/{PlatformProfile,Negotiated,AgentHeader},
                Support/{SafeProfileFetcher,DnsHostResolver,AddressPolicy,ProfileCache,DiscoveryBudget,ConfigPlatformRegistry,Operation},
                Actions/{ResolvePlatformAction,NegotiateCapabilitiesAction}, Http/Middleware/Negotiate, Jobs/ResolveProfileJob
    Identity/   IdentityServiceProvider, Contracts/{IdentityResolver,BuyerResolver,AgentBinding}, Data/{Identity,Buyer}, Enums/UcpScope,
                Http/Middleware/{ResolveIdentity,Throttle}, Support/{GuardIdentityResolver,NullBuyerResolver,ConfigAgentBinding,ScopePolicy,BearerChallenge}
    Catalog/    CatalogServiceProvider, Contracts/{CatalogSource,CatalogVisibility,PriceProvider,AvailabilityProvider,OptionSource,ProductExtension},
                Data/{CatalogItem,CatalogVariant,CatalogPage,ResolvedInput,ItemAvailability,LocationStock,QuantityPrice,ConfigurationQuestion,
                      ProductContext,ExtensionResult,SearchCatalogData,LookupCatalogData,GetProductData,SelectedOption,ProductOption,Media},
                Actions/{SearchCatalogAction,LookupCatalogAction,GetProductAction}, Support/{ProductPresenter,VariantSelector,Cursor,Pricer,
                CatalogFilters,Null*,AllowAllVisibility}, Extensions/{PricingExtension,QuantityPricingExtension,InventoryExtension,ConfigurationExtension},
                Http/Controllers/CatalogController
    Location/   LocationServiceProvider, Contracts/LocationSource, Data/{Location,SearchLocationsData,LookupLocationsData},
                Support/{ConfigLocationSource,OpeningHours,Haversine}, Actions/{SearchLocationsAction,LookupLocationsAction}, Http/Controllers/LocationController
  Integrations/
    Guardian/   GuardianIdentityResolver, GuardianRegistration
    Showroom/   ShowroomCatalogSource
    Polycart/   PolycartPriceProvider
    Roster/     RosterBuyerResolver
config/barker.php   lang/en/{messages,mcp}.php   routes/ (none; domain routes.php)   tests/Fixtures/ucp/2026-08-25/
```

### Request flow (REST)

1. `barker.http`: JSON, `Request-Id`, the envelope.
2. `barker.identity`: bearer to `Identity`, or 401.
3. `barker.throttle`.
4. `barker.negotiate:{operation}` (the route default carries the operation):
   1. parse `UCP-Agent`;
   2. check the registry;
   3. get the profile through the cache and fetcher;
   4. check the version;
   5. check the digest and signatures;
   6. check identity binding;
   7. intersect the capabilities;
   8. on `capabilities_incompatible`, answer 200 here;
   9. set the attributes.
5. Controller: `Data::from(body)` (400 on failure), then the action.
6. The action presents the payload, prepending `ucp`. Cache headers are set, and the signer runs when configured.

Over MCP, steps 1 to 3 are route middleware, and `CallUcpTool` performs step 4 from `meta` with the same `NegotiateCapabilitiesAction`. A signature on the MCP HTTP request is verified the same way.

### Contracts

They follow the draft's "Contracts (phase 1)" section. The differences:

- `IdentityResolver::resolve(Request, string $bearer): Identity` (throws `InvalidTokenException`), where `Identity{user, scopes, audience, clientId, issuer}`.
- `AgentBinding::allows(Identity, string $profileUri): bool`.
- `HostResolver::resolve(string $host): list<string>` (IP strings).
- `PriceProvider::prices(Buyer, list<CatalogVariant>): array<string, ?Money>` and `quantityPrices(Buyer, list<CatalogVariant>, int): array<string, ?QuantityPrice>`.

## Out of scope

- Cart, checkout, orders, payment handlers, fulfillment and idempotency (phases 2 and 3).
- A2A and embedded transports, and Web Bot Auth signatures.
- AP2, loyalty, discounts and split payments.
- `supported_versions`, and serving older protocol versions.
- The OAuth authorization server, which is Guardian's.
- CORS config.
- The official Python conformance job (D-B13).
- Host glue.

## Risks and open questions

- **Guardian 3.2.** Not merged or released. CI cannot install until it is (D-B7).
- **Guardian client profile URI** (draft Q6). Needed before `identity.binding.mode = strict` can be the default (D-B9).
- **laravel/mcp workarounds** (D-B5). They could break on a laravel/mcp minor release. Raise the gaps upstream.
- **Showroom attribute codes.** These are host-chosen, so the adapter is opt-in (D-B6).
- **Phase 2 dependencies.** Polycart idempotent conversion, tax and shipping (draft Q12, Q13).

## As built

- **Guardian release needed.** `composer.json` requires `refactor-circus/guardian ^3.2`, whose OAuth authorization and resource server exist only on Guardian's unmerged job branch `ring-master/2026-12-18-1305-oauth-authorization-and-resource-server`. Locally the gitignored `composer.local.paths.json` links that worktree as 3.2.0. CI cannot install until Guardian 3.2 is released; bump the lock then.
- **Official conformance (D-B13).** The in-package conformance suite (`tests/Conformance`) validates every v0.1 operation on REST and MCP against the vendored 2026-08-25 schemas, OpenAPI and OpenRPC documents. The official UCP Python conformance suite has not been run; v0.1.0 must not be tagged without it.
- **Runtime schemas.** The MCP tool schemas are built from a runtime copy of the release at `resources/ucp/2026-08-25/`, byte-identical to `tests/Fixtures/ucp/2026-08-25/` (asserted by a test).
- **MCP (D-B5).** `tools/call` is replaced by `CallUcpTool`; `barker.mcp-status` rewrites HTTP statuses and renders identity/throttle failures as JSON-RPC errors; laravel/mcp's `AddWwwAuthenticateHeader` is removed from the route; Keystone `McpHooks` are bypassed on `BarkerServer`.
- **AC 65 wording.** The integration rule is enforced as built: the Identity provider binds Guardian and Roster adapters, the Catalog provider binds Showroom and Polycart adapters; no other Domains code uses Integrations.
- **AC 68.** `Barker::corsPaths()` is an instance method on the container singleton (`app(Barker::class)->corsPaths()`).
- **Known gaps found during build** (in the README): search/lookup outputSchema does not admit the error envelope, so strict MCP clients may reject `capabilities_incompatible`; `barker.throttle` keys MCP calls by principal then IP rather than platform; Polycart quantity prices are unit prices; `BuyerResolver` runs twice per REST catalog request.
- **Main checkout.** The `main` branch of `../Barker` still has the scaffold-era composer.json (brick/math, ext-curl and ext-openssl changes are on this job branch and arrive with the merge).
- Per-group decisions are logged in `build.md`; all are decided during build, pending owner review.
