# Release Notes

## [Unreleased (v0.1.0)](https://github.com/refactor-circus/barker/commits/main)

First release: the business side of the Universal Commerce Protocol `2026-08-25` for Laravel, over REST and MCP. Not to be tagged until the official UCP conformance suite has run (see README, "Known gaps"), and until Guardian `^3.2` is released.

### Added

- **Discovery:** the business profile at `/.well-known/ucp` (`barker.profile`), with services and capabilities per enabled surface, `payment_handlers: {}`, the JWK Set of the signing keys, `Cache-Control: public, max-age`, a strong `ETag` and `304`.
- **Keys:** EC P-256 (ES256) and Ed25519 (EdDSA, with ext-sodium) signing keys with RFC 7638 thumbprint `kid`s, `active`/`retiring` rotation, and the `barker:keys:generate` and `barker:keys:check` commands.
- **Negotiation:** the `barker.negotiate` middleware and MCP `meta["ucp-agent"]`: RFC 8941 `UCP-Agent` parsing, an SSRF-safe `SafeProfileFetcher` (RFC 6890 address policy, pinned connection, no redirects, bounded body), an LRU profile cache with a discovery budget, backoff and optional async discovery, a platform registry (`allow_all` or `allowlist`), version checks and capability intersection, and the 200 `capabilities_incompatible` answer.
- **Signatures:** RFC 9421 HTTP Message Signatures and RFC 9530 `Content-Digest`, verified on inbound requests (`off`, `optional` or `required`) against the platform profile's keys, and a response signer for the operations listed in `barker.signatures.responses`. Tested against the RFC vectors.
- **Identity linking:** the `dev.ucp.common.identity_linking` capability, the `UcpScope` scopes and the `barker-rest` and `barker-mcp` protected resources registered with Guardian, bearer validation through Guardian (or Laravel guards), scope gating with `identity_required` and `insufficient_scope`, identity binding (`registered`, `strict`, `off`), and linked buyers through a `BuyerResolver`.
- **Catalog:** `search_catalog`, `lookup_catalog` and `get_product` with read-ahead search, signed cursors, option selection and relaxation, visibility, category and price filters, public and account prices, and fail-closed pricing (`resolve_pricing` actions, 503 `pricing_unavailable`, `availability_unavailable`, `catalog_unavailable`).
- **Extensions:** the `pricing`, `quantity_pricing`, `inventory` and `configuration` vendor extensions under the reverse-domain `barker.extensions.namespace`, and host `ProductExtension`s tagged `barker.product_extension`.
- **Locations:** `search_locations` and `lookup_locations` over a `LocationSource` (`ConfigLocationSource` by default), with text, distance, opening-hours, amenity, item and serves criteria.
- **REST and MCP bindings:** the REST routes under `barker.routes.prefix` with the `barker.http`, `barker.identity`, `barker.throttle` and `barker.negotiate` middleware, and `BarkerServer` with the five protocol-named tools at `barker.mcp.web.route`, its schemas built from the bundled release documents.
- **Errors and limits:** the UCP error envelope on every protocol failure, the protocol's JSON-RPC codes with matching HTTP statuses over MCP (`barker.mcp-status`), and `barker.throttle` with `RateLimit-Policy` and `RateLimit` fields.
- **Contracts and adapters:** contracts for the catalog, visibility, prices, availability, options, locations, buyers, identity, binding, profile fetching, keys and signing, each with a default the host can replace, and adapters for Showroom, Polycart, Roster and Guardian behind `barker.{showroom,polycart,roster,guardian}.enabled`.
- `Money` (integer minor units, ISO 4217 exponents), `Protocol::VERSION`, and the `Barker` helpers `corsPaths()`, `scopes()`, `protectedResources()` and `extensionNamespace()`.
- Conformance tests validating every response on both transports against the vendored UCP schemas, and a REST route check against the release's OpenAPI documents.
