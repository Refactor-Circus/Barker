# Tasks: Barker v0.1

These rules hold for every group:

- **Paths and namespaces.** Files live under `src/`, in namespace `RefactorCircus\Barker\…`. Tests are Pest, under `tests/`.
- **Shared files:**
  - `config/barker.php` is written in full by group 1. Later groups edit only the sections they own, and only to add a missing key.
  - Each domain has its own lang file, `lang/en/{domain}.php`, loaded as `barker::{domain}.key`.
  - Test helpers live in `tests/Support/{Area}.php`. Group 1's `tests/Pest.php` requires every file there.
- **Domain providers.** Group 1 creates each domain provider as an empty class, and only the group that owns a domain fills its provider.
- **Network.** No test makes a real network call: `Http::preventStrayRequests()` is on everywhere.

## Group 1: Foundation
depends on: none
files: composer.json, src/BarkerServiceProvider.php, src/Barker.php (replace scaffold), src/Protocol.php, src/Exceptions/*, src/Data/{Money,Message,Messages,Envelope}.php, src/Support/{StructuredFields,JsonPath,Base64Url,IsoCurrencies,Ip}.php, src/Http/Middleware/ProtocolHttp.php, src/Domains/{Discovery,Signing,Agent,Identity,Catalog,Location}/{Domain}ServiceProvider.php (empty stubs), config/barker.php (replace scaffold), lang/en/http.php, tests/{Pest,TestCase,ArchTest}.php, tests/Support/{Schema,Http}.php, tests/Unit/{Money,StructuredFields,JsonPath,Ip}Test.php, tests/Feature/{ServiceProvider,Config,ProtocolHttp}Test.php; delete the scaffold's src/Console/Commands/BarkerCommand.php, routes/barker.php, config scaffold keys and tests/*/ExampleTest.php
criteria: 1, 2, 3, 4, 5, 6, 7, 8, 66 (helper only)

- [x] 1.1 Write tests: Money, StructuredFields (the RFC 8941 examples), JsonPath, Ip CIDR, the ProtocolHttp envelope / Request-Id / 415 / 400 validation / 500 with no leak, config banners and boot failures, the provider's aliases and tags, and the single version literal (arch).
- [x] 1.2 Implement the files above. `tests/Support/Schema.php` provides `ucpSchema(string $ref): Opis\JsonSchema\…` and `expect()->toMatchUcpSchema('shopping/catalog_search.json#/$defs/search_response')`, with offline `$ref` resolution (prefix map `https://ucp.dev/schemas/` → `tests/Fixtures/ucp/2026-08-25/schemas/`). The TestCase registers Passport, Mcp, Keen, Roster, Guardian and Barker, with Passport keys in memory and SQLite.
- [x] 1.3 Run composer test:unit; all green

## Group 2: Signing
depends on: 1
files: src/Domains/Signing/**, lang/en/signing.php, tests/Unit/Signing/*, tests/Feature/Signing/*, tests/Support/Signing.php
criteria: 12, 13, 14, 24 (ContentDigest unit), 27, 28

- [ ] 2.1 Write tests: the RFC 7638 thumbprint, the RFC 9421 B.2.4/B.2.6 bases and verification, DER↔raw ECDSA, ContentDigest, the signer round trip, ConfigKeyStore (skipping bad keys with a warning that names the index, active first, multiple actives throwing), and both commands.
- [ ] 2.2 Implement the Signing domain and its provider bindings.
- [ ] 2.3 Run composer test:unit; all green

## Group 3: Identity and throttle
depends on: 1
files: src/Domains/Identity/**, src/Integrations/Guardian/**, lang/en/identity.php, tests/Unit/Identity/*, tests/Feature/Identity/*, tests/Support/Identity.php
criteria: 23 (ConfigAgentBinding), 29, 30, 31, 32, 33 (resolution and policy units), 34

- [ ] 3.1 Write tests: the UcpScope pattern, Guardian registration (scopes in `ScopeCatalog::all()`, both resources in `ProtectedResources::all()`, the PRM document route), ResolveIdentity (public pass-through; an invalid token gets a 401 with realm, error and resource_metadata; a real Guardian JWT signed by a test key, with the JWKS faked, is accepted; audience enforcement; a revoked token is refused), gating (identity_required with no error parameter, insufficient_scope with the full set), ScopePolicy across `any_ucp`/`operation`/`none`, ConfigAgentBinding in each mode, and the throttle's RateLimit fields and envelope 429.
- [ ] 3.2 Implement them. Tests mount the middleware on a throwaway test route.
- [ ] 3.3 Run composer test:unit; all green

## Group 4: Agent and negotiation
depends on: 1, 2, 3
files: src/Domains/Agent/**, lang/en/agent.php, tests/Unit/Agent/*, tests/Feature/Agent/*, tests/Support/Agent.php
criteria: 15, 16, 17, 18, 19, 20, 21, 22, 23 (wiring), 24, 25, 26

- [ ] 4.1 Write tests: UCP-Agent parsing, the AddressPolicy (IPv4 and IPv6), SafeProfileFetcher (`Http::fake` plus the fake resolver; pinning options; no redirects; the size bound; malformed and unreachable profiles), cache TTL clamping and LRU, the budget and backoff with 503, async discovery, the registry, the version, intersection and pruning, capabilities_incompatible (200), the Negotiate middleware with digest and signatures (signed with Group 2's signer against a faked platform profile carrying that key), identity binding wiring, and the log line.
- [ ] 4.2 Implement them. `tests/Support/Agent.php` gives `fakePlatform(array $capabilities = …, array $keys = [])`, which fakes DNS and HTTP for `https://platform.example/.well-known/ucp`, and `ucpHeaders()`.
- [ ] 4.3 Run composer test:unit; all green

## Group 5: Discovery
depends on: 1, 2, 3
files: src/Domains/Discovery/**, tests/Feature/Discovery/*
criteria: 9, 10, 11, 14 (README rotation text lives in group 10)

- [ ] 5.1 Write tests: the profile shape and schema, ETag and 304, Cache-Control, each surface toggle dropping exactly its entries, keys, the identity-linking config, and https enforcement in production.
- [ ] 5.2 Implement them. The capabilities come from `Barker::surfaces()`, built from config and LocationSource.
- [ ] 5.3 Run composer test:unit; all green

## Group 6: Catalog
depends on: 4, 5
files: src/Domains/Catalog/**, lang/en/catalog.php, tests/Unit/Catalog/*, tests/Feature/Catalog/*, tests/Support/Catalog.php
criteria: 35, 36, 37, 38, 39, 40, 41, 42, 43, 44, 45, 46, 47, 48, 49, 50, 51, 52, 33 (dataset, REST)

- [ ] 6.1 Write tests: the REST feature suite over the fixture `FakeCatalog` (catalog source, price, availability and option sources in tests/Support/Catalog.php), each response validated with the UCP schema, plus Unit tests for Cursor, VariantSelector and the presenter.
- [ ] 6.2 Implement the contracts, Data, actions, presenter, selector, cursor, extensions and controller, plus routes in the domain provider.
- [ ] 6.3 Run composer test:unit; all green

## Group 7: Locations
depends on: 4, 5
files: src/Domains/Location/**, lang/en/location.php, tests/Unit/Location/*, tests/Feature/Location/*
criteria: 53, 54, 55, 56

- [ ] 7.1 Write tests: search (query, distance, serves, hours across timezones, overnight ranges and exceptions, amenities, items, unknown filters giving 400), lookup (`inputs`, not_found, batch_limit_applied), malformed config entries, and schema validation.
- [ ] 7.2 Implement them.
- [ ] 7.3 Run composer test:unit; all green

## Group 8: MCP
depends on: 6, 7
files: src/Mcp/**, src/Http/Middleware/McpStatus.php, lang/en/mcp.php, tests/Feature/Mcp/*, tests/Support/Mcp.php
criteria: 57, 58, 59, 60, 33 (dataset, MCP), 34 (MCP), 47 (MCP)

- [ ] 8.1 Write tests: the tool list and order, input and output schemas against the OpenRPC, results (structuredContent and text), the JSON-RPC errors with codes and HTTP statuses over the real web route, and REST/MCP parity datasets.
- [ ] 8.2 Implement BarkerServer, CallUcpTool, the tools and McpStatus. Wire `registerMcpServer()` in the main provider (a single line, owned by this group).
- [ ] 8.3 Run composer test:unit; all green

## Group 9: Integrations
depends on: 6
files: src/Integrations/{Showroom,Polycart,Roster}/**, tests/Integrations/**, tests/IntegrationTestCase.php
criteria: 61 (selectors), 62, 63, 64

- [ ] 9.1 Write tests in their own TestCase with Showroom, Impex, Polycart and Roster migrations: Showroom search/resolve/variants/alias, Polycart pricing through an unsaved cart, Roster buyer resolution, the selector bindings and boot failures for missing settings.
- [ ] 9.2 Implement the adapters and the bindings in the Catalog and Identity providers' `*If` selectors (a single binding block each; coordinate with groups 6 and 3 by editing only the selector methods).
- [ ] 9.3 Run composer test:unit; all green

## Group 10: Conformance, arch and docs
depends on: 8, 9
files: tests/Conformance/*, tests/ArchTest.php, README.md, CHANGELOG.md, resources/boost/skills/barker-development/SKILL.md, docs/agent/standards-feedback.md, AGENTS.md
criteria: 1, 65, 66, 67, 68, 69, 70

- [ ] 10.1 Write the conformance tests (every operation and transport against the schemas, the OpenAPI route match) and the arch rules.
- [ ] 10.2 Write the README, the skill, the CHANGELOG and the standards-feedback rows.
- [ ] 10.3 Run composer test; all green
