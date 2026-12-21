# References

| Reference | Location | Relevance | Pattern to borrow |
|---|---|---|---|
| v0.1 spec | `docs/agent/specs/2026-12-18-1356-barker-v0-1-ucp-discovery-negotiation-si/` (`shape.md` D-B5, D-B13; `build.md` group 8; `protocol-notes.md` error table) | What is replaced and the error mapping to keep | UCP code to JSON-RPC code and HTTP status table |
| laravel/mcp v1.4.0 | `vendor/laravel/mcp/src`: `Server.php` (`addMethod`, `start`, `handle`, `boot`, `createContext`), `Server/Contracts/{Transport,Method}.php`, `Server/Transport/HttpTransport.php` (202 for no reply, status mapping), `Server/Registrar.php::web()` (GET/DELETE 405 `Allow: POST`), `Server/Middleware/ValidateOrigin.php`, `Exceptions/JsonRpcException.php`, `Transport/{JsonRpcRequest,JsonRpcResponse}.php` | The contracts Barker may depend on | `HttpTransport::run()` shape; `Registrar::web()` 405 routes; `ValidateOrigin::allowed()` |
| Keystone | `vendor/refactor-circus/keystone/src/Mcp/Server.php` (`McpHooks` merge), `Support/PackageServiceProvider.php::registerMcpServer()` | What Barker stops using | — |
| UCP catalog MCP binding | ucp `v2026-08-25` `docs/specification/shopping/catalog/mcp.md` "Product Not Found", "Error Handling" | Business outcomes are results; transport errors are JSON-RPC errors with HTTP status | D-E12 |
| Official conformance suite | https://github.com/Universal-Commerce-Protocol/conformance @ `5d9e2140a199` (main, 2026-12-18; no release tags), https://github.com/Universal-Commerce-Protocol/python-sdk @ `v2026-08-25` | Scope 2 | `uv run ucp-conformance --server_url --conformance_input --fixture_config --agent_profile_url --suite`; catalog triggers in `shopping/fixtures/README.md` |
