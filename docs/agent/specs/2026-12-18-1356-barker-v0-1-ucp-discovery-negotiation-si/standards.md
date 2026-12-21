# Standards for Barker v0.1

| Standard | File | Source | Why it applies |
| --- | --- | --- | --- |
| architecture/dependencies | vendor/refactor-circus/standards/standards/architecture/dependencies.md | refactor-circus/standards@dev-main | Keystone runtime; Guardian/Showroom/Polycart/Roster required, adapters in Integrations\* behind strict flags (D-B6) |
| architecture/container-bindings | vendor/refactor-circus/standards/standards/architecture/container-bindings.md | refactor-circus/standards@dev-main | Every seam a contract with an *If default (AC 61) |
| architecture/configuration | vendor/refactor-circus/standards/standards/architecture/configuration.md | refactor-circus/standards@dev-main | One documented config/barker.php, safe defaults, boot fails fast (AC 3, 4) |
| architecture/service-providers | vendor/refactor-circus/standards/standards/architecture/service-providers.md | refactor-circus/standards@dev-main | Keystone PackageServiceProvider + per-domain providers (AC 2) |
| architecture/domain-modules | vendor/refactor-circus/standards/standards/architecture/domain-modules.md | refactor-circus/standards@dev-main | Discovery, Signing, Agent, Identity, Catalog, Location domains |
| architecture/naming | vendor/refactor-circus/standards/standards/architecture/naming.md | refactor-circus/standards@dev-main | {Verb}{Entity}Action, {Action}Data, value objects; wire names stay snake_case |
| architecture/public-api | vendor/refactor-circus/standards/standards/architecture/public-api.md | refactor-circus/standards@dev-main | Contracts, Money, UcpScope, Protocol::VERSION, Barker helpers, config keys |
| actions/actions-events | vendor/refactor-circus/standards/standards/actions/actions-events.md | refactor-circus/standards@dev-main | Read actions only: no transactions, no events |
| data/data-objects | vendor/refactor-circus/standards/standards/data/data-objects.md | refactor-circus/standards@dev-main | Search/Lookup/GetProduct/Locations Data share rules across REST and MCP (AC 36, 59) |
| data/value-objects | vendor/refactor-circus/standards/standards/data/value-objects.md | refactor-circus/standards@dev-main | Money, CatalogItem, SigningKey, PlatformProfile, Location are immutable |
| errors/exceptions | vendor/refactor-circus/standards/standards/errors/exceptions.md | refactor-circus/standards@dev-main | BarkerException extends PackageException; ProtocolErrorException carries the mapping; messages never leak (AC 7, 8) |
| http/routes | vendor/refactor-circus/standards/standards/http/routes.md | refactor-circus/standards@dev-main | Protocol-fixed paths under a configurable prefix; well-known at root (deviation, AC 9, 35) |
| http/resources | vendor/refactor-circus/standards/standards/http/resources.md | refactor-circus/standards@dev-main | Presenters own the protocol shapes, validated against vendored schemas (AC 42, 66) |
| http/authorization | vendor/refactor-circus/standards/standards/http/authorization.md | refactor-circus/standards@dev-main | Public surface by design; personalisation by token/scope/buyer (deviation, AC 33) |
| testing/test-layers | vendor/refactor-circus/standards/standards/testing/test-layers.md | refactor-circus/standards@dev-main | Unit, Feature/Http, Feature/Mcp, Conformance (AC 66, 67) |
| testing/arch-tests | vendor/refactor-circus/standards/standards/testing/arch-tests.md | refactor-circus/standards@dev-main | Suite preset plus Barker's own rules (AC 1, 65) |

## Deviations (recorded in docs/agent/standards-feedback.md during the build)

1. http/routes: protocol-fixed paths (`catalog/search`, `locations/lookup`) under a configurable endpoint prefix; `/.well-known/ucp` at the host root (RFC 8615).
2. Keystone MCP guidance: protocol-named flat tools (`search_catalog`), protocol schemas, no ToolSearch, a replaced `tools/call` method (D-B5).
3. architecture/configuration + Keystone ConfigShape: public protocol surface without `auth:api`; no `authorization`/`policies` sections, so `ConfigShape::assertFollowsSuitePattern` does not apply; Barker asserts its own shape.
4. errors/exceptions: the UCP error envelope instead of `{message}` / RFC 9457 on the protocol surface (D-B8).
5. OpenAPI/TypeScript client convention: no generated openapi.json; route-to-OpenAPI subset test instead (D-B12).
6. Package-local infrastructure that may belong in Keystone: SSRF-safe fetcher, RFC 9421/8941 implementations.
