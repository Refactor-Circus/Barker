# Protocol notes: UCP 2026-08-25 wire facts used by v0.1

These notes come from reading the published source at tag `v2026-08-25` (https://github.com/Universal-Commerce-Protocol/ucp, commit `87dd4b1f`), the `docs/specification/**` pages and `source/**` schemas, on 2026-12-18. The schemas and service documents are vendored, unmodified, under `tests/Fixtures/ucp/2026-08-25/`. Where these notes and the draft (`<host-app>/docs/agent/product/parity/new-packages/ucp/`, rev. 2) differ, these notes win, and `shape.md` "Corrections to the draft" lists each difference.

Schema `$id`s are `https://ucp.dev/schemas/...` (unversioned). Refs between schemas are relative. A validator maps the prefix `https://ucp.dev/schemas/` to `tests/Fixtures/ucp/2026-08-25/schemas/`. The `ucp_request` keyword (`omit` | `optional` | `required`, or a per-operation map) annotates request requirements and is ignored by a JSON Schema validator. Catalog requests and responses have separate `$defs`, so catalog validation needs no `ucp_request` resolution.

## Profiles

- **Business profile** at `/.well-known/ucp`. It validates against `profile.json#/$defs/business_schema`.
  - Top level: `{ucp (required), keys? (JWK Set)}`.
  - `ucp`: `version` (`^\d{4}-\d{2}-\d{2}$`, required), `services` (required), `payment_handlers` (required), `capabilities?`, `supported_versions?`. `services` and `payment_handlers` MUST be present even when empty.
  - Registries are objects keyed by a reverse-domain name; each value is an **array** of entries `{version, spec?, schema?, id?, config?}`.
  - Service entries add `transport` (`rest|mcp|a2a|embedded`) and `endpoint` (https, no trailing slash).
  - Business capability entries MUST declare `schema`.
  - Every `dev.ucp.*` entry carries version D when `ucp.version` is D.
- **Hosting:** HTTPS; no 3xx; `Cache-Control` MUST include `public` and `max-age >= 60`, and MUST NOT include `private`, `no-store` or `no-cache`; `ETag` or `Last-Modified` SHOULD be sent. A profile holds no per-session data.
- **`keys[]`**:
  - EC entries: `{kid, kty:"EC", crv:"P-256", x, y, use?:"sig", alg?:"ES256"}`. OKP entries: `{kid, kty:"OKP", crv:"Ed25519", x, use?, alg?:"EdDSA"}`.
  - Private members (`d`, …) are forbidden.
  - `kid` is opaque. It MUST be the RFC 7638 thumbprint only for `web-bot-auth` keys. Barker uses the thumbprint for every key, which satisfies both.
  - Verifiers MUST NOT reject a key set because it holds unknown `kty`/`crv`/`alg`; such keys are simply unusable.
  - Skip keys with `use:"enc"`, or whose `key_ops` lacks `verify`.
- **Platform profile:** `profile.json#/$defs/platform_schema`. The business reads `ucp.version`, `ucp.capabilities` (name => `[{version, spec, schema, extends?, config?}]`) and `keys[]`.
- **`supported_versions`:** `{version: profileUri}` for older versions. When omitted, only `version` is supported. Never advertise a non-date version.

## Platform identity

- **REST:** `UCP-Agent: profile="https://..."`, an RFC 8941 **Dictionary**. Its `profile` member is a String (quoted) holding an https URL. The OpenAPI marks `UCP-Agent` and `Request-Id` `required: true` on every operation.
- **MCP:** `params.arguments.meta["ucp-agent"].profile`, not `params._meta`. `params.arguments.meta["idempotency-key"]` is optional (for mutating operations, not used in v0.1).
- **Fetching** (overview, "Fetching"):
  - Reject non-https URLs.
  - Never follow 3xx.
  - Use connect and response timeouts.
  - Cache with a TTL floor of 60 s regardless of `Cache-Control`.
  - Reject special-use IPs (RFC 6890), validating the resolved address (DNS rebinding).
  - Bound the body, at no less than 128 KiB.
  - Keep a discovery budget: LRU cache, global fetch rate limit, backoff, optional async discovery (503 with `Retry-After`).
  - Keep a registry of pre-approved platforms; registry hits skip the budget. Unlisted platforms answer `profile_not_trusted` (403).
  - On an unknown `kid`, force-refresh **once**, never more than once per TTL floor per origin.
  - A fetch or validation failure rejects the request.

## Negotiation

1. The platform `ucp.version` must equal the business `version` or be a key of `supported_versions`. Otherwise answer `version_unsupported`.
2. **Intersection** (capabilities):
   1. For each business capability whose name the platform also lists, take the versions present in both arrays. Keep the highest; drop the capability if there are none.
   2. Remove any capability with `extends` whose parents are all absent.
   3. Repeat until stable.
3. If the operation's capability is absent from the intersection, the answer is `capabilities_incompatible`: **HTTP 200**, or an MCP **result**, with body `{ucp:{version, status:"error", capabilities:{}}, messages:[{type:"error", code:"capabilities_incompatible", content, severity:"unrecoverable"}], continue_url?}`.
4. **Response `ucp`:** `{version, capabilities: {name: [{version}]}}`, listing only the negotiated capabilities relevant to the operation. Map form, not an array. `status` defaults to `success`.

## Errors

- `error_response.json` is `{ucp:{version, status:"error", ...}, messages:[>=1], continue_url?}`, with `additionalProperties:false`.
- Barker uses this envelope for every non-2xx REST body. The overview also shows flat `{code, content, continue_url}` bodies for negotiation errors; Barker deliberately uses the schema'd envelope (D-B8).

| Code | REST | MCP |
|---|---|---|
| `invalid_profile_url` | 400 | -32001 |
| `profile_unreachable` | 424 | -32001 |
| `profile_malformed` | 422 | -32001 |
| `version_unsupported` | 422 | -32001 |
| `capabilities_incompatible` | 200 | result |
| `profile_not_trusted` | 403 | -32000 |
| `signature_missing` | 401 | -32000 |
| `signature_invalid` | 401 | -32000 |
| `key_not_found` | 401 | -32000 |
| `digest_mismatch` | 400 | -32600 |
| `algorithm_unsupported` | 400 | -32600 |
| 401 / 403 / 409 / 429 / 503 | as is | -32000 |
| 500 | 500 | -32603 |
| invalid params (incl. catalog `request_too_large`) | 400 | -32602 |

- **MCP error shape:** `{"jsonrpc":"2.0","id":…,"error":{"code":-32001,"message":"…","data":{"code":"version_unsupported","content":"…","continue_url":"…"}}}`.
- 429 and 503 carry `Retry-After` (REST) or `error.data.retry_after` (MCP).
- Over Streamable HTTP the business MUST return the matching HTTP status alongside the JSON-RPC error.

## Messages, actions, policies

- **Messages** (`message.json`):
  - `error`: `{type, code, content, severity}`. Severity is `recoverable | requires_buyer_input | requires_buyer_review | unrecoverable`.
  - `warning`: `{type, code, content, presentation?: notice|disclosure, url?, image_url?}`.
  - `info`: `{type, content, code?}`.
  - All three take optional `path` (RFC 9535, relative to the response root) and `content_type` (`plain|markdown`).
- **Actions:** `{ "<reverse-dns type>": [{id, config?}] }`. Ids are unique; the key is omitted when nothing is outstanding. An action type is emitted only while its declaring extension is active.
- **Policies:** `[{type (reverse-dns), description:{plain|markdown|html}, applies_to?: [jsonpath], url?}]`. A required display is a `warning` with `presentation:"disclosure"`, `code` equal to the policy type, and `path`.

## Signatures (RFC 9421 + RFC 9530)

- ES256 verification is mandatory. EdDSA and ES384 are optional. The algorithm comes from the JWK (`kty`/`crv`); `alg` is **not** a `Signature-Input` parameter. ECDSA signatures are raw fixed-width `r||s`.
- `created` is optional for default UCP signatures. There is no mandated window, label or tag.
  - Signatures with a `tag` other than `web-bot-auth` are skipped.
  - `web-bot-auth` signatures need `created`, `expires`, a thumbprint `keyid`, and the `Signature-Agent` header, which v0.1 does not support: they are skipped.
  - Barker rejects signatures that carry an `expires` in the past, or a `created` more than `barker.signatures.max_skew` (300 s) in the future.
- **Request covered components:**
  - always `@method`, `@authority`, `@path`;
  - `@query` when the request has a query;
  - `ucp-agent`, `signature-agent` and `idempotency-key`, each when the header is present;
  - `content-digest` and `content-type` when there is a body.
  - A signature missing a required component is skipped (pseudocode `coverage_insufficient`, reported as `signature_invalid`).
- **Response covered components:** `@status`, plus `content-digest` and `content-type` when there is a body.
- **`Content-Digest`:** `sha-256=:<base64(sha256(raw body))>:`, required with a body. A mismatch answers `digest_mismatch`.
- **Verification order per signature:**
  1. Find `keyid` among the profile's signature-capable keys; otherwise `key_not_found` (after one forced refresh).
  2. Check the algorithm is supported; otherwise `algorithm_unsupported`.
  3. Check coverage.
  4. Check the digest.
  5. Build the signature base.
  6. Verify; otherwise `signature_invalid`.

  The request is rejected only when every signature is skipped or fails.
- A verified signature satisfies identity binding for that profile.
- **Rotation:** add the new key, sign with it, keep the old key published for at least 7 days, then remove it. Rotate every 90 days (SHOULD). On compromise, remove the key immediately.

## Identity linking

- **Capability** `dev.ucp.common.identity_linking`. Its schema is `.../schemas/common/identity_linking.json`. The business `config.scopes` is **required** (an object, possibly empty).
  - Each key matches `^[a-z](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9_-]*[a-z0-9_])?)+:[a-z][a-z0-9_]*$`.
  - Each value is a policy object, `{}` meaning "user auth required".
  - `config.providers` is optional and MUST NOT list the business's own AS.
- Listing a scope gates its operations behind a user token. Linking "upgrades, does not gate" otherwise. Well-known catalog scopes are `dev.ucp.shopping.catalog.search:read` and `dev.ucp.shopping.catalog.lookup:read`.
- **Token validation** happens on every request: `iss`, `aud` (this resource), `exp`, scopes, `client_id` (RFC 9068 §4). Revoked tokens are rejected.
- **`identity_required`** answers 401.
  - `WWW-Authenticate: Bearer realm="<issuer>"`, plus `error="invalid_token"` when a bad token was presented. Omit `error` when there is no token. `resource_metadata` is SHOULD.
  - The body message severity is `requires_buyer_review` in the spec's examples.
- **`insufficient_scope`** answers 403: `WWW-Authenticate: Bearer realm, error="insufficient_scope", scope="<full required set>", resource_metadata`.
- **`identity_optional`** is an info message on successful responses.

## Catalog (service `dev.ucp.shopping`)

| REST | operationId / MCP tool | Request `$def` | Response `$def` | Capability |
|---|---|---|---|---|
| `POST /catalog/search` | `search_catalog` | `catalog_search.json#/$defs/search_request` | `search_response` | `dev.ucp.shopping.catalog.search` |
| `POST /catalog/lookup` | `lookup_catalog` | `catalog_lookup.json#/$defs/lookup_request` | `lookup_response` | `dev.ucp.shopping.catalog.lookup` |
| `POST /catalog/product` | `get_product` | `catalog_lookup.json#/$defs/get_product_request` | `get_product_response` or `error_response` | `dev.ucp.shopping.catalog.lookup` |

- **MCP arguments:** `{meta:{"ucp-agent":{profile}}, catalog:{…}}`. The result is `structuredContent` plus `content[0].text`. Business outcomes, including `not_found`, are results.
- **Search:**
  - Inputs: `query`, `filters` (`categories[]` OR-matched against `categories[].value`; `price{min,max}` in minor units of `context.currency`; open), `pagination{cursor, limit}` (default limit 10, the business may cap), `context`, `signals`, `attribution`.
  - At least one of `query`, a filter, or an extension input is required; otherwise 400.
  - Response: `{ucp, products[], pagination?{has_next_page, cursor (iff next), total_count?}, messages?, actions?, policies?}`. An empty result has no messages.
- **Lookup:**
  - `ids[]` (minItems 1). Product ids and variant ids MUST be supported; SKUs are optional.
  - Deduplicate; a product is returned once. Over the cap is 400 `request_too_large` / `-32602`. Filters apply after resolution.
  - Each variant carries `inputs[{id, match}]`, where `match` is `exact | featured | <other>`. One featured variant per product.
  - Unknown ids return 200 with an optional info `not_found` message whose content is the id.
- **get_product:**
  - Inputs: `{id, selected?[{name,label,id?}], preferences?[], filters?, context?}`.
  - A variant id puts that variant first and overrides `selected`. A product id returns the featured variant plus the matching variants.
  - Relaxation drops options from the **end** of `preferences`.
  - `product.selected` is present when the product has options. `options[].values[]` carry `available` and `exists`.
  - An unknown id answers HTTP 200 `{ucp{status:"error"}, messages:[{type:"error", code:"not_found", severity:"unrecoverable"}]}`.
- **Product:**
  - `{id, title, description{plain|html|markdown}, price_range{min,max}, variants[>=1]}`, plus optional `handle`, `url`, `categories[{value, taxonomy?}]`, `list_price_range`, `media[{type,url,alt_text?}]`, `options[{name, values[{label,id?}]}]`, `tags[]` and `metadata` (vendor data).
- **Variant:**
  - `{id, title, description, price{amount int minor units, currency ^[A-Z]{3}$}}`, plus optional `sku`, `list_price`, `availability{available?, status?: in_stock|backorder|preorder|out_of_stock|discontinued}`, `options[{name,label}]` and `metadata`.
- **Scopes:** `dev.ucp.shopping.catalog.{search|lookup}:read`. Catalog responses SHOULD NOT be reused across sessions without revalidation.

## Locations (service `dev.ucp.common`)

| REST | operationId / MCP tool | Capability |
|---|---|---|
| `POST /locations/search` | `search_locations` | `dev.ucp.common.location.search` |
| `POST /locations/lookup` | `lookup_locations` | `dev.ucp.common.location.lookup` |

- **Schemas:** `common/location_search.json`, `common/location_lookup.json` (`#/$defs/search_request|search_response|lookup_request|lookup_response`).
- **MCP arguments:** `{meta, location:{…}}`. Service documents are at `services/common/{rest.openapi.json, mcp.openrpc.json}`.
- **Search:**
  - All inputs are optional; `{}` is a valid bounded browse.
  - `distance{center{latitude,longitude}, max metres}` is inclusive and unrounded; reject a `max` the business cannot honour.
  - `serves` holds exactly one of `point`, `address` or an extension key; an empty or multi-entry `serves` is invalid, and so is an unsupported target.
  - `filters.hours.open_at` is an RFC 3339 instant, evaluated in each location's `timezone`.
  - `filters.amenities[]`: exact keys, AND.
  - `filters.items[]`: every item must be available there.
  - An unsupported filter is rejected (400).
  - Constraints combine with AND and are never derived from context, signals or IP.
  - Response: `{ucp, locations[], pagination?, messages?}`.
- **Lookup:**
  - `{ids[], distance?, serves?, filters?}`; deduplicate.
  - Each result carries `inputs:[{id}]`.
  - An unknown id gets an info `not_found`.
  - **Over the cap:** process the first N distinct ids and add the info message `batch_limit_applied`. This is not an error.
- **Location:**
  - `{id, name}` required, plus optional `address` (postal address), `geo{latitude,longitude}`, `amenities{key:{description (non-empty)}}`, `hours[{day, opens "HH:MM", closes}]`, `exception_hours[{valid_from, valid_through, title?, opens?, closes?}]` and `timezone` (required with hours).
  - `closes < opens` wraps past midnight, and `00:00-23:59` means all day.
