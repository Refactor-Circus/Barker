# Verification: Own the UCP MCP edge, official conformance

Date: 2026-12-18 · Result: PASS

| Check | Result | Detail |
| --- | --- | --- |
| Criterion 1: own route, middleware, 405, follows config | pass | tests/Feature/Mcp/BarkerServerTest.php "the route" → "is Barker's own, with mcp.web.middleware and none of laravel/mcp's", "answers GET and DELETE with 405 and Allow: POST", "follows mcp.web.route and mcp.web.enabled" |
| Criterion 2: no mcp-status, no mcp.local, no Keystone server, no Mcp::web/local | pass | BarkerServerTest "has no status middleware alias and names no Keystone server"; `src/Http/Middleware/McpStatus.php` deleted; ArchTest "only the MCP adapter imports laravel/mcp" (the provider imports no `Laravel\Mcp`); src/BarkerServiceProvider.php `registerMcp()` |
| Criterion 3: transport statuses, headers, Request-Id, signing | pass | BarkerServerTest "the transport" (202 notification, 404 -32601, 400 -32700, Request-Id echo, "signs a tools/call answer whose operation is listed in signatures.responses"); tests/Feature/Mcp/CallUcpToolTest.php "protocol failures" (401/403/422/424/503 with headers via `expectMcpError`) |
| Criterion 4: identity/throttle failures as JSON-RPC errors | pass | CallUcpToolTest "identity (AC 31, 32, 33)", "rate limits (AC 34)" → "answers past the limit with -32000, data.retry_after and HTTP 429" |
| Criterion 5: tools/list and tools/call via addMethod; definitions; unlisted -32602 | pass | src/Mcp/Adapter/BarkerServer.php `boot()`; BarkerServerTest "tools/list" (4 tests incl. "lists each tool exactly as its definition", "refuses a call to a tool that is not listed") |
| Criterion 6: UCP tools are plain classes | pass | tests/ArchTest.php "the UCP tools are plain Barker classes"; src/Mcp/Tools/UcpTool.php (no parent, no toArray) |
| Criterion 7: Laravel\Mcp only in Mcp\Adapter | pass | tests/ArchTest.php "only the MCP adapter imports laravel/mcp" |
| Criterion 8: extends laravel/mcp Server; McpHooks never served | pass | BarkerServerTest "the server" → "extends laravel/mcp's Server, not Keystone's", "serves no tool or instructions another package hooks onto every server" (tools/list, initialize, server/discover) |
| Criterion 9: canaries | pass | tests/Feature/Mcp/LaravelMcpCanaryTest.php (7 tests) |
| Criterion 10: Origin guard | pass | BarkerServerTest "origins" (refusal + 5 allowed datasets) |
| Criterion 11: README MCP edge; D-B5 gap removed | pass | README.md "### MCP edge" under "## MCP"; "Known gaps" no longer lists the laravel/mcp workarounds |
| Criterion 12: bin/conformance, composer conformance, docs, optional CI job, not in composer test | pass | bin/conformance; composer.json `conformance`; .github/workflows/conformance.yml (`workflow_dispatch`); README "### Official suite"; tests/Feature/WorkbenchConformanceTest.php (workbench catalog and fetcher) |
| Criterion 13: exact result recorded | pass | build.md "Exact results": pass 1 24 run / 20 passed / 4 skipped / 0 failed; pass 2 4 run / 4 passed |
| Criterion 14: outputSchema admits error envelope | pass | tests/Feature/Mcp/ToolSchemasTest.php "admits the UCP error envelope in every output schema", "validates a capabilities_incompatible result against its tool's output schema" |
| Criterion 15: MCP throttle keyed by meta profile host | pass | CallUcpToolTest "counts a platform by the profile in the call's meta, across IPs" |
| Criterion 16: BuyerResolver once per REST request | pass | tests/Feature/Catalog/LinkedBuyerTest.php "resolves the buyer once per request" (search, lookup, product) |
| Criterion 17 / Full gate | pass | `composer test`: PHPStan 0, Pint pass, type coverage 100%, Pest 1158 (1157 passed, 1 skipped) |
| Standards drift | pass | `vendor/bin/ringside check`: check passed |
| Tasks | pass | every box ticked in tasks.md |

## Failures
None.
