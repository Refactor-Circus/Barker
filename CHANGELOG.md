# Release Notes

## [Unreleased](https://github.com/Refactor-Circus/Barker/compare/v0.1.1...HEAD)

### Added

- Keen records each agent platform profile Barker fetches from its own address (`platform.fetched`), behind the `barker.keen` feature, on by default: with Pennant the flag decides, without it `barker.audit.enabled` (`BARKER_AUDIT_ENABLED`) does. The fetch is its own action, `FetchPlatformAction`, with starting, finished and failed events.
- Every feature can be turned on and off with a [Laravel Pennant](https://laravel.com/docs/pennant) flag, `barker.{feature}`, starting at its config switch. Without Pennant the config switches decide, as before. See "Features" in the README.
- Actions fire starting, finished and failed events.
- With Spotlight installed, the events in `barker.spotlight.events` are tracked for signed-in users, behind the `barker.spotlight` feature (`BARKER_SPOTLIGHT_ENABLED`, on by default).

### Changed

- Requires `refactor-circus/keystone` `^4.1`.
- With Pennant installed, Barker's routes are always registered and answer 404, ahead of Barker's own middleware, while their flag is off. Rebuild the route cache when upgrading. Without Pennant nothing changes.

## [v0.1.1](https://github.com/Refactor-Circus/Barker/compare/v0.1.0...v0.1.1) - 2026-12-30

Released as v0.1.1, a patch release with no change for consumers.

### Changed

- Development tooling: the agent workflow plugin and its shared standards package are no longer dev dependencies (`require-dev`, the Composer repositories and plugins, CI, `.gitignore` and the agent hooks), and `AGENTS.md` points only at the package's own standards in `docs/agent/`.
- The old agent spec records under `docs/agent/specs/` are removed; git history keeps them.

## [v0.1.0](https://github.com/refactor-circus/barker/commits/main/compare/main...v0.1.0) - 2026-12-21

Released as v0.1.0, the first release: the business side of the Universal Commerce Protocol `2026-08-25` for Laravel, over REST and MCP. Requires `refactor-circus/keystone`, `refactor-circus/guardian`, `refactor-circus/polycart`, `refactor-circus/roster` and `refactor-circus/showroom` `^4.0`; `dev-main` is aliased to `0.1.x-dev`. The official UCP conformance suite runs against the workbench (`composer conformance`): 0 failures at the pinned suite commit.

### Added

- **Discovery:** the business profile at `/.well-known/ucp` (`barker.profile`), with services and capabilities per enabled surface, `payment_handlers: {}`, the JWK Set of the signing keys, `Cache-Control: public, max-age`, a strong `ETag` and `304`.
- **Keys:** EC P-256 (ES256) and Ed25519 (EdDSA, with ext-sodium) signing keys with RFC 7638 thumbprint `kid`s, `active`/`retiring` rotation, and the `barker:keys:generate` and `barker:keys:check` commands.
- **Negotiation:** the `barker.negotiate` middleware and MCP `meta["ucp-agent"]`: RFC 8941 `UCP-Agent` parsing, an SSRF-safe `SafeProfileFetcher` (RFC 6890 address policy, pinned connection, no redirects, bounded body), an LRU profile cache with a discovery budget, backoff and optional async discovery, a platform registry (`allow_all` or `allowlist`), version checks and capability intersection, and the 200 `capabilities_incompatible` answer.
- **Signatures:** RFC 9421 HTTP Message Signatures and RFC 9530 `Content-Digest`, verified on inbound requests (`off`, `optional` or `required`) against the platform profile's keys, and a response signer for the operations listed in `barker.signatures.responses`. Tested against the RFC vectors.
- **Identity linking:** the `dev.ucp.common.identity_linking` capability, the `UcpScope` scopes and the `barker-rest` and `barker-mcp` protected resources registered with Guardian, bearer validation through Guardian (or Laravel guards), scope gating with `identity_required` and `insufficient_scope`, identity binding (`registered`, `strict`, `off`), and linked buyers through a `BuyerResolver`.
- **Catalog:** `search_catalog`, `lookup_catalog` and `get_product` with read-ahead search, signed cursors, option selection and relaxation, visibility, category and price filters, public and account prices, and fail-closed pricing (`resolve_pricing` actions, 503 `pricing_unavailable`, `availability_unavailable`, `catalog_unavailable`).
- **Extensions:** the `pricing`, `quantity_pricing`, `inventory` and `configuration` vendor extensions under the reverse-domain `barker.extensions.namespace`, and host `ProductExtension`s tagged `barker.product_extension`.
- **Locations:** `search_locations` and `lookup_locations` over a `LocationSource` (`ConfigLocationSource` by default), with text, distance, opening-hours, amenity, item and serves criteria.
- **REST and MCP bindings:** the REST routes under `barker.routes.prefix` with the `barker.http`, `barker.identity`, `barker.throttle` and `barker.negotiate` middleware, and the MCP endpoint at `barker.mcp.web.route` (Barker's own route, `GET`/`DELETE` 405, an `Origin` guard with `barker.mcp.web.allowed_origins`) with the five protocol-named tools, their schemas built from the bundled release documents (search and lookup `outputSchema`s also admit the error envelope). The MCP edge depends on laravel/mcp's public contracts only (`Server`, `addMethod()`/`Method`, `Transport`, the JSON-RPC types), confined to `Mcp\Adapter` and pinned by canary tests; MCP answers of operations in `barker.signatures.responses` are signed.
- **Errors and limits:** the UCP error envelope on every protocol failure, the protocol's JSON-RPC codes with matching HTTP statuses over MCP, and `barker.throttle` (keyed by token client, user, platform profile host on REST and MCP, then IP) with `RateLimit-Policy` and `RateLimit` fields.
- **No audit history on the UCP surface:** Barker registers no Keen history route and no history tool, even with `barker.keen.history.*` set: its REST and MCP endpoints are public, for outside agents and platforms, and their tool list is the protocol's. The siblings serve their own history on their own APIs.
- **Contracts and adapters:** contracts for the catalog, visibility, prices, availability, options, locations, buyers, identity, binding, profile fetching, keys and signing, each with a default the host can replace, and adapters for Showroom, Polycart, Roster and Guardian behind `barker.{showroom,polycart,roster,guardian}.enabled`.
- `Money` (integer minor units, ISO 4217 exponents), `Protocol::VERSION`, and the `Barker` helpers `corsPaths()`, `scopes()`, `protectedResources()` and `extensionNamespace()`.
- Conformance tests validating every response on both transports against the vendored UCP schemas, a REST route check against the release's OpenAPI documents, and `bin/conformance` (`composer conformance`, a manual CI workflow) running the official UCP suite against the workbench.
