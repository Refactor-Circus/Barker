---
name: barker-development
description: >
  Serve the business side of the Universal Commerce Protocol (UCP 2026-08-25) from a Laravel shop
  with the refactor-circus/barker package: discovery, negotiation, signatures, identity linking,
  catalog search, lookup and product detail, and locations over REST and MCP. Bind the catalog,
  price, availability and buyer contracts, add product extensions, and test against the UCP schemas.
license: MIT
metadata:
  author: Jay Fletcher
---

# Barker

Use this skill when a Laravel application needs to let AI agents discover its shop and read its catalog, prices, stock or locations through the Universal Commerce Protocol, with `refactor-circus/barker`.

## Primary Goal

- serve a conformant, fail-closed UCP surface by binding the host's own catalog, prices, stock and buyers to Barker's contracts, never by changing the protocol responses

## Workflow

### 1. Install

```bash
composer require refactor-circus/barker
php artisan vendor:publish --tag="barker-config"
php artisan barker:keys:generate        # prints a private key PEM and its kid; writes nothing
```

- Set `APP_URL` to the public `https` origin: the profile's endpoints are built from it, and boot fails in production when an endpoint is not `https`.
- Store the PEM as a secret (`BARKER_SIGNING_KEY` or `BARKER_SIGNING_KEY_PATH`, with `BARKER_SIGNING_KEY_CREATED_AT`). At most one key may be `active`. Run `php artisan barker:keys:check` on a schedule; it exits 1 once the active key is older than `barker.signing.rotation_days` (90).
- Set `BARKER_EXTENSIONS_NAMESPACE` to the shop's reverse domain (`com.example.shop`), or let Barker derive it from `app.url`.
- Open `app(\RefactorCircus\Barker\Barker::class)->corsPaths()` in the CORS config (an instance method; there is no facade).
- The surface is public by design. Do not add `auth:api` to `barker.routes.middleware` or `barker.mcp.web.middleware`; keep `barker.http`, `barker.identity`, `barker.throttle` and `barker.negotiate` (REST) and `barker.http:mcp`, `barker.identity`, `barker.throttle` (MCP).

### 2. Bind the contracts

Every contract has a default bound with `*If`, so the host's binding wins. Bind them in a service provider's `register()`, preferably with `scoped()` (Octane-safe):

| Contract (`RefactorCircus\Barker\Domains\...`) | What the host provides |
| --- | --- |
| `Catalog\Contracts\CatalogSource` | `search(SearchCatalogData $query, int $page, int $perPage): CatalogPage` and `resolve(array $ids): array` (ids to `ResolvedInput` matches: product id, variant id or SKU). Or enable Showroom (`barker.showroom.*`). |
| `Catalog\Contracts\CatalogVisibility` | `visible(array $items, ?Authenticatable $user): array`; refused items vanish silently. |
| `Catalog\Contracts\PriceProvider` | `prices(Buyer $buyer, array $variants): array<string, ?Money>` and `quantityPrices(Buyer $buyer, array $variants, int $quantity): array<string, ?QuantityPrice>`, keyed by variant id. Or set `barker.pricing.provider` to `polycart` or a class name. |
| `Catalog\Contracts\AvailabilityProvider` | `availability(Buyer $buyer, array $variants): array<string, ItemAvailability>`. |
| `Catalog\Contracts\OptionSource` | `questionsFor(array $items): array` for items that need configuration. |
| `Identity\Contracts\BuyerResolver` | `resolve(Authenticatable $user): ?Buyer` (`new Buyer(accountId: ..., user: $user, account: $model)`). Or enable Roster (`barker.roster.*`). |
| `Location\Contracts\LocationSource` | `all()`, `find(array $ids)`, `canProvide(Location, array $items)`, `serves(Location, array $target)`. Or list locations in `barker.locations.list`. |

- Catalog data is plain value objects: `CatalogItem` (with `variants`, `categories`, `media`, `requiresConfiguration`, `attributes`) and `CatalogVariant` (`id`, `title`, `price`, `compareAtPrice`, `isFree`, `options`, `sku`, `purchasable`).
- Money is integer minor units: `Money::fromMinor(1299, 'USD')` or `Money::fromDecimal('12.99', 'USD')`. Never pass floats.
- Account prices need all three: a valid token, a `PriceProvider`, and a `BuyerResolver` that returns a `Buyer`. With the default `NullBuyerResolver`, every caller is public.

### 3. Keep pricing fail-closed

- An item with no price for the caller (`null`, a missing key, or `0` without `CatalogVariant::$isFree`) is never presented with a guessed price. Barker moves it to `actions["{ns}.resolve_pricing"]` with `reason` `public_price_unavailable` or `account_price_unavailable` and a `warning` `pricing_unavailable`. `get_product` of an unpriced product answers a 200 `pricing_unavailable` error with `continue_url`.
- When prices cannot be had right now, throw `RefactorCircus\Barker\Exceptions\PricingUnavailableException` (any throwable from `prices()` is treated the same): the request answers **503 `pricing_unavailable`** with `Retry-After` (`barker.errors.retry_after`), or -32000 with `data.retry_after` over MCP. Barker never falls back to public prices.
- Availability failures answer 503 `availability_unavailable` (`AvailabilityUnavailableException`), catalog failures 503 `catalog_unavailable`.
- Call your backend once per `prices()` / `availability()` call: Barker batches one call per presented page.

### 4. Add product extensions under the namespace

- Implement `Catalog\Contracts\ProductExtension` (`key(): string`, `extend(ProductContext $context): ExtensionResult`) and tag it: `$this->app->tag([LeadTimeExtension::class], ProductExtension::TAG)` (`barker.product_extension`).
- Write only metadata keys equal to `{ns}` or starting with `{ns}.`: use `$context->key('lead_time')`. Product keys go in `ExtensionResult::$metadata`, variant keys in `$variantMetadata` (variant id => keys), plus `$messages` (`Message::info()`, `Message::warning()`) and `$policies`.
- A key outside the namespace throws `InvalidExtensionException`; it, or any throwable, is reported and the extension's block is omitted without failing the request.
- `ProductContext` gives the item, presented variants, `path`, `buyer`, `basis` (`public` or `account`), `prices`, `availability`, `quantityPrices` and the request `context`.
- Built-in extensions are switched with `barker.extensions.{pricing,quantity_pricing,inventory,configuration}.enabled`.

### 5. Know the negotiation errors

Every non-2xx REST body is the UCP error envelope `{ucp: {version, status: "error"}, messages: [{type: "error", code, content, severity, path?}], continue_url?}`. MCP protocol failures are JSON-RPC errors with `data: {code, content, continue_url?, retry_after?}`, answered with the matching HTTP status by Barker's own MCP transport. Barker serves the MCP route itself through laravel/mcp's public contracts only; every `Laravel\Mcp` import lives in `src/Mcp/Adapter/`, and the UCP tools are plain Barker classes (no laravel/mcp `Tool`).

| Code | REST | MCP | Cause |
| --- | --- | --- | --- |
| `invalid_profile_url` | 400 | -32001 | `UCP-Agent` (or `meta["ucp-agent"]`) missing or not an https profile URL |
| `profile_unreachable` | 424 | -32001 | the profile could not be fetched (SSRF policy, timeout, status) |
| `profile_malformed` | 422 | -32001 | the profile is not a valid platform profile |
| `version_unsupported` | 422 | -32001 | platform `ucp.version` is not `Protocol::VERSION` |
| `profile_not_trusted` | 403 | -32000 | unlisted under `agent.trust = allowlist`, or identity binding refused |
| `discovery_throttled`, `discovery_pending` | 503 | -32000 | discovery budget spent, backoff, or async discovery |
| `signature_missing`, `signature_invalid`, `key_not_found` | 401 | -32000 | inbound signatures |
| `digest_mismatch`, `algorithm_unsupported` | 400 | -32600 | `Content-Digest` or key algorithm |
| `identity_required` / `insufficient_scope` | 401 / 403 | -32000 | bad token, or a scope gated by `identity_linking.scopes` |
| `rate_limited` | 429 | -32000 | `barker.throttle` |
| `invalid_request`, `request_too_large`, `invalid_cursor` | 400 | -32602 | input validation |
| `capabilities_incompatible` | 200 | result | the platform lacks the operation's capability |

`Request-Id` is required on REST (`barker.http.require_request_id`), and `UCP-Agent` on every REST request and MCP call (`barker.agent.required`).

### 6. Test against the vendored schemas

- Never make network calls in tests: `Http::preventStrayRequests()`, `Http::fake()` the platform profile, and bind a fake `Agent\Contracts\HostResolver` that returns a public IP, so `SafeProfileFetcher` accepts the host.
- Send `UCP-Agent: profile="https://agent.example/profile"` and a `Request-Id` on every REST request; over MCP, put `meta: {"ucp-agent": {"profile": ...}}` in the tool arguments.
- Validate every response against the release schemas shipped at `vendor/refactor-circus/barker/resources/ucp/2026-08-25/schemas/`, with opis/json-schema mapping the prefix `https://ucp.dev/schemas/` there. Use the response `$def`s: `shopping/catalog_search.json#/$defs/search_response`, `shopping/catalog_lookup.json#/$defs/lookup_response` and `#/$defs/get_product_response`, `common/location_search.json#/$defs/search_response`, `profile.json#/$defs/business_schema`, `common/types/error_response.json`.
- Inside Barker itself, use the Pest expectation `expect($json)->toMatchUcpSchema('shopping/catalog_search.json#/$defs/search_response')` from `tests/Support/Schema.php`, which maps to `tests/Fixtures/ucp/2026-08-25/`.
- Assert the fail-closed paths: a throwing `PriceProvider` gives 503 `pricing_unavailable`, an unpriced variant lands in `resolve_pricing`.

## Rules, References, and Templates

- no additional resource files for this skill; the package README has a worked example binding a `PriceProvider`, an `AvailabilityProvider` and a `ProductExtension`

## Examples

- A shop with its own price book binds `PriceProvider` to a class that batches one price-book call per `prices()` call and throws `PricingUnavailableException` when the price book is down; binds `BuyerResolver` to map the linked user to their trade account; and lists its stores in `BARKER_LOCATIONS_JSON`. Agents see public prices until the buyer links an account through Guardian, then account prices with `basis: "account"`.
- A shop on Showroom and Polycart sets `BARKER_SHOWROOM_ENABLED`, the attribute codes in `barker.showroom.attributes`, `BARKER_POLYCART_ENABLED` with `BARKER_POLYCART_CART_TYPE`, and `BARKER_PRICING_PROVIDER=polycart`.

## Anti-patterns

- Do not fall back to public prices, or return `0`, when account pricing fails: throw `PricingUnavailableException`.
- Do not write metadata keys outside the extension namespace, or touch standard product fields from an extension.
- Do not hard-code the protocol version; read `RefactorCircus\Barker\Protocol::VERSION`.
- Do not put `auth:api` on the UCP routes or MCP server; gate operations with `barker.identity_linking.scopes` instead.
- Do not return floats or decimal strings as amounts; use `Money`.
- Do not mark more than one signing key `active`, and keep a rotated key `retiring` for at least `max(7 days, discovery.max_age + agent.max_ttl)` before removing it.
