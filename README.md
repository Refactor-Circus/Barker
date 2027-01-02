<div align="center">
    <h1>Barker</h1>
</div>

<p align="center">
    <a href="https://packagist.org/packages/refactor-circus/barker"><img src="https://img.shields.io/packagist/v/refactor-circus/barker.svg?style=flat-square" alt="Packagist"></a>
    <a href="https://packagist.org/packages/refactor-circus/barker"><img src="https://img.shields.io/packagist/php-v/refactor-circus/barker.svg?style=flat-square" alt="PHP from Packagist"></a>
    <a href="https://packagist.org/packages/refactor-circus/barker"><img src="https://badge.laravel.cloud/badge/refactor-circus/barker?style=flat" alt="Laravel versions"></a>
    <a href="https://github.com/refactor-circus/barker/actions"><img alt="GitHub Workflow Status (main)" src="https://img.shields.io/github/actions/workflow/status/refactor-circus/barker/tests.yml?branch=main&label=Tests&style=flat-square"></a>
    <a href="https://packagist.org/packages/refactor-circus/barker"><img src="https://img.shields.io/packagist/dt/refactor-circus/barker.svg?style=flat-square" alt="Total Downloads"></a>
</p>

Barker serves the **business side** of the [Universal Commerce Protocol](https://ucp.dev) (UCP) from any Laravel shop, over REST and MCP. It covers discovery, version and capability negotiation, HTTP message signatures, identity linking, catalog search, lookup and product detail, and locations. Agents get a conformant surface that fails closed. The host binds its own catalog, prices and stock through contracts.

## Protocol and version

Barker v0.1 serves UCP **`2026-08-25`** and nothing older: `supported_versions` is omitted from the profile, and a platform on another version answers `version_unsupported`. The version lives in one constant, `RefactorCircus\Barker\Protocol::VERSION`; `Protocol::specUrl()`, `Protocol::schemaUrl()` and `Protocol::serviceSchemaUrl()` build the `https://ucp.dev/2026-08-25/...` URLs the profile advertises.

| Service | Capabilities served |
| --- | --- |
| `dev.ucp.shopping` | `dev.ucp.shopping.catalog.search`, `dev.ucp.shopping.catalog.lookup` |
| `dev.ucp.common` | `dev.ucp.common.location.search`, `dev.ucp.common.location.lookup`, `dev.ucp.common.identity_linking` |

Cart, checkout, orders and payment handlers are not served (see [Roadmap](#roadmap)); `payment_handlers` is always `{}`. The published schemas and service documents of the release ship with the package under `resources/ucp/2026-08-25/` (Apache 2.0, with their `LICENSE` and `NOTICE`).

## Install

```bash
composer require refactor-circus/barker

php artisan vendor:publish --tag="barker-config"
php artisan vendor:publish --tag="barker-lang"     # optional: agent-facing messages
```

The `barker` tag publishes both. Barker needs PHP 8.5 with ext-openssl and ext-curl; ext-sodium adds Ed25519 keys. It requires `refactor-circus/keystone` `^4.0`, `refactor-circus/guardian` `^4.0`, `refactor-circus/showroom` `^4.0`, `refactor-circus/polycart` `^4.0`, `refactor-circus/roster` `^4.0`, `laravel/mcp` and `laravel/passport`. Only Guardian is switched on by default; the other integrations stay off until configured (see [Contracts and adapters](#contracts-and-adapters)).

Then:

1. Set `APP_URL` to the shop's public `https` origin. The endpoints in the profile are built from it, and boot fails in production when a REST or MCP endpoint is not `https`.
2. Generate a signing key (see [Keys and rotation](#keys-and-rotation)).
3. Bind a `CatalogSource` (or enable the Showroom adapter) and, for account prices, a `PriceProvider` and a `BuyerResolver`.
4. Open `Barker::corsPaths()` in your CORS config (see [CORS](#cors)).

## Discovery

`GET /.well-known/ucp` (route `barker.profile`) serves the business profile at the host root, whatever `barker.routes.prefix` is, while `barker.discovery.enabled` is on. It answers with `Cache-Control: public, max-age={discovery.max_age}` (default 300; boot fails under 60), a strong `ETag`, `Vary: Accept-Encoding`, and `304` to a matching `If-None-Match`. It never redirects.

The body is `{ucp: {version, services, capabilities, payment_handlers: {}}, keys: [...]}` and validates as `profile.json#/$defs/business_schema`:

- `services["dev.ucp.shopping"]` has one entry per enabled transport: `rest` at `url(routes.prefix)` and `mcp` at `url(mcp.web.route)`, each with `version`, `spec` and `schema` (the release's `rest.openapi.json` or `mcp.openrpc.json`). `services["dev.ucp.common"]` has the same pair while locations are served. No endpoint has a trailing slash.
- `capabilities` lists the catalog capabilities while `catalog.enabled` is on, the location capabilities while `locations.enabled` is on **and** the `LocationSource` has at least one location, and `dev.ucp.common.identity_linking` while `identity_linking.enabled` is on, with `config.scopes` (always present, `{}` by default) and `config.providers` when configured.
- `keys` is the JWK Set of the business's signing keys, active first (see below).

## Keys and rotation

Keys are configured under `barker.signing.keys`, one entry per key: `{pem?|path?, status: active|retiring, created_at?}`, `pem` winning over `path`. EC P-256 keys publish as `{kid, kty:"EC", crv:"P-256", x, y, use:"sig", alg:"ES256"}`; Ed25519 keys as `{kid, kty:"OKP", crv:"Ed25519", x, use:"sig", alg:"EdDSA"}`, only when ext-sodium is loaded. `kid` is the RFC 7638 thumbprint. Private material never appears in the profile. An unreadable key or one of an unsupported type is skipped with a `Log::warning` naming its index, never its material. Boot fails when more than one key is `active`.

```bash
php artisan barker:keys:generate              # EC P-256 (ES256)
php artisan barker:keys:generate --type=ed25519
php artisan barker:keys:check
```

`barker:keys:generate` prints a new private key PEM, its `kid` and a config snippet; it writes no file. Store the PEM as a secret, for example in `BARKER_SIGNING_KEY` (or a file path in `BARKER_SIGNING_KEY_PATH`), with `BARKER_SIGNING_KEY_CREATED_AT`. `barker:keys:check` exits 1 with a warning when the active key's `created_at` is older than `barker.signing.rotation_days` (90), and 0 otherwise.

**Rotation:**

1. Add the new key as `active` and mark the old one `retiring`. Both are published.
2. Barker now signs with the new key.
3. Keep the old key published for at least `max(7 days, discovery.max_age + agent.max_ttl)`, so every cached profile has seen the new key.
4. Remove the old key.

On compromise, remove the key at once.

## Negotiation

Every REST protocol request needs `UCP-Agent`, an RFC 8941 Dictionary whose `profile` member is a String holding an absolute `https` URL (no userinfo or fragment, at most 2,048 characters):

```http
UCP-Agent: profile="https://agent.example/.well-known/ucp"
Request-Id: 6f1c2b3e-0b1a-4c55-9e4e-2f7f0a8d9c11
```

Over MCP the profile is `params.arguments.meta["ucp-agent"].profile`. With `barker.agent.required` off, a request without one continues as an unnegotiated caller.

The `barker.negotiate` middleware then:

1. checks the platform registry: `barker.agent.trust` is `allow_all` (default) or `allowlist`, and `barker.agent.trusted_profiles` lists pre-approved profiles, which skip the discovery budget;
2. fetches the platform profile through `SafeProfileFetcher`: every resolved address must be outside the RFC 6890 special-purpose ranges, the connection is pinned to that address, with no redirects, no proxy, a 2 s connect and 3 s total timeout, and the body bounded by `agent.max_profile_bytes`;
3. caches the profile for `clamp(max-age, 60, agent.max_ttl)` seconds in an LRU of `agent.cache_size` entries. Uncached fetches share a budget of `agent.discovery_per_minute`; past it, or for a URL in failure backoff, the answer is 503 `discovery_throttled` with `Retry-After`. With `agent.async_discovery` on, an uncached profile answers 503 `discovery_pending` with `Retry-After: 2` while `ResolveProfileJob` fetches it;
4. checks the version, then the digest and signatures (see [Signatures](#signatures)), then the identity binding;
5. intersects the capabilities by exact version, keeping the highest common one and pruning extensions whose parents did not survive.

A negotiated request carries the request attributes `barker.platform` (`PlatformProfile`) and `barker.negotiated` (`Negotiated`), and writes one `barker.request` log line (`request_id`, `profile_host`, `operation`, `outcome`; never query text or coordinates).

When the operation's capability is not in the intersection, the answer is **HTTP 200** (an MCP result) with `ucp.status: "error"`, `ucp.capabilities: {}`, an `unrecoverable` `capabilities_incompatible` message and `continue_url` (from `barker.continue_urls.catalog`, else `app.url`).

| Code | REST | MCP |
| --- | --- | --- |
| `invalid_profile_url` | 400 | -32001 |
| `profile_unreachable` | 424 | -32001 |
| `profile_malformed` | 422 | -32001 |
| `version_unsupported` | 422 | -32001 |
| `profile_not_trusted` | 403 | -32000 |
| `discovery_throttled`, `discovery_pending` | 503 | -32000 |
| `capabilities_incompatible` | 200 | result |

**Identity binding.** When a bearer token was accepted and no signature was verified, `AgentBinding` checks the token's client against the profile, per `barker.identity.binding.mode`:

- `registered` (default): a client listed in `barker.identity.binding.clients` (`client_id => list of profile URIs or hosts`) must match, or the answer is 403 `profile_not_trusted`. An unlisted client is allowed and logged as `binding_unverified`;
- `strict`: unlisted clients are refused too;
- `off`: no check.

## Signatures

Barker implements RFC 9421 HTTP Message Signatures and RFC 9530 `Content-Digest` itself, tested against the RFC vectors.

**Inbound.** A request with a body and `Content-Digest` has its `sha-256` digest checked: a mismatch answers `digest_mismatch`. `barker.signatures.inbound` is `off`, `optional` (default) or `required`. When `Signature` and `Signature-Input` are present, each signature is verified against the signature-capable `keys` of the `UCP-Agent` profile:

- the algorithm comes from the JWK: ES256 always, EdDSA when ext-sodium is loaded; ECDSA signatures are raw `r||s`;
- a signature must cover `@method`, `@authority` and `@path`, plus `@query` when there is a query, `ucp-agent`, `signature-agent` and `idempotency-key` when those headers are present, and `content-digest` and `content-type` when there is a body; otherwise it is skipped;
- signatures with a `tag` (including `web-bot-auth`) are skipped;
- an `expires` in the past, or a `created` more than `signatures.max_skew` (300 s) in the future, fails the signature;
- an unknown `keyid` forces one profile refetch, at most once per 60 s per origin.

The request passes when one signature verifies, and sets `barker.signature_verified`, which satisfies identity binding. Otherwise the first failure answers:

| Code | REST | MCP |
| --- | --- | --- |
| `signature_missing` (under `required`) | 401 | -32000 |
| `signature_invalid` | 401 | -32000 |
| `key_not_found` | 401 | -32000 |
| `digest_mismatch` | 400 | -32600 |
| `algorithm_unsupported` | 400 | -32600 |

**Responses.** List operations in `barker.signatures.responses` (e.g. `['search_catalog']`) to have their responses signed with the active key: `Signer::signResponse()` adds `Content-Digest`, `Signature-Input` (`("@status" "content-digest" "content-type");created;keyid`) and `Signature`.

## REST

While `barker.routes.enabled` and `barker.catalog.enabled` (or `barker.locations.enabled`) are on, these routes are registered under `barker.routes.prefix` (`ucp`) with `barker.routes.middleware`:

| Method | Path | Name | Operation |
| --- | --- | --- | --- |
| GET | `/.well-known/ucp` | `barker.profile` | discovery |
| POST | `{prefix}/catalog/search` | `barker.catalog.search` | `search_catalog` |
| POST | `{prefix}/catalog/lookup` | `barker.catalog.lookup` | `lookup_catalog` |
| POST | `{prefix}/catalog/product` | `barker.catalog.product` | `get_product` |
| POST | `{prefix}/locations/search` | `barker.locations.search` | `search_locations` |
| POST | `{prefix}/locations/lookup` | `barker.locations.lookup` | `lookup_locations` |

The default middleware is `['barker.http', 'barker.identity', 'barker.throttle', 'barker.negotiate']`. **These routes are public by design**: UCP catalog and location reads need no account. Do not add `auth:api`; keep all four middleware.

- `barker.http` forces JSON, requires `Request-Id` (400 `invalid_request` at `$.headers['Request-Id']` while `barker.http.require_request_id` is on) and echoes it, answers 415 to a body that is not `application/json`, and turns every exception into the UCP error envelope. No exception message, trace or class name reaches a body.
- `barker.identity` validates a bearer token when one is sent (see [Identity linking and personalisation](#identity-linking-and-personalisation)).
- `barker.throttle` rate limits (see [Rate limits and errors](#rate-limits-and-errors)).
- `barker.negotiate` negotiates (see [Negotiation](#negotiation)).

Every successful response carries `ucp: {version, capabilities: {<operation capability>: [{version}]}}`. Catalog responses add `Cache-Control: private, no-store` for a linked buyer and `private, no-cache` otherwise, with `Vary: Authorization, UCP-Agent`.

```bash
curl -X POST https://shop.example.com/ucp/catalog/search \
  -H 'Content-Type: application/json' \
  -H 'UCP-Agent: profile="https://agent.example/.well-known/ucp"' \
  -H 'Request-Id: 6f1c2b3e-0b1a-4c55-9e4e-2f7f0a8d9c11' \
  -d '{"query": "deadbolt", "pagination": {"limit": 10}}'
```

**Search** takes `query` (at most 1,024 characters), `filters.categories[]`, `filters.price.{min,max}`, `pagination.{cursor,limit}`, `context`, `signals` and `attribution`; unknown fields are ignored, and a request with neither a query nor a filter answers 400. **Lookup** takes 1 to `barker.limits.lookup_ids` (10) `ids`, matched as product id, variant id or SKU; more answers 400 `request_too_large` before any dependency is called. Each variant carries `inputs[{id, match}]` (`exact`, `featured` or `alias`), and each unknown id adds an `info` `not_found` message. **Product** (`get_product`) takes `id`, `selected[]`, `preferences[]`, `filters` and `context`, relaxes the selection from the end of `preferences` until a variant matches, and reports `available` and `exists` on every option value. An unknown or hidden id answers 200 with an `unrecoverable` `not_found` error.

Items that `CatalogVisibility::visible()` refuses are dropped silently, in every operation.

## MCP

The UCP MCP binding is served over Streamable HTTP at `barker.mcp.web.route` (`ucp/mcp`), a route Barker registers itself (named `barker.mcp`), with `barker.mcp.web.middleware`, default `['barker.http:mcp', 'barker.identity', 'barker.throttle']`. Like the REST routes it is public by design. `GET` and `DELETE` on the route answer `405` with `Allow: POST`: there is no server-initiated stream and no session. There is no stdio transport. A request with a browser `Origin` other than `app.url`'s, a loopback host or one listed in `barker.mcp.web.allowed_origins` (`*` allows any) answers 403 (DNS-rebinding guard); requests without `Origin` always pass.

The tools are named as the protocol names them, in this order, each listed only while its surface is enabled: `search_catalog`, `lookup_catalog`, `get_product`, `search_locations`, `lookup_locations`. Their arguments are the OpenRPC `params`:

```json
{
  "name": "search_catalog",
  "arguments": {
    "meta": {"ucp-agent": {"profile": "https://agent.example/.well-known/ucp"}},
    "catalog": {"query": "deadbolt"}
  }
}
```

Location tools take `location` instead of `catalog`. Each tool's `inputSchema` is the OpenRPC `params` and its `outputSchema` the OpenRPC `result`, built from the bundled release documents with every `$ref` resolved. Where the release's result does not admit the UCP error envelope (`search_catalog`, `lookup_catalog`, `search_locations`, `lookup_locations`), the `outputSchema` is `anyOf` the result and `error_response`, so a client validating `structuredContent` accepts a `capabilities_incompatible` or `not_found` result.

A `tools/call` negotiates from `meta`, validates the input with the same Data rules as REST, and runs the same action:

- a result carries the REST body as `structuredContent` and as `content[0].text`;
- business outcomes (`not_found`, `capabilities_incompatible`, unpriced items) are results;
- protocol failures are JSON-RPC errors whose `error.data` is `{code, content, continue_url?, retry_after?}`, answered with the matching HTTP status (400, 401, 403, 422, 424, 429, 503) and headers (`WWW-Authenticate`, `Retry-After`). Invalid arguments are -32602 with one `data.messages` entry per field, at the same RFC 9535 paths as REST. Failures of `barker.identity` and `barker.throttle` are the same JSON-RPC errors, with the request's id.

Every answer echoes `Request-Id`. A `tools/call` of an operation listed in `barker.signatures.responses` is signed like its REST answer (`Content-Digest`, `Signature-Input`, `Signature`).

### Auditing

[Keen](https://github.com/Refactor-Circus/Keen), which Guardian installs, records each agent platform profile Barker fetches from its own address: `platform.fetched`, with the address (without its query string) and the protocol version. With `keen.failures` on, a fetch that failed is recorded too. The cache and the discovery budget keep these rare. Everything else Barker does only reads, and Keen leaves reads out. Set `BARKER_AUDIT_ENABLED=false`, or turn off the `barker.keen` flag, to stop.

Read the entries through Keen's own API. Barker serves no history itself, on either transport: no `history` route under its prefix and no `list-barker-history-tool` on its MCP server, whatever `barker.keen.history.routes` or `barker.keen.history.mcp` say. Its REST and MCP endpoints are a public UCP surface for outside agents and platforms, and the tool list is the protocol's own. Guardian, Polycart, Roster and Showroom serve their own history on their own APIs, behind their own `{package}.keen.history.*` flags.

### MCP edge

laravel/mcp is a dependency Barker does not control, so the UCP endpoint uses only its stable public contracts:

| laravel/mcp | Barker |
| --- | --- |
| subclassing `Laravel\Mcp\Server` | `Mcp\Adapter\BarkerServer`, which extends it directly (never Keystone's `Mcp\Server`, so Keystone `McpHooks` never add tools or instructions to the protocol surface) |
| `Server::addMethod()` and `Server\Contracts\Method` | `tools/list` is `ListUcpTools` (the UCP tools' definitions), `tools/call` is `CallUcpTool`; `initialize`, `server/discover` and `ping` stay laravel/mcp's |
| `Server\Contracts\Transport` | `UcpHttpTransport`: one HTTP request, the UCP status and headers, `Request-Id`, response signing; 202 for a notification |
| `JsonRpcRequest`, `JsonRpcResponse`, `JsonRpcException`, `ServerContext` | the methods' input and output |

Barker registers the route with the Laravel router (not `Mcp::web()`), so none of laravel/mcp's route middleware attaches, and the package's Keystone definition names no MCP server. The UCP operations (`Mcp\Tools\*`) are plain Barker classes over the same actions as REST. Every `Laravel\Mcp` import lives in `src/Mcp/Adapter/`, which an architecture test enforces.

`tests/Feature/Mcp/LaravelMcpCanaryTest.php` pins exactly the laravel/mcp behaviour relied on: `addMethod()` replacing a built-in method, the `Transport` and `Method` signatures, `JsonRpcException` serialisation, `initialize` and `server/discover` answered with Barker's name, version and instructions, and no reply to a notification. A laravel/mcp release that changes one fails there first; the wire-level tests in `tests/Feature/Mcp` and `tests/Conformance` stay the safety net.

## Identity linking and personalisation

Identity linking is OAuth through [refactor-circus/guardian](https://github.com/Refactor-Circus/Guardian), which runs the authorization server. Barker serves two scopes, `UcpScope::CatalogSearch` (`dev.ucp.shopping.catalog.search:read`) and `UcpScope::CatalogLookup` (`dev.ucp.shopping.catalog.lookup:read`).

While `barker.guardian.enabled` is on (default), Barker registers its scopes through `Guardian::oauthScopes()` and two protected resources (RFC 9728) through `Guardian::protectResource()`: `barker-rest` (the REST endpoint) and `barker-mcp` (the MCP endpoint). A host without Guardian reads the same lists from `Barker::scopes()` and `Barker::protectedResources()` and registers them with its own authorization server.

`barker.identity` treats a request without a bearer token as public. With one, the `IdentityResolver` validates it:

- `GuardianIdentityResolver` (Guardian on) checks signature, expiry and revocation through Guardian's `AccessTokenVerifier`, the issuer, and, while `barker.identity.audience.enforce` is on (default), that the audience names the resource. The user comes from `sub` through `barker.identity.user_provider` (default: the `api` guard's provider).
- `GuardIdentityResolver` (Guardian off) tries `barker.identity.guards` (default `['api']`) and reads scopes from `tokenCan`.

An invalid token answers 401 `identity_required` with `WWW-Authenticate: Bearer realm="{issuer}", error="invalid_token", resource_metadata="..."`.

**Gating.** A scope listed in `barker.identity_linking.scopes` (also advertised as `config.scopes`) gates its operations: without a valid user token the answer is 401 `identity_required` (no `error` in the challenge when no token was sent); with a token missing the scope it is 403 `insufficient_scope` with `error="insufficient_scope", scope="..."`. Nothing is gated by default: linking upgrades prices, it does not gate.

**A linked buyer** is a request whose token is valid, passes `barker.identity.personalization.scopes` (`any_ucp`, the default: any UCP scope; `operation`: the operation's own scope; `none`: any valid token), and for whose user `BuyerResolver::resolve($user)` returns a `Buyer`. A linked buyer gets account prices and availability. A public caller gets public prices and, while identity linking is advertised and `barker.identity.optional_message` is on, one `info` `identity_optional` message.

## Pricing and money

Amounts are integer minor units. `RefactorCircus\Barker\Data\Money` is a `final readonly` value with `int $amount` and `string $currency`, built by `Money::fromMinor(int, string)` or `Money::fromDecimal(string|int, string, int $quantity = 1)`, which rounds HALF_UP once and rejects floats. An unknown currency, a negative amount, an amount over 2^53 − 1 or a quantity under 1 throws `InvalidMoneyException`.

- **Public caller:** `price` is the variant's `CatalogVariant::$price` and `list_price` its `$compareAtPrice`. With `barker.extensions.pricing.enabled`, `metadata["{ns}.pricing"]` says `basis: "public"`, `source`, `observed_at` and `requires_revalidation: true`. With `barker.catalog.public_price_disclosure.enabled`, each priced variant gets a disclosure warning and the response a policy.
- **Linked buyer:** prices come from one batched `PriceProvider::prices($buyer, $variants)` call per page, with `basis: "account"`; `list_price` is the public price when that is higher. Availability comes from one `AvailabilityProvider::availability($buyer, $variants)` call.

**Pricing fails closed:**

- An item with no price for this caller (null, or 0 without `CatalogVariant::$isFree`) is not presented. It goes to `actions["{ns}.resolve_pricing"]` as `{id, config: {product_id, reason: "public_price_unavailable" | "account_price_unavailable"}}`, with a `warning` `pricing_unavailable`. For `get_product`, an unpriced product answers 200 with a `pricing_unavailable` error and `continue_url`.
- A `PricingUnavailableException`, or any throwable from `PriceProvider::prices()`, answers **503 `pricing_unavailable`** with `Retry-After: {barker.errors.retry_after}` (30); over MCP, -32000 with `data.retry_after`. Barker never falls back to public prices.
- An availability failure answers 503 `availability_unavailable`, and a `CatalogSource` failure 503 `catalog_unavailable`.

Price filters compare the presented price in `context.currency`; without it they assume `barker.currency` and add `info` `filter_currency_assumed`. A currency outside `barker.currencies` is ignored with a `warning` `filter_ignored`. Barker never converts currencies.

## Pagination

Search pages are `{has_next_page, cursor}`, with `cursor` present only when there is a next page. The default page size is `barker.search.default_limit` (10), capped at `barker.limits.page_size_max` (50).

The catalog cursor is opaque base64url of `{v:1, fp, page, offset, sig}`: `fp` fingerprints the query, filters, limit and `context.currency`, and `sig` is an HMAC-SHA256 with the app key. A tampered cursor, one from another query, or a page or offset out of range answers 400 `invalid_cursor`. No cursor is issued past `barker.search.max_page` (100).

Because hidden and unpriced items are dropped, search **reads ahead**: it keeps reading `CatalogSource::search()` pages until a page is full, a source page is short, `barker.search.read_ahead.max_pages` (10) pages were read or `max_seconds` (5) passed. The cursor names the first unused source row. Switch it off with `barker.search.read_ahead.enabled`.

Location search uses its own signed offset cursor. Lookups are not paginated.

## Locations

While `barker.locations.enabled` is on, `search_locations` and `lookup_locations` serve the `LocationSource`, by default `ConfigLocationSource`, which reads `barker.locations.list` (`BARKER_LOCATIONS_JSON`) in the UCP location shape. An entry missing `id` or `name`, an amenity without `description`, or hours without `timezone` is dropped with a warning naming its index; discovery never breaks. The capabilities are advertised only while there is at least one location.

- **Search** takes `query` (matched case-insensitively against `id`, `name`, `address_locality` and `address_region`), `distance{center, max}` (haversine, inclusive, at most `barker.limits.location_radius_m`), `serves` (exactly one of `point` or `address`), `filters{amenities, hours.open_at, items}` and `pagination`. `hours.open_at` is evaluated in each location's timezone, with overnight ranges, `exception_hours` and closures; unknown hours never match. `items` and `serves` go to `LocationSource::canProvide()` and `serves()`, which `ConfigLocationSource` answers `false`.
- **Lookup** takes `ids` and the same criteria, and returns results in source order with `inputs: [{id}]`. Unknown ids get an `info` `not_found`. Past `barker.limits.location_ids` (50) distinct ids, the first 50 are processed and an `info` `batch_limit_applied` is added.

## Extensions and namespace

Barker writes its vendor data under a reverse-domain namespace, `{ns}` = `barker.extensions.namespace`. When unset it is derived from `app.url`'s host: `https://shop.example.com` gives `com.example.shop`. Boot fails when it is not reverse-domain shaped while the catalog is on. `app(Barker::class)->extensionNamespace()` returns it.

| Extension | Flag (`barker.extensions.*`) | Adds |
| --- | --- | --- |
| Pricing | `pricing.enabled` (on) | `metadata["{ns}.pricing"]` per variant: `basis`, `source`, `observed_at`, `source_updated_at?`, `requires_revalidation` |
| Quantity pricing | `quantity_pricing.enabled` | For linked buyers, `context["{ns}.quantities"]` (1 to 3 integers, 1 to 10,000) prices each quantity through `PriceProvider::quantityPrices()`, as `metadata["{ns}.quantity_pricing"]`. An unlinked caller gets `info` `{ns}.quantity_pricing_requires_account` |
| Inventory | `inventory.enabled` | For linked buyers, stock per location as `metadata["{ns}.inventory"]` |
| Configuration | `configuration.enabled` | For items with `requiresConfiguration`, `metadata["{ns}.configuration"]` from `OptionSource::questionsFor()` and `info` `{ns}.configuration_review` |

Your own extensions implement `ProductExtension` and are tagged `barker.product_extension` (`ProductExtension::TAG`). Each may add `metadata` keys equal to `{ns}` or under `{ns}.`, on the product or its variants, plus messages and policies. A key outside the namespace throws `InvalidExtensionException`; that, or any other throwable, is reported and the extension's block is left out without failing the request. See the worked example below.

## Contracts and adapters

Every seam is a contract with a default bound through `bindIf`, `singletonIf` or `scopedIf`, so the host's own binding wins:

| Contract (`RefactorCircus\Barker\Domains\...`) | Default |
| --- | --- |
| `Catalog\Contracts\CatalogSource` | `ShowroomCatalogSource` while `barker.showroom.enabled`, else `NullCatalogSource` |
| `Catalog\Contracts\CatalogVisibility` | `AllowAllVisibility` |
| `Catalog\Contracts\PriceProvider` | per `barker.pricing.provider`: `null` (`NullPriceProvider`), `polycart` (needs `barker.polycart.enabled`) or a class name |
| `Catalog\Contracts\AvailabilityProvider` | `NullAvailabilityProvider` |
| `Catalog\Contracts\OptionSource` | `NullOptionSource` |
| `Location\Contracts\LocationSource` | `ConfigLocationSource` |
| `Identity\Contracts\BuyerResolver` | `RosterBuyerResolver` while `barker.roster.enabled`, else `NullBuyerResolver` |
| `Identity\Contracts\IdentityResolver` | `GuardianIdentityResolver` while `barker.guardian.enabled`, else `GuardIdentityResolver` |
| `Identity\Contracts\AgentBinding` | `ConfigAgentBinding` |
| `Agent\Contracts\ProfileFetcher` | `SafeProfileFetcher` |
| `Agent\Contracts\HostResolver` | `DnsHostResolver` |
| `Agent\Contracts\PlatformRegistry` | `ConfigPlatformRegistry` |
| `Signing\Contracts\KeyStore` | `ConfigKeyStore` |
| `Signing\Contracts\Signer`, `Signing\Contracts\Verifier` | `HttpMessageSigner`, `HttpMessageVerifier` |

An unknown selector value throws `InvalidConfigurationException` naming the key when the contract is resolved.

**Adapters** (`RefactorCircus\Barker\Integrations\*`), each behind a strict flag that is off by default except Guardian, and each failing at boot when enabled without its settings:

- **Showroom** (`barker.showroom.*`): `ShowroomCatalogSource` searches Showroom's `SearchEngine` and maps products through the attribute codes in `barker.showroom.attributes` (`title` and `price` are required). Child products under a product model become variants, with options from the family-variant axes. Lookup matches product id, product model id, SKU (case-insensitive) and, with `external_source`, external ids as aliases.
- **Polycart** (`barker.polycart.*`, then `barker.pricing.provider = polycart`): `PolycartPriceProvider` prices each variant's `purchasable` through Polycart with an unsaved cart of `barker.polycart.cart_type`. A throwable becomes `PricingUnavailableException`.
- **Roster** (`barker.roster.*`): `RosterBuyerResolver` returns a `Buyer` for the user's current organization, whose link for `barker.roster.source` gives the account id.
- **Guardian** (`barker.guardian.enabled`): scopes, protected resources and token validation (see above).

### Worked example

A host with its own price book and stock service binds them, and adds a lead-time extension:

```php
namespace App\Ucp;

use App\Pricing\PriceBook;
use RefactorCircus\Barker\Data\Money;
use RefactorCircus\Barker\Domains\Catalog\Contracts\PriceProvider;
use RefactorCircus\Barker\Domains\Catalog\Data\CatalogVariant;
use RefactorCircus\Barker\Domains\Catalog\Data\QuantityPrice;
use RefactorCircus\Barker\Domains\Identity\Data\Buyer;
use RefactorCircus\Barker\Exceptions\PricingUnavailableException;
use Throwable;

final class AccountPriceProvider implements PriceProvider
{
    public function __construct(private PriceBook $book) {}

    /**
     * @param  list<CatalogVariant>  $variants
     * @return array<string, Money|null>
     */
    public function prices(Buyer $buyer, array $variants): array
    {
        return $this->unitPrices($buyer, $variants, 1);
    }

    /**
     * @param  list<CatalogVariant>  $variants
     * @return array<string, QuantityPrice|null>
     */
    public function quantityPrices(Buyer $buyer, array $variants, int $quantity): array
    {
        return array_map(
            fn (?Money $unit): ?QuantityPrice => $unit === null ? null : new QuantityPrice($quantity, $unit),
            $this->unitPrices($buyer, $variants, $quantity),
        );
    }

    /**
     * @param  list<CatalogVariant>  $variants
     * @return array<string, Money|null>
     */
    private function unitPrices(Buyer $buyer, array $variants, int $quantity): array
    {
        try {
            // sku => unit price in minor units, or null when the account has no price
            $cents = $this->book->unitPrices($buyer->accountId, array_map(fn (CatalogVariant $variant): string => $variant->sku ?? $variant->id, $variants), $quantity);
        } catch (Throwable $exception) {
            throw new PricingUnavailableException('The price book is unavailable.', 0, $exception);
        }

        $prices = [];

        foreach ($variants as $variant) {
            $amount = $cents[$variant->sku ?? $variant->id] ?? null;
            $prices[$variant->id] = $amount === null ? null : Money::fromMinor($amount, 'USD');
        }

        return $prices;
    }
}
```

```php
namespace App\Ucp;

use App\Inventory\StockLevels;
use RefactorCircus\Barker\Domains\Catalog\Contracts\AvailabilityProvider;
use RefactorCircus\Barker\Domains\Catalog\Data\ItemAvailability;
use RefactorCircus\Barker\Domains\Catalog\Data\LocationStock;
use RefactorCircus\Barker\Domains\Identity\Data\Buyer;

final class WarehouseAvailability implements AvailabilityProvider
{
    public function __construct(private StockLevels $stock) {}

    public function availability(Buyer $buyer, array $variants): array
    {
        $availability = [];

        foreach ($variants as $variant) {
            $levels = $this->stock->byLocation($variant->id);   // location id => quantity
            $total = array_sum($levels);

            $availability[$variant->id] = new ItemAvailability(
                available: $total > 0,
                status: $total > 0 ? ItemAvailability::IN_STOCK : ItemAvailability::BACKORDER,
                locations: $this->locations($levels),
            );
        }

        return $availability;
    }

    /**
     * @param  array<int|string, int>  $levels
     * @return list<LocationStock>
     */
    private function locations(array $levels): array
    {
        $locations = [];

        foreach ($levels as $location => $quantity) {
            $locations[] = new LocationStock((string) $location, quantity: $quantity, available: $quantity > 0);
        }

        return $locations;
    }
}
```

```php
namespace App\Ucp;

use RefactorCircus\Barker\Data\Message;
use RefactorCircus\Barker\Domains\Catalog\Contracts\ProductExtension;
use RefactorCircus\Barker\Domains\Catalog\Data\ExtensionResult;
use RefactorCircus\Barker\Domains\Catalog\Data\ProductContext;

final class LeadTimeExtension implements ProductExtension
{
    public function key(): string
    {
        return 'lead_time';
    }

    public function extend(ProductContext $context): ExtensionResult
    {
        $days = $context->item->attributes['lead_time_days'] ?? null;

        if (! is_int($days)) {
            return ExtensionResult::empty();
        }

        return new ExtensionResult(
            metadata: [$context->key('lead_time') => ['days' => $days]],   // metadata["{ns}.lead_time"]
            messages: [Message::info("Ships in {$days} days.", path: $context->path)],
        );
    }
}
```

```php
// App\Providers\AppServiceProvider::register()
use App\Ucp\AccountPriceProvider;
use App\Ucp\LeadTimeExtension;
use App\Ucp\WarehouseAvailability;
use RefactorCircus\Barker\Domains\Catalog\Contracts\AvailabilityProvider;
use RefactorCircus\Barker\Domains\Catalog\Contracts\PriceProvider;
use RefactorCircus\Barker\Domains\Catalog\Contracts\ProductExtension;

$this->app->scoped(PriceProvider::class, AccountPriceProvider::class);
$this->app->scoped(AvailabilityProvider::class, WarehouseAvailability::class);
$this->app->tag([LeadTimeExtension::class], ProductExtension::TAG);
```

`BARKER_PRICING_PROVIDER='App\Ucp\AccountPriceProvider'` selects the price provider through config instead. Account prices also need a `BuyerResolver` that returns a `Buyer` for the linked user (Roster's, or your own). Turn on `BARKER_EXTENSIONS_INVENTORY_ENABLED` to publish the per-location stock. Prefer `scoped` bindings: under Octane they are rebuilt per request.

## Rate limits and errors

`barker.throttle` allows `barker.limits.per_minute` (120) requests a minute per principal (the token's client, else its user), else per platform profile host (the `UCP-Agent` header, or an MCP call's `meta["ucp-agent"].profile`), else per IP. Responses carry `RateLimit-Policy: "barker";q={limit};w=60` and `RateLimit: "barker";r={remaining};t={reset}`. Past the limit the answer is 429 `rate_limited` with `Retry-After`; over MCP, -32000 with `data.retry_after` and HTTP 429.

Every non-2xx REST body, and every 200 error result, is the UCP error envelope (`error_response.json`):

```json
{
  "ucp": {"version": "2026-08-25", "status": "error"},
  "messages": [{"type": "error", "code": "pricing_unavailable", "content": "...", "severity": "recoverable"}],
  "continue_url": "https://shop.example.com"
}
```

Validation failures are 400 `invalid_request` with one `recoverable` message per field and an RFC 9535 `path`. Any unexpected exception is reported and answers 500 `internal_error`. MCP errors are JSON-RPC errors with `data: {code, content, continue_url?, retry_after?}`; -32000 for 401, 403, 429 and 503, -32001 for discovery, -32600 for digest and algorithm, -32602 for invalid params (including `request_too_large`) and -32603 for 500. Agent-facing text lives in `lang/en/*.php` (publish with `barker-lang`).

## Conformance

The release's schemas and service documents are vendored, unmodified, at `tests/Fixtures/ucp/2026-08-25/`, and shipped for runtime at `resources/ucp/2026-08-25/` (a test keeps the two byte-identical). The test suite validates every protocol response, on both transports, against them through opis/json-schema with `https://ucp.dev/schemas/` mapped to the local copy: the profile, catalog search, lookup and product, both location operations, and the error envelope. Another test asserts that every REST route matches the release's `rest.openapi.json` (shopping or common) in method, path and `operationId`, and that `UCP-Agent` and `Request-Id` are required there. A parity test runs every catalog and location dataset over REST and MCP.

The RFC 9421, RFC 9530, RFC 8941 and RFC 7638 implementations are tested against the RFC examples.

### Official suite

`bin/conformance` (or `composer conformance`) runs the official [UCP conformance suite](https://github.com/Universal-Commerce-Protocol/conformance) against the workbench. It clones the suite and its [Python SDK](https://github.com/Universal-Commerce-Protocol/python-sdk) (tag `v2026-08-25`) at pinned commits into `build/conformance/`, syncs them with [uv](https://docs.astral.sh/uv/) there (nothing is installed globally), serves the workbench with `testbench serve` in the `conformance` environment, and runs two passes:

1. `core`, `shopping/catalog` and `common/identity_linking` against the catalog in `workbench/conformance/catalog.json`;
2. `common/identity_linking` again with catalog lookup gated behind a buyer's token (`conformance-gated`), so the gated-operation challenge runs.

It needs `php`, `git`, `uv` and network access (to clone, to sync, and for the suite's check that every `spec`/`schema` URL in the profile resolves on ucp.dev). The workbench reads the suite's mock agent profile from its local server (`https://conformance-agent.test/...` is mapped to `http://127.0.0.1:8285`), because Barker accepts only https profiles on public addresses. Logs land in `build/conformance/results/`. It is not part of `composer test`; the `conformance` GitHub workflow runs it on demand.

The suite exercises the REST binding only (checkout, cart and order tests skip: Barker does not advertise them). Result at the pinned commits: 24 run, 20 passed, 4 skipped, 0 failed in the first pass; 4 run, 4 passed in the gated pass. The skips are the `unit_price` checks (Barker emits no display `unit_price`) and a checkout-only check.

## Known gaps

- **Identity binding.** Neither Guardian nor Passport stores a platform profile URI on an OAuth client yet, so the default `barker.identity.binding.mode` is `registered`, which allows clients not listed in `barker.identity.binding.clients`. Use `strict` once every client is mapped.
- **Official conformance suite coverage.** It runs (see [Official suite](#official-suite)) but covers REST only; the MCP binding is covered by Barker's own wire tests. Catalog `unit_price` (a display comparator) is not emitted.
- **Not served:** the A2A and embedded transports, and Web Bot Auth signatures (`web-bot-auth`-tagged signatures are skipped).
- **Polycart quantity prices.** Polycart's price resolver takes no quantity, so `PolycartPriceProvider::quantityPrices()` returns the same unit price at every quantity.

## Roadmap

Each phase gets its own spec, re-checked against the UCP release current at the time.

**Phase 2, v0.2.0: cart and checkout by hand-off.** Depends on Polycart idempotent conversion and totals, and tax and shipping contracts.

- P2-1: cart create, get, update and cancel over REST and MCP, on a Polycart cart type.
- P2-2: checkout sessions (create, get, update, complete, cancel) on a Polycart cart type whose statuses are the UCP lifecycle.
- P2-3: checkout from `cart_id`, returning an existing incomplete checkout through an idempotent conversion.
- P2-4: re-pricing through `PriceProvider` with snapshotted line prices; `totals` with tax from a `TaxCalculator` contract.
- P2-5: `complete_checkout` without payment handlers answers `requires_escalation` with a signed `continue_url`.
- P2-6: checkout expiry (6 h by default) through Polycart pruning.
- P2-7: required `Idempotency-Key` on writes, with replay, conflict and in-flight answers.
- P2-8: identity-linking scopes may gate checkout.
- P2-9: audit of cart and checkout writes, and a staff admin API with abilities, OpenAPI and a TypeScript client.
- P2-10: the profile advertises cart and checkout while their routes are on.

**Phase 3, v0.3.0: payments, orders and fulfillment.** Depends on a payments package.

- P3-1: `payment_handlers` from configured payment gateway drivers.
- P3-2: payment instrument validation on `complete_checkout`.
- P3-3: completion creates an idempotent payment and returns the order; the response is signed.
- P3-4: a `CheckoutCompleted` host event after commit.
- P3-5: orders through an `OrderSource` contract, with a Polycart adapter.
- P3-6: signed, queued order webhooks to the platform's `webhook_url`.
- P3-7: the fulfillment extension: shipping quotes from a `ShippingQuoter`, pickup at `LocationSource` locations.
- P3-8: the conformance suite's checkout, idempotency, order and webhook tests pass.

## CORS

Browser-based agents need CORS on the profile, the REST operations and the MCP endpoint. Barker leaves CORS config to the host; `Barker::corsPaths()` returns the paths to open, from the current config:

```php
// App\Providers\AppServiceProvider::boot()
use RefactorCircus\Barker\Barker;

config(['cors.paths' => [...config('cors.paths', []), ...app(Barker::class)->corsPaths()]]);
// ['.well-known/ucp', 'ucp/catalog/*', 'ucp/locations/*', 'ucp/mcp']
```

`corsPaths()` is an instance method on `RefactorCircus\Barker\Barker`, resolved from the container; there is no facade.

## Configuration

Everything is under `config/barker.php`, one documented section per concern: `discovery`, `routes`, `mcp`, `http`, `agent`, `signatures`, `signing`, `identity`, `identity_linking`, `catalog`, `pricing`, `currency`, `currencies`, `limits`, `search`, `locations`, `continue_urls`, `errors`, `extensions`, `showroom`, `polycart`, `roster`, `guardian` and `cortex` (reserved; Barker v0.1 does not offer its server to Cortex). Each banner explains its keys, and most keys have a `BARKER_*` env variable.

### Features

Each of these can be turned on and off. With [Laravel Pennant](https://laravel.com/docs/pennant) installed the flag decides, and the config switch is only its starting value: once Pennant has stored a flag, change the flag and not the config. Without Pennant the config switch decides.

| Flag | Config switch | Default |
|---|---|---|
| `barker.api` | `routes.enabled` | on |
| `barker.mcp` | `mcp.web.enabled` | on |
| `barker.discovery` | `discovery.enabled` | on |
| `barker.catalog` | `catalog.enabled` | on |
| `barker.locations` | `locations.enabled` | on |
| `barker.identity-linking` | `identity_linking.enabled` | on |
| `barker.price-disclosure` | `catalog.public_price_disclosure.enabled` | off |
| `barker.pricing` | `extensions.pricing.enabled` | on |
| `barker.quantity-pricing` | `extensions.quantity_pricing.enabled` | off |
| `barker.inventory` | `extensions.inventory.enabled` | off |
| `barker.configuration` | `extensions.configuration.enabled` | off |
| `barker.keen` | `audit.enabled` | on |
| `barker.spotlight` | `spotlight.enabled` | on |

A flag has one value for everyone, `Feature::for(null)->activate('barker.inventory')`; a value set for one user is ignored, because callers are outside agents and the profile is the same for all of them. With Pennant every route is registered and answers a plain 404, before any of Barker's middleware, while its flag is off. Agents may keep a cached profile for `discovery.max_age` seconds after a flag changes. The boot checks below read the config switches, not the flags.

Boot throws `InvalidConfigurationException`, naming the key, when:

- `discovery.max_age` is under 60;
- more than one signing key is `active`;
- `extensions.namespace` is not reverse-domain shaped while the catalog is on;
- a REST or MCP endpoint is not `https` in production;
- `identity_linking.scopes` names a scope Barker does not serve;
- an enabled integration lacks a required setting (`showroom.attributes.title` and `.price`, `polycart.cart_type`, `roster.source`).

Commonly set:

```dotenv
APP_URL=https://shop.example.com
BARKER_EXTENSIONS_NAMESPACE=com.example.shop
BARKER_SIGNING_KEY_PATH=/run/secrets/barker-signing.pem
BARKER_SIGNING_KEY_CREATED_AT=2026-12-18
BARKER_CURRENCY=USD
BARKER_CURRENCIES=USD,CAD
BARKER_PRICING_PROVIDER='App\Ucp\AccountPriceProvider'
BARKER_LOCATIONS_JSON='[{"id":"main","name":"Main store","timezone":"America/New_York"}]'
```

## Failed actions and analytics

Every action that fires an event when it starts and when it finishes also fires one when it fails: `...FailedActionEvent`, named after the starting event. It carries the exception first, then what the starting event carried, and the exception still reaches the caller.

```php
use RefactorCircus\Barker\Domains\Catalog\Events\CatalogSearchingFailedActionEvent;

Event::listen(function (CatalogSearchingFailedActionEvent $event): void {
    report_to_ops($event->exception);
});
```

An exception often cannot be serialized, so in a queued listener copy what you need from it first. Listen for every failure in the suite with `RefactorCircus\Keystone\Contracts\ActionFailedEvent`.

With [Spotlight](https://github.com/Refactor-Circus/Spotlight) installed, the events named in `barker.spotlight.events` are tracked for signed-in users and for the buyer a linked token speaks for. Set `BARKER_SPOTLIGHT_ENABLED=false`, or turn off the `barker.spotlight` flag, to stop. Barker does not require Spotlight.

## Testing

```bash
composer test
```

`composer test` runs PHPStan (level 7), Pint, 100 % type coverage and the Pest suite (unit, feature over HTTP and MCP, integrations, conformance and architecture). No test touches the network: `Http::preventStrayRequests()` is on, profile fetches use `Http::fake()` and a fake `HostResolver`.

In your own tests, bind fakes of the contracts (`PriceProvider`, `AvailabilityProvider`, `CatalogSource`) and send `UCP-Agent` and `Request-Id` with each request. To validate a response against the release's schemas, point opis/json-schema at `vendor/refactor-circus/barker/resources/ucp/2026-08-25/schemas/` for the `https://ucp.dev/schemas/` prefix.

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for what has changed. Contributing: [.github/CONTRIBUTING.md](.github/CONTRIBUTING.md). Security: [.github/SECURITY.md](.github/SECURITY.md). Barker is open-sourced software licensed under the [MIT license](LICENSE.md).
