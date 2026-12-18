# Tasks: Own the UCP MCP edge, official conformance

## Group 1: MCP adapter and plain UCP operations
depends on: none
files: src/Mcp/**, src/Http/Middleware/McpStatus.php (deleted), src/Http/Middleware/ProtocolHttp.php, src/BarkerServiceProvider.php, config/barker.php, lang/en/mcp.php, tests/Feature/Mcp/*, tests/Support/Mcp.php, tests/Feature/ConfigTest.php, tests/ArchTest.php
criteria: 1, 2, 3, 4, 5, 6, 7, 8, 9, 10

- [ ] 1.1 Write tests: route/405/Origin, transport statuses and headers, response signing, identity/throttle errors, tools/list definitions, McpHooks pin, laravel/mcp canaries, adapter arch rule
- [ ] 1.2 Implement Adapter (BarkerServer, UcpHttpTransport, McpEndpoint, CallUcpTool, ListUcpTools), McpExchange, UcpTools, RpcError; plain UcpTool; delete McpStatus and mcp.local; ProtocolHttp mcp rendering; provider route registration
- [ ] 1.3 Run composer test:unit; all green

## Group 2: Known gaps
depends on: 1
files: src/Mcp/Support/ToolSchemas.php, src/Domains/Identity/Http/Middleware/Throttle.php, src/Domains/Identity/Support/ScopePolicy.php, tests/Feature/Mcp/ToolSchemasTest.php, tests/Feature/Identity/ThrottleTest.php, tests/Feature/Catalog/LinkedBuyerTest.php
criteria: 14, 15, 16

- [ ] 2.1 Write tests: error envelope validates against outputSchema; MCP throttle bucket by body profile host; BuyerResolver called once per REST request
- [ ] 2.2 Implement D-E12, D-E13, D-E14
- [ ] 2.3 Run composer test:unit; all green

## Group 3: Official conformance suite
depends on: 1
files: bin/conformance, composer.json, testbench.yaml, workbench/**, .github/workflows/conformance.yml, README.md, CHANGELOG.md
criteria: 12, 13

- [ ] 3.1 Workbench conformance bindings (catalog, prices, agent profile fetcher) with a smoke test
- [ ] 3.2 bin/conformance + composer conformance + optional CI job; README
- [ ] 3.3 Run the suite; fix Barker failures; record exact results in build.md
- [ ] 3.4 Run composer test:unit; all green

## Group 4: Docs and gate
depends on: 1, 2, 3
files: README.md, CHANGELOG.md, resources/boost/**, docs/agent/standards-feedback.md
criteria: 11, 17

- [ ] 4.1 README "MCP edge", known gaps, config; CHANGELOG; Boost skill; standards feedback rows
- [ ] 4.2 Run composer test and ringside check; all green
