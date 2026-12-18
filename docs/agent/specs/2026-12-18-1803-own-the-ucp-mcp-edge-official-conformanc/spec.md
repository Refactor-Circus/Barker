# Own the UCP MCP edge, official conformance

## Goal
Barker's UCP MCP endpoint depends on laravel/mcp only through its stable public contracts, so a laravel/mcp minor release cannot silently change UCP behaviour; and Barker is run against the official UCP conformance suite.

## Acceptance criteria

### MCP edge
1. With `mcp.web.enabled`, Barker registers `POST {mcp.web.route}` with the Laravel router (no `Mcp::web()`), with `mcp.web.middleware` (default `['barker.http:mcp', 'barker.identity', 'barker.throttle']`). laravel/mcp's `AddWwwAuthenticateHeader`, `ValidateOrigin`, `ReorderJsonAccept`, `ValidateMcpHeaders` are not on it. `GET` and `DELETE` on the route answer `405` with `Allow: POST`. With `mcp.web.enabled` off, none of the three routes exist; the route follows `mcp.web.route`.
2. The `barker.mcp-status` middleware, its alias, the `McpStatus` class and the `mcp.local` config keys are gone; the package definition names no MCP server, and Barker never calls `Mcp::web()`/`Mcp::local()`.
3. `UcpHttpTransport` implements `Laravel\Mcp\Server\Contracts\Transport`. A protocol failure answers its UCP HTTP status (401, 403, 422, 424, 429, 503, 500) with its headers (`WWW-Authenticate`, `Retry-After`); other JSON-RPC errors answer 404 (`-32601`), 500 (`-32603`) or 400; a result 200; a notification 202 with an empty body. `Request-Id` is echoed. A `tools/call` of an operation listed in `signatures.responses` answers with `Content-Digest`, `Signature-Input` and `Signature` that verify with the business key; other answers carry no signature.
4. Failures of `barker.identity` and `barker.throttle` on the MCP route are JSON-RPC errors with the request id, the UCP code mapping, `data`, the UCP status and headers.
5. `tools/call` is `CallUcpTool` and `tools/list` is `ListUcpTools`, both registered with `Server::addMethod()`. `tools/list` answers the listed tools (fixed order, by surface), each exactly `{name, title, description, inputSchema, outputSchema, annotations}` from `UcpTool::definition()`; `inputSchema`/`outputSchema` are `ToolSchemas`' output. Calling an unlisted tool is `-32602` (400).
6. The UCP operations (`UcpTool` and its five subclasses) extend no laravel/mcp or Keystone class and override no `toArray()`.
7. No class outside `RefactorCircus\Barker\Mcp\Adapter` imports `Laravel\Mcp`; an arch test enforces it.
8. `BarkerServer` extends `Laravel\Mcp\Server`, not Keystone's `Mcp\Server`; a tool and instructions hooked through Keystone `McpHooks` are not served (`tools/list`, `initialize`, `server/discover`).
9. Canary tests pin the laravel/mcp behaviour relied on: `addMethod()` overrides a built-in method; the `Transport` and `Method` interface signatures; `JsonRpcException::toJsonRpcResponse()` serialisation; `initialize` and `server/discover` answered with Barker's name, version and translatable instructions; a notification produces no reply.
10. A request with a disallowed `Origin` answers 403 with a JSON-RPC `-32600` error; no `Origin`, a loopback origin, `app.url`'s origin, an origin listed in `mcp.web.allowed_origins` or `*` there pass.
11. README has an "MCP edge" section naming the contracts relied on, the adapter namespace and the canary tests; the D-B5 known gap is removed.

### Conformance
12. `bin/conformance` (and `composer conformance`) fetches the official suite and SDK at pinned commits into `build/conformance/`, serves the workbench with a conformance catalog and agent-profile fetcher, and runs the applicable suites; the README documents it and what it needs (uv, network). An optional, manually triggered CI job runs it. It is not part of `composer test`.
13. The run's exact result is recorded in `build.md`; every failure is fixed or recorded with its reason.

### Known gaps
14. The `outputSchema` of `search_catalog`, `lookup_catalog`, `search_locations` and `lookup_locations` admits the UCP error envelope (`anyOf` of the OpenRPC result and `error_response`); a `capabilities_incompatible` result validates against its tool's `outputSchema`.
15. On MCP, without a token or `UCP-Agent` header, `barker.throttle` keys the platform profile host from `params.arguments.meta["ucp-agent"].profile`.
16. A REST catalog request resolves the buyer through `BuyerResolver` once.

### Gate
17. `composer test` is green and `ringside check` passes.

## Design

```
src/Mcp/
  Adapter/                     every Laravel\Mcp import
    BarkerServer               extends Laravel\Mcp\Server; boot(): addMethod tools/call, tools/list; translatable instructions
    UcpHttpTransport           implements Transport
    McpEndpoint                POST handler (Origin check, server + transport); methodNotAllowed() for GET/DELETE
    Methods/CallUcpTool        implements Method
    Methods/ListUcpTools       implements Method
  McpExchange                  scoped: operation called, protocol failure
  UcpTools                     the listed UcpTool instances; find(name)
  Support/RpcError             JSON-RPC error body + data for a ProtocolErrorException
  Support/ToolSchemas          (unchanged, plus D-E12)
  Tools/UcpTool + 5            plain classes; definition(), call()
```

- `BarkerServiceProvider::registerMcp()` registers the three routes when `barker.mcp.web.enabled === true`, named `barker.mcp`, `barker.mcp.get`, `barker.mcp.delete`.
- `ProtocolHttp` in `mcp` mode renders any failure as `RpcError::body()` with the request's JSON-RPC id (read from the body), status and headers.
- Config: `mcp.web.middleware` loses `barker.mcp-status`; `mcp.web.allowed_origins` (default `[]`); `mcp.local` removed.
- Workbench: `Workbench\App\Conformance\{ConformanceCatalog, ConformancePrices, ConformanceProfileFetcher}` bound by `WorkbenchServiceProvider` when `BARKER_CONFORMANCE=true`; the profile fetcher maps the suite's agent profile URL to its local mock server, because Barker requires https profiles on public addresses.

## Out of scope
- Changing laravel/mcp or Keystone; upstream issues.
- SSE streaming on the MCP endpoint; `Mcp-Method`/`Mcp-Name` header validation.
- Checkout/cart/order capabilities (the suite's other tests skip).
- Tagging a release.

## Risks and open questions
- The official suite does not test the MCP binding; MCP stays covered by Barker's own wire tests.
- The suite tracks UCP main; tests are version-gated by the catalog in `requirements/`, but a later suite commit may add checks. The script pins a commit.
