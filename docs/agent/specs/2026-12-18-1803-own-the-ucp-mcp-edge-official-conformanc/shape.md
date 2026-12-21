# Own the UCP MCP edge, official conformance — Shaping Notes

Follow-up to `2026-12-18-1356-barker-v0-1-ucp-discovery-negotiation-si` (merged into this branch first). Owner brief, 2026-12-18; no backwards compatibility needed. Choices below are **decided during build, pending owner review** unless marked "owner".

## Scope

1. **Own the MCP edge through laravel/mcp's public contracts only** (owner). laravel/mcp is not ours to change. Barker's UCP endpoint depends only on `Server\Contracts\Transport`, `Server\Contracts\Method` + `Server::addMethod()`, subclassing `Laravel\Mcp\Server`, and the JSON-RPC value types (`JsonRpcRequest`, `JsonRpcResponse`, `JsonRpcException`, `ServerContext`). The v0.1 workarounds (D-B5: replaced `tools/call` reading `ServerContext::tools()`, `barker.mcp-status` rewriting statuses, `toArray()` overrides on `Tool`, `withoutMiddleware(AddWwwAuthenticateHeader)` on the `Mcp::web()` route, `createContext()` bypassing Keystone `McpHooks`) go.
2. **Official UCP conformance suite** (owner): find it, run it locally against the workbench if possible, fix failures, add a documented script, composer command and optional CI job. Document what is blocked. No release tag.
3. **Known gaps if cheap** (owner): `outputSchema` admitting the error envelope (`capabilities_incompatible`); throttle keyed by platform on MCP; `BuyerResolver` running twice per REST request.

## Decisions

- **D-E1 (owner): own route, no `Mcp::web()`.** Barker registers `POST {mcp.web.route}` with the Laravel router and its own middleware (`barker.http:mcp`, `barker.identity`, `barker.throttle`), and `GET`/`DELETE` answering `405` with `Allow: POST` (MCP Streamable HTTP; what laravel/mcp does). laravel/mcp's route middleware (`ValidateOrigin`, `ReorderJsonAccept`, `ValidateMcpHeaders`, `AddWwwAuthenticateHeader`) never attach.
- **D-E2: the Keystone package definition no longer names a server.** `Package::make('barker')` drops `->server(BarkerServer::class)`, so Keystone's `registerMcpServer()` / `McpTools` never see Barker's server. `BarkerServer` extends `Laravel\Mcp\Server` directly, not Keystone's `Mcp\Server`, so `McpHooks` can never apply (Keystone is removing tool hooks anyway).
- **D-E3: the local (stdio) transport is removed** (`mcp.local.*` config keys go). It needed `Mcp::local()` (laravel/mcp's registrar and `StdioTransport`, neither on the contract list), ran without identity, throttle or signatures, and no UCP platform speaks stdio. No BC needed.
- **D-E4: `UcpHttpTransport implements Transport`.** `run()` feeds the raw body to the server and answers: `202` with no body for a notification; the recorded UCP failure's status and headers (`WWW-Authenticate`, `Retry-After`) for a protocol failure (401/403/409/422/424/429/503/500); otherwise by JSON-RPC code (`-32601` 404, `-32603` 500, any other error 400, a result 200). It echoes `Request-Id` and signs the response (RFC 9421, `Content-Digest`) when the called operation is in `signatures.responses` — MCP responses were never signed in v0.1. `stream()` runs the stream synchronously and answers the last message as JSON: Barker's methods never stream.
- **D-E5: a per-request `McpExchange` (scoped) carries what the transport needs** from `CallUcpTool`: the operation called and the protocol failure. It replaces the `barker.mcp_status` request attribute and the `barker.mcp-status` middleware.
- **D-E6: `barker.http:mcp` renders failures of the middleware inside it** (identity, throttle, an exception escaping the endpoint with `app.debug` on) as the JSON-RPC error (`{code, message, data}` with the request id, the UCP status and headers), which `McpStatus` did before.
- **D-E7: UCP operations are plain Barker classes.** `Mcp\Tools\UcpTool` (abstract) and its five subclasses no longer extend any laravel/mcp or Keystone class; `definition()` returns the tool entry (`name`, `title`, `description`, `inputSchema`, `outputSchema`, `annotations`). `Mcp\UcpTools` lists them in fixed order filtered by surface and finds one by name. The in-process `handle()` path (laravel/mcp's own `tools/call`) goes.
- **D-E8: `ListUcpTools` (`tools/list`) answers every listed tool in one page**, schemas exactly as `ToolSchemas` builds them from the vendored OpenRPC documents. A `cursor` is ignored (five tools at most).
- **D-E9: every `Laravel\Mcp\*` import lives in `src/Mcp/Adapter/`** (`BarkerServer`, `UcpHttpTransport`, `McpEndpoint`, `Methods/CallUcpTool`, `Methods/ListUcpTools`); an arch test enforces it. JSON-RPC error bodies Barker builds outside the adapter (`barker.http:mcp`) come from `Mcp\Support\RpcError`, which has no laravel/mcp import.
- **D-E10: canary tests pin exactly the laravel/mcp behaviour relied on**: `addMethod()` overrides a built-in; the `Transport` and `Method` signatures; `JsonRpcException` serialisation (`id`, `code`, `message`, `data`); `initialize` (legacy) and `server/discover` (2026-07-28) answered by the server with Barker's name, version and instructions; a notification produces no reply. Wire-level tests (`tests/Feature/Mcp`, `tests/Conformance`) stay the safety net.
- **D-E11: Origin check kept in Barker.** Dropping laravel/mcp's `ValidateOrigin` would drop DNS-rebinding protection; the endpoint refuses a request whose `Origin` is not absent, a loopback host, `app.url`'s origin, or in `mcp.web.allowed_origins` (`*` allows any) with 403 and a JSON-RPC `-32600`. `Mcp-Method`/`Mcp-Name` header matching (laravel/mcp's `ValidateMcpHeaders`) is not reimplemented: UCP does not use those headers.
- **D-E12: `outputSchema` admits the error envelope.** For `search_catalog`, `lookup_catalog`, `search_locations`, `lookup_locations` (whose OpenRPC result does not), `outputSchema` becomes `{type: object, anyOf: [<OpenRPC result>, <error_response>]}`; `get_product` already admits it. Business outcomes (`capabilities_incompatible`, `not_found`) are results per the UCP catalog MCP binding ("an application outcome, not a transport error"), so a strict client validating `structuredContent` must accept them. The inputSchema stays verbatim.
- **D-E13: throttle key on MCP.** With no token and no `UCP-Agent` header, `barker.throttle` keys a JSON-RPC body's `params.arguments.meta["ucp-agent"].profile` host before falling back to the IP.
- **D-E14: `BuyerResolver` once per request.** `ScopePolicy::buyer()` memoises `BuyerResolver::resolve()` per user object (`WeakMap`); `ScopePolicy` is scoped, so the memo is per request (Octane-safe).
- **D-E15: conformance suite.** The official suite is `github.com/Universal-Commerce-Protocol/conformance` (Python, `uv`, needs the sibling `python-sdk`). It is REST-only: it does not exercise the MCP binding. `bin/conformance` clones both at pinned commits under `build/conformance/` (gitignored), serves the workbench (`testbench serve`) with a conformance catalog, and runs the suites that apply (`core`, `shopping/catalog`, `common/identity_linking`). Network is needed to clone, to `uv sync` and for `test_discovery_urls` (it fetches every `spec`/`schema` URL in the profile). It is not part of `composer test`. Results are in `build.md`.

## Context

- **Product alignment:** UCP 2026-08-25 only (`Protocol::VERSION`), catalog and locations surfaces; no checkout/cart/order.
- **References:** see `references.md`.
- **Visuals:** none (no UI).

## Standards

| Key | Why |
| --- | --- |
| architecture/dependencies | laravel/mcp is a vendor library: wrap it behind Barker's own classes in one adapter namespace |
| architecture/container-bindings | `McpExchange` scoped (per request), transport per request |
| architecture/service-providers | Own route registration from config (`mcp.web.enabled === true`), alias removal |
| architecture/configuration | `mcp.local` removed, `mcp.web.allowed_origins` added, banners updated |
| http/routes | Protocol-fixed MCP route under config |
| errors/exceptions | UCP JSON-RPC error mapping, nothing leaks |
| testing/test-layers | Canary tests, wire tests, conformance |
| testing/arch-tests | Adapter confinement rule |
