# Build notes: Own the UCP MCP edge, official conformance

Built 2026-12-18 in the job worktree, after merging `ring-master/2026-12-18-1356-barker-v0-1-ucp-discovery-negotiation-si` (fast-forward). Groups were implemented directly by the lead agent (no implementer subagents), in order 1 → 2 → 3 → 4.

## Local setup (gitignored)

- `composer.local.paths.json` links Guardian `../Guardian--2026-12-18-1305-oauth-authorization-and-resource-server` as `3.2.0` (as v0.1) and Keystone `../Keystone--2026-12-18-1414-mcp-schemas-accept-json-objects` as `3.0.4`; `composer.local.lock` bumped in this worktree (`keystone 3.0.3 → 3.0.4`, symlinked). Barker needs nothing from the Keystone branch beyond what 3.0.3 has: Barker no longer touches Keystone's MCP classes.
- `testbench.yaml` gained `APP_URL=https://shop.example.test` (committed): without a domain host Barker's config validator refused to boot, which broke `package:discover`/`package:purge-skeleton` in `post-autoload-dump` and left phpstan's extension installer as a stub. Pre-existing v0.1 issue.

## Decisions (decided during build, pending owner review)

D-E2 … D-E15 in `shape.md`. Notes from building them:

- `McpEndpoint` forgets the scoped `McpExchange` before each request, so `CallUcpTool` (resolved by laravel/mcp through the container) and the transport share a fresh one even when scoped instances are not flushed between requests (tests, Octane).
- `UcpHttpTransport` reads the failure's status from the exchange, never from the JSON-RPC code, because -32000 covers 401/403/409/429/503.
- `BarkerServer` sets its translatable instructions in `boot()` (runs in `start()`, before any `createContext()`), so no `createContext()` override is needed.
- The Origin guard mirrors laravel/mcp's `ValidateOrigin` (normalised `scheme://host[:port]`), with Barker's own config key.
- `ToolSchemas` wraps a result that does not already offer `error_response` in `{anyOf: [result, {$ref: error_response}]}` before resolving, so the published schema stays ref-free; `anyOf` (not `oneOf`) because a response may match both.
- `ScopePolicy` keeps `BuyerResolver` answers in a `WeakMap` keyed by the user object; it is already bound scoped.
- Throttle reads the MCP profile only when the request is JSON and no `UCP-Agent` header is sent.

## Deviations

Rows added to `docs/agent/standards-feedback.md` (Keystone MCP wiring, plain UCP tools, `mcp.local` removed). They supersede v0.1's D-B5 rows.

## Official conformance suite (Scope 2)

- **Suite:** https://github.com/Universal-Commerce-Protocol/conformance @ `5d9e2140a199d9cb4b56bb78479ef18bcc5b0394` (main on 2026-12-18; the repository has no release tags or branches per UCP version; tests are version-gated by its `requirements/` catalog, which knows `2026-08-25`).
- **SDK:** https://github.com/Universal-Commerce-Protocol/python-sdk @ tag `v2026-08-25` (`b6f9b91`). SDK `main` (`933b442`) fails to import (`ucp_sdk.models.schemas.payment_handler` gone): the suite's main still needs the 2026-08-25 models.
- **Runs locally:** yes. `bin/conformance` / `composer conformance` (uv venv and uv cache under `build/conformance/`, nothing global). Network was available for cloning, `uv sync` and `test_discovery_urls` (fetches the ucp.dev spec/schema URLs in the profile; they resolve).
- **Coverage:** REST only. The suite has no MCP binding tests.

### Exact results (final run, `bin/conformance`, 2026-12-18)

Pass 1 (`core`, `shopping/catalog/catalog_test.py`, `common/identity_linking/identity_linking_test.py`, env `conformance`):

```
Total Executed: 24
Passed: 20
Skipped: 4
  by reason: no trigger declared 1, not exercised 1, capability not advertised 1, other reason 1
Failures: 0
Errors: 0
```

Skips (from `pytest -rs`):
- `catalog_test.py:473` not exercised: no variant returned by `/catalog/search` carries `unit_price` (Barker emits no display `unit_price`).
- `catalog_test.py:862` no trigger declared: `catalog_unit_price_item_sku` (same feature).
- `catalog_test.py:916` capability not advertised: `dev.ucp.shopping.checkout` (checkout out of scope).
- `identity_linking_test.py:260` no gated operation in pass 1 (covered by pass 2).

Pass 2 (`common/identity_linking/identity_linking_test.py`, env `conformance-gated`, catalog lookup gated):

```
Total Executed: 4
Passed: 4
Skipped: 0
Failures: 0
Errors: 0
```

### Failures found and fixed on the way

- First run: SDK `main` import error → pinned the SDK to `v2026-08-25`.
- 17 of 24 failed with 500 `internal_error`: the workbench's default cache store is `database` on an in-memory SQLite with no `cache` table (`barker.throttle`). Workbench config, not Barker: `CACHE_STORE=file` in the script.
- 2 failed: `/.well-known/oauth-authorization-server` 404, because Guardian's authorization server is off by default. Host config: `GUARDIAN_OAUTH_ENABLED=true` in the script.
- No Barker code change was needed for the suite.

## Gate

`composer test`: PHPStan 0 errors, Pint pass, type coverage 100%, Pest 1158 tests (1157 passed, 1 skipped). `ringside check` passed.

## Follow-ups

- Guardian `^3.2` still unreleased (v0.1 D-B7): CI (and the new `conformance` workflow) cannot install until it is tagged.
- Keen registers `barker.history.index` (`GET ucp/history`) under Barker's REST prefix in the workbench: another package's route on the public UCP surface. Keen's "history is opt-in per package" branch (`Keen--2026-12-18-1750-history-is-opt-in-per-package`) should remove it; verify after it lands.
- Catalog `unit_price` (display comparator) not emitted: the two conformance skips above.
- The suite tests REST only; MCP conformance relies on Barker's wire tests.
