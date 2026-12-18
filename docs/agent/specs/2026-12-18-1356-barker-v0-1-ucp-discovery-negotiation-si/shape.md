# Barker v0.1: UCP discovery, negotiation, signatures, identity linking, catalog and locations — Shaping Notes

## Scope

Barker (`refactor-circus/barker`, namespace `RefactorCircus\Barker`, config `barker`) is a new Refactor Circus package. It is a generic Laravel implementation of the **business side** of the Universal Commerce Protocol, `2026-08-25`. This spec converts the approved draft (rev. 2), `<host-app>/docs/agent/product/parity/new-packages/ucp/` (`brief.md`, `shape.md`, `spec.md`, `references.md`, `standards.md`, `meta.yml`), into a buildable v0.1. `host-glue.md` is not package work.

The published protocol is the contract (draft D-001). Its schemas and service documents are vendored under `tests/Fixtures/ucp/2026-08-25/`, and the wire facts used here are in [protocol-notes.md](protocol-notes.md). The legacy app is a requirements source only.

**In (v0.1):**

- Discovery profile `/.well-known/ucp`, with keys and rotation.
- Version and capability negotiation on every REST request and MCP call: `UCP-Agent` (RFC 8941) and MCP `meta["ucp-agent"]`, safe profile fetching, the platform registry and identity binding.
- Required `Request-Id`.
- The UCP error envelope.
- RFC 9421 HTTP Message Signatures and RFC 9530 `Content-Digest`: inbound verification and a response signer.
- Identity linking through Guardian OAuth: scopes, protected resources, bearer validation, `identity_required`, `insufficient_scope` and `identity_optional`.
- Catalog search, lookup and `get_product` with option selection and relaxation.
- Personalised pricing and availability (fail closed).
- The vendor extensions `pricing`, `quantity_pricing`, `inventory` and `configuration`, plus app `ProductExtension`s.
- Locations search and lookup.
- REST and MCP bindings.
- Adapters for Showroom, Polycart pricing, Roster and Guardian.
- Conformance tests against the vendored schemas.

**Planned, not built:** phase 2 (cart and checkout on Polycart, hand-off completion, idempotency, Keen audit) and phase 3 (payment handlers on Payments, orders, webhooks, fulfillment). They are kept as the draft's planned ACs `P2-*` and `P3-*` in spec.md. Polycart has no tax or shipping contracts yet (draft Q13).

**Out:**
- The OAuth authorization server, which is Guardian's.
- A2A and embedded transports, AP2, loyalty, discounts, split payments and Web Bot Auth signatures.
- CORS config, which stays the host's.
- Everything host-specific, which is in host-glue.md.

## Decisions

The draft's decisions D-001 to D-022 stand unless a decision below or a correction changes them. Decisions D-B1 to D-B14 were **decided during the build, pending owner review**: the owner delegated them.

- **D-B1: the name is Barker** (draft Q1).
  - Package `refactor-circus/barker`, namespace `RefactorCircus\Barker`, config key `barker`, route names `barker.*`.
  - Middleware aliases: `barker.http`, `barker.identity`, `barker.throttle`, `barker.negotiate`.
  - Publish tags: `barker`, `barker-config`, `barker-lang`.
  - Wire names stay the protocol's: `/.well-known/ucp`, `dev.ucp.*`, `UCP-Agent`.
  - The REST endpoint prefix defaults to `ucp`, following the spec's example endpoint (draft D-005), and the MCP route defaults to `ucp/mcp`.
- **D-B2 (Q4): personalised pricing accepts any UCP-registered scope by default.** `barker.identity.personalization.scopes` is `any_ucp` (default), `operation` or `none`, as draft D-018 describes.
- **D-B3 (Q7): JSON Schema validation and the RFC implementations.**
  - **opis/json-schema `^2.4`** is in `require-dev` only, for the conformance tests. It is maintained, supports draft 2020-12 and resolves `$ref`s offline through a prefix map.
  - RFC 9421 (signature base, signer, verifier), RFC 9530 (`Content-Digest`), RFC 8941 (Dictionary, Inner List, Parameters, String, Token, Byte Sequence, Integer, Decimal, Boolean) and RFC 7638 thumbprints are implemented in the package.
  - ECDSA uses ext-openssl, with DER to raw `r||s` conversion. Ed25519 uses ext-sodium when it is loaded.
  - They are tested against the RFC 9421 Appendix B vectors (B.2.4 ECDSA response and B.2.6 Ed25519 request) and the RFC 8941 examples.
- **D-B4 (Q15): `UCP-Agent` and `Request-Id` are strict by default.** `barker.agent.required` and `barker.http.require_request_id` default to `true`. The OpenAPI marks both `required: true`.
- **D-B5 (Q14): MCP.**
  - **What laravel/mcp v1.4.0 supports:** it serves MCP `2026-07-28` (stateless, with `server/discover`) plus legacy `initialize` for 2025-x. Tools can declare `outputSchema` and return `structuredContent`, and tool names are explicit (`#[Name]`).
  - **The gaps, and how Barker closes them:**
    1. A throwable inside a tool handler always becomes an `isError: true` result, so no JSON-RPC error with a custom code or `data` can come from a tool. Barker replaces `tools/call` on its own server (`Server::addMethod`) with a `CallUcpTool` method. It runs negotiation and the action, and throws `JsonRpcException(code, data)` itself.
    2. `HttpTransport` maps every error code except -32601 and -32603 to HTTP 400. UCP needs 401, 403, 422, 424, 429 and 503. Barker's MCP route middleware `barker.mcp-status` rewrites the status from a request attribute set by the method.
    3. Tool input schemas cannot be raw JSON Schema through the builder. Barker's tools override `toArray()` to publish the OpenRPC `params` schemas (`meta`, plus `catalog` or `location`) and the response schema as `outputSchema`.

    These go in the README's Known gaps and in standards feedback.
- **D-B6: the integrations are hard `require`s with strict flags**, `barker.{showroom,polycart,roster,guardian}.enabled` (draft D-004). Adapters live under `src/Integrations/{Sibling}`, confined there by an arch test.
  - Defaults:
    - `guardian.enabled` is `true`, because identity linking needs it.
    - `showroom.enabled` is `false`, because Showroom's attribute codes (label, description, price) are host-chosen and must be configured first.
    - `polycart.enabled` is `false`, because the transient-cart pricing is a fallback (draft Q8).
    - `roster.enabled` is `false`, because the link source must be configured.
    - `cortex.enabled` is `false`.
  - **Changes from the draft:**
    - The Showroom, Polycart and Roster defaults are `false`, not `true`. A flag that is on without its settings would fail at boot.
    - Cortex is not a dependency in v0.1. The `cortex` flag is reserved, and the MCP server is not offered to Cortex (D-014).
- **D-B7: Guardian is consumed from its unmerged OAuth branch.**
  - The job branch `ring-master/2026-12-18-1305-oauth-authorization-and-resource-server` adds `Guardian::oauthScopes()`, `Guardian::protectResource()`, `ProtectedResource`, `AccessTokenVerifier`, `AccessTokenClaims`, `BearerChallenge` and the `guardian.resource` middleware.
  - `composer.json` requires `refactor-circus/guardian: ^3.2`. Locally, the gitignored `composer.local.paths.json` links the worktree as `3.2.0`.
  - **CI cannot install until Guardian 3.2 is released.** This is recorded in the As-built section.
  - Guardian's `guardian.resource` middleware always requires a token, but UCP's catalog is public. Barker therefore uses `AccessTokenVerifier` directly in its own `ResolveIdentity`. Barker checks issuer, audience and scopes itself, following `RequireAccessToken::check`, and builds `WWW-Authenticate` with Guardian's `BearerChallenge` plus the UCP-required `realm`.
  - Scopes and protected resources are registered from Barker's `boot()`, because Guardian binds its registries in a `booting` callback.
- **D-B8: one error envelope on REST.** Every non-2xx protocol body is `error_response.json` (`{ucp{version, status:"error"}, messages[], continue_url?}`), negotiation errors included. The overview shows flat `{code, content}` bodies for negotiation errors, but those match no schema, while the envelope validates and carries the same `code` and `content` in `messages[0]`. MCP errors use `data: {code, content, continue_url?, retry_after?}`.
- **D-B9: identity binding (Q6).** `AgentBinding::allows(Identity, profileUri)` runs when a token is present and no signature was verified.
  - **`registered` mode (default):** the token's `client_id` must map to the profile under `barker.identity.binding.clients` (`client_id => list of profile URIs or hosts`). Unmapped clients are **allowed**, and a `binding_unverified` log line is written. Mapped clients must match, or the answer is 403 `profile_not_trusted`.
  - **`strict` mode:** unmapped clients are refused.
  - **`off` mode:** no check.
  - **Why:** neither Guardian nor Passport stores a profile URI on a client yet, so a deny-by-default mode would break every linked platform. `strict` is the conformant setting once clients are registered. This is a known gap, recorded with Q6 for Guardian (a `ucp_profile` client attribute).
  - **Change from the draft:** it replaces the draft's `same_site` default, which needs a registrable-domain (PSL) check the package cannot do reliably.
- **D-B10: rate limiting is Barker's own `barker.throttle` middleware** over Laravel's `RateLimiter`, not `throttle:ucp`.
  - It keys on the principal, then the profile host, then the IP.
  - It emits the IETF `RateLimit-Policy` and `RateLimit` fields, and `Retry-After`, with the UCP envelope `rate_limited` on 429.
  - **Change from the draft:** Laravel's throttle middleware emits only `X-RateLimit-*` and a non-UCP body, so it is not used.
- **D-B11: locations batch overflow follows the spec.** Lookup processes the first `barker.limits.location_ids` (50) distinct ids and adds the info message `batch_limit_applied`. Catalog lookup overflow stays 400 `request_too_large`.
- **D-B12: the OpenAPI check replaces the generated file.**
  - **Change from the draft:** draft AC 78 asked for a Scramble-generated `openapi.json`. Scramble cannot express UCP's `$ref`s to the protocol schemas, so v0.1 ships no generated document. Instead, a test asserts that every Barker REST route maps to an operation in the vendored `rest.openapi.json` (shopping or common) with the same method, path and `operationId`, and that every request and response body in the suite validates against that operation's schemas.
  - The TypeScript client stays deferred to the phase-2 admin API, as in the draft.
- **D-B13: the official conformance suite job is deferred.**
  - **Change from the draft:** draft AC 81 was "required before the v0.1.0 tag".
  - The Python `conformance` suite needs a booted HTTPS app with fixture data, and network access in CI. v0.1 ships the vendored-schema conformance tests (AC 80). The official-suite job is a follow-up, and v0.1.0 must not be tagged without it.
- **D-B14: `kid` is the RFC 7638 thumbprint**, which the spec allows (`kid` is opaque) and which `web-bot-auth` requires. `created` is optional on inbound signatures. `alg` is never read from `Signature-Input`.

## Corrections to the draft found while re-reading the spec

1. **MCP signature errors.** `digest_mismatch` and `algorithm_unsupported` map to `-32600`, not `-32000`. The other signature errors stay `-32000`.
2. **Location tools.** The location MCP tools are `search_locations` and `lookup_locations`, with arguments `{meta, location}`. The REST operationIds are the same names, in the **common** service documents.
3. **Location lookup overflow** is `batch_limit_applied` (info, 200), not an error (D-B11).
4. **`identity_required` and `insufficient_scope`** carry `realm="<issuer>"` (MUST). With no token presented, `error` is omitted from `WWW-Authenticate`. The spec's examples use the message severity `requires_buyer_review`.
5. **The identity-linking capability always has `config.scopes`**, even when it is `{}`, because the schema requires it.
6. **Signatures:**
   - `created` is optional;
   - `ES384` and `EdDSA` are optional algorithms;
   - unknown key types never fail the key set;
   - `web-bot-auth`-tagged signatures are skipped in v0.1;
   - signatures with other tags are skipped;
   - `signature-agent` joins the conditional covered headers.
7. **`capabilities_incompatible` responses** carry `ucp.capabilities: {}` (the spec's example).
8. **Variant `price` is required.** Lookup variants require `inputs` (minItems 1), and `not_found` info messages carry the raw id as `content`.

## Context

- **References:** [references.md](references.md).
- **Visuals:** none.
- **Product alignment:** parity README §3, "Candidates for new generic packages: UCP". No `docs/agent/product/` exists in Barker yet.

## Standards

| Standard | Why it applies |
|---|---|
| architecture/dependencies | Keystone runtime; Guardian, Showroom, Polycart and Roster are required, with adapters under `Integrations\*` behind strict flags. |
| architecture/container-bindings | Every seam is a contract with an `*If` default. |
| architecture/configuration | One documented `config/barker.php` with safe defaults; boot fails fast. |
| architecture/service-providers | A Keystone `PackageServiceProvider`, with per-domain providers. |
| architecture/domain-modules | The domains are Discovery, Signing, Agent, Identity, Catalog and Location. |
| architecture/naming | Class naming. Wire names stay snake_case. |
| architecture/public-api | Contracts, `Money`, `UcpScope`, `Protocol::VERSION`, the `Barker` helpers and the config keys. |
| actions/actions-events | Read actions: no transactions, no events. |
| data/data-objects | `SearchCatalogData` and the other input Data share rules between REST and MCP. |
| data/value-objects | Immutable value objects. |
| errors/exceptions | `BarkerException` extends `PackageException`; `ProtocolErrorException` carries the protocol mapping. |
| http/routes | Protocol-fixed paths under a configurable prefix (deviation). |
| http/resources | The presenters own the protocol shapes. |
| http/authorization | A public surface by design (deviation). |
| testing/test-layers | Unit, Feature/Http, Feature/Mcp and Conformance layers. |
| testing/arch-tests | The suite preset plus Barker's own rules. |

Standards retrospective: no changes to the shared standards in this job. The standards live in the sibling package `refactor-circus/standards`, which this job may not modify. Instead, 14 evidence rows are recorded in `docs/agent/standards-feedback.md` for `/ring-master-discover-standards`. They cover:
- protocol routes outside the Keystone API prefix;
- the MCP conventions: flat protocol tools, `toArray()` schemas, the replaced `tools/call` and bypassed `McpHooks`;
- the protocol error envelope instead of Keystone's;
- no Scramble OpenAPI, with the route-match test instead (D-B12);
- mutable request-scoped value objects (`PriceSheet`, `ConfigLocationSource`);
- shared orchestration in Support (`CatalogPipeline`/`CatalogRun`);
- `->authorization(false)` for a public protocol surface;
- `LogicException` for packaging faults.

The candidate pattern for a new standard: a protocol package that implements an external wire contract vendors the contract's schemas and validates every response against them in tests (AC 66/67).
