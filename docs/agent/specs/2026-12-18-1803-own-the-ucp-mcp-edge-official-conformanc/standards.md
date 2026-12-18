# Standards for Own the UCP MCP edge, official conformance

| Standard | File | Source | Why it applies |
| --- | --- | --- | --- |
| architecture/dependencies | vendor/refactor-circus/standards/standards/architecture/dependencies.md | refactor-circus/standards@dev-main | laravel/mcp wrapped in one adapter namespace (D-E9) |
| architecture/container-bindings | vendor/refactor-circus/standards/standards/architecture/container-bindings.md | refactor-circus/standards@dev-main | `McpExchange` scoped; `ScopePolicy` memo per request (D-E5, D-E14) |
| architecture/service-providers | vendor/refactor-circus/standards/standards/architecture/service-providers.md | refactor-circus/standards@dev-main | Own MCP route registration from config (AC 1) |
| architecture/configuration | vendor/refactor-circus/standards/standards/architecture/configuration.md | refactor-circus/standards@dev-main | `mcp.local` removed, `mcp.web.allowed_origins` added (AC 2, 10) |
| http/routes | vendor/refactor-circus/standards/standards/http/routes.md | refactor-circus/standards@dev-main | Protocol-fixed MCP route (AC 1) |
| errors/exceptions | vendor/refactor-circus/standards/standards/errors/exceptions.md | refactor-circus/standards@dev-main | UCP JSON-RPC errors, no leaks (AC 3, 4) |
| testing/test-layers | vendor/refactor-circus/standards/standards/testing/test-layers.md | refactor-circus/standards@dev-main | Canary, wire and conformance layers (AC 9, 12) |
| testing/arch-tests | vendor/refactor-circus/standards/standards/testing/arch-tests.md | refactor-circus/standards@dev-main | Adapter confinement (AC 7) |
