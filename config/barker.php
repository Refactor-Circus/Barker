<?php

declare(strict_types=1);

use RefactorCircus\Barker\Domains\Catalog\Events\CatalogLookedUpActionEvent;
use RefactorCircus\Barker\Domains\Catalog\Events\CatalogSearchedActionEvent;
use RefactorCircus\Barker\Domains\Catalog\Events\ProductShownActionEvent;
use RefactorCircus\Barker\Domains\Location\Events\LocationsLookedUpActionEvent;
use RefactorCircus\Barker\Domains\Location\Events\LocationsSearchedActionEvent;

return [

    /*
    |--------------------------------------------------------------------------
    | Discovery
    |--------------------------------------------------------------------------
    |
    | The business profile served at /.well-known/ucp, at the host root
    | whatever the route prefix is (RFC 8615). It lists the services,
    | capabilities and signing keys an agent negotiates against, and holds no
    | per-session data, so it is public and cacheable.
    |
    | enabled: Serve the profile. Off, agents cannot discover the shop.
    | max_age: Seconds agents may cache it (`Cache-Control: public,
    |          max-age`). UCP requires at least 60; boot fails below that.
    |          Keep it short enough that a key rotation propagates.
    |
    */

    'discovery' => [
        'enabled' => filter_var(env('BARKER_DISCOVERY_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'max_age' => (int) env('BARKER_DISCOVERY_MAX_AGE', 300),
    ],

    /*
    |--------------------------------------------------------------------------
    | REST Routes
    |--------------------------------------------------------------------------
    |
    | The UCP REST binding: POST {prefix}/catalog/{search,lookup,product} and
    | POST {prefix}/locations/{search,lookup}. The paths after the prefix are
    | fixed by the protocol; the prefix is the `endpoint` the profile
    | advertises, and must be https in production (boot fails otherwise).
    |
    | These routes are PUBLIC BY DESIGN: UCP catalog and location reads need
    | no account. Do not add `auth:api`. Protection comes from the middleware
    | below: `barker.http` (JSON, Request-Id, the UCP error envelope),
    | `barker.identity` (validates a bearer token when one is sent, for
    | personalised pricing and gated scopes), `barker.throttle` (rate limits
    | per principal, profile host and IP) and `barker.negotiate` (UCP-Agent,
    | profile fetch, version, signatures, capabilities). Keep all four.
    |
    */

    'routes' => [
        'enabled' => filter_var(env('BARKER_ROUTES_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'prefix' => env('BARKER_ROUTES_PREFIX', 'ucp'),
        'middleware' => ['barker.http', 'barker.identity', 'barker.throttle', 'barker.negotiate'],
    ],

    /*
    |--------------------------------------------------------------------------
    | MCP Server
    |--------------------------------------------------------------------------
    |
    | The UCP MCP binding: the tools search_catalog, lookup_catalog,
    | get_product, search_locations and lookup_locations over Streamable
    | HTTP at `web.route`, which the profile advertises as the MCP endpoint
    | and which must be https in production. Barker serves the route itself
    | (POST, plus GET/DELETE answering 405), through laravel/mcp's public
    | contracts only; there is no stdio transport.
    |
    | Like the REST routes, the web server is PUBLIC BY DESIGN: do not add
    | `auth:api`. `barker.http:mcp` maps every failure to the UCP JSON-RPC
    | error and its HTTP status, `barker.identity` validates a bearer token
    | when one is sent and `barker.throttle` rate limits. Negotiation runs
    | inside each tools/call from `arguments.meta["ucp-agent"]`.
    |
    | allowed_origins: Browser origins allowed to call the endpoint besides
    |                  app.url's and loopback hosts (DNS-rebinding guard);
    |                  `*` allows any. Requests without `Origin` (servers,
    |                  agents) always pass.
    |
    | Neither surface serves Keen history: Barker has no `keen.history`
    | keys, registers no history route and lists no history tool. Both are
    | public, for outside agents and platforms, and the tool list is the
    | protocol's own. The siblings serve their history on their own APIs.
    |
    */

    'mcp' => [
        'web' => [
            'enabled' => filter_var(env('BARKER_MCP_WEB_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
            'route' => env('BARKER_MCP_ROUTE', 'ucp/mcp'),
            'middleware' => ['barker.http:mcp', 'barker.identity', 'barker.throttle'],
            'allowed_origins' => [],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | HTTP
    |--------------------------------------------------------------------------
    |
    | require_request_id: REST requests must send `Request-Id`, as the UCP
    |                     OpenAPI requires; without it they answer 400
    |                     invalid_request. Every response echoes it. Turn
    |                     off only for clients you control.
    |
    */

    'http' => [
        'require_request_id' => filter_var(env('BARKER_REQUIRE_REQUEST_ID', true), FILTER_VALIDATE_BOOLEAN),
    ],

    /*
    |--------------------------------------------------------------------------
    | Agent Negotiation
    |--------------------------------------------------------------------------
    |
    | How Barker identifies and trusts the calling platform from its
    | `UCP-Agent` profile URL, and how it fetches that profile. Fetches are
    | SSRF-safe: https only, every resolved address outside private and
    | special-purpose ranges, pinned, no redirects, no proxy, bounded size.
    |
    | required:             Refuse requests without UCP-Agent (400
    |                       invalid_profile_url). Off, they continue as an
    |                       unnegotiated caller.
    | trust:                `allow_all` accepts any well-formed profile;
    |                       `allowlist` accepts only `trusted_profiles` (403
    |                       profile_not_trusted otherwise).
    | trusted_profiles:     Profile URIs that are pre-approved. They skip the
    |                       discovery budget.
    | max_profile_bytes:    Largest profile body read (at least 128 KiB).
    | max_ttl:              Longest a fetched profile is cached, in seconds;
    |                       the floor is 60 whatever the profile says.
    | cache_size:           Profiles kept, least recently used evicted.
    | discovery_per_minute: Uncached fetches allowed per minute across all
    |                       platforms; past it, 503 discovery_throttled.
    | async_discovery:      Fetch unknown profiles on the queue and answer
    |                       503 with Retry-After: 2 meanwhile.
    | cache_store:          The cache store for profiles, budget and
    |                       backoff; null for the default store.
    |
    */

    'agent' => [
        'required' => filter_var(env('BARKER_AGENT_REQUIRED', true), FILTER_VALIDATE_BOOLEAN),
        'trust' => env('BARKER_AGENT_TRUST', 'allow_all'),
        'trusted_profiles' => [],
        'max_profile_bytes' => (int) env('BARKER_AGENT_MAX_PROFILE_BYTES', 1_048_576),
        'max_ttl' => (int) env('BARKER_AGENT_MAX_TTL', 300),
        'cache_size' => (int) env('BARKER_AGENT_CACHE_SIZE', 1000),
        'discovery_per_minute' => (int) env('BARKER_AGENT_DISCOVERY_PER_MINUTE', 60),
        'async_discovery' => filter_var(env('BARKER_AGENT_ASYNC_DISCOVERY', false), FILTER_VALIDATE_BOOLEAN),
        'cache_store' => env('BARKER_AGENT_CACHE_STORE'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Inbound and Response Signatures
    |--------------------------------------------------------------------------
    |
    | RFC 9421 HTTP Message Signatures with RFC 9530 Content-Digest.
    |
    | inbound:   `off` ignores signatures; `optional` verifies any signature
    |            sent against the platform profile's keys and refuses a bad
    |            one; `required` also refuses unsigned requests (401
    |            signature_missing). A verified signature binds the request
    |            to its profile.
    | responses: Operations whose responses Barker signs with its active
    |            key, e.g. ['search_catalog']. None by default.
    | max_skew:  Seconds a signature's `created` may lie in the future.
    |
    */

    'signatures' => [
        'inbound' => env('BARKER_SIGNATURES_INBOUND', 'optional'),
        'responses' => [],
        'max_skew' => (int) env('BARKER_SIGNATURES_MAX_SKEW', 300),
    ],

    /*
    |--------------------------------------------------------------------------
    | Signing Keys
    |--------------------------------------------------------------------------
    |
    | The business's own keys, published in the profile's `keys` (public
    | parts only) and used to sign responses. Each entry is
    | `{pem?|path?, status: active|retiring, created_at?}`; `pem` wins over
    | `path`. EC P-256 (ES256) keys always work; Ed25519 (EdDSA) needs
    | ext-sodium. At most one key may be `active` (boot fails otherwise).
    | Generate one with `php artisan barker:keys:generate`; never commit it.
    |
    | Rotation: add the new key as `active` and mark the old one `retiring`;
    | keep it published at least max(7 days, discovery.max_age +
    | agent.max_ttl), then remove it. On compromise, remove it at once.
    |
    | rotation_days: `barker:keys:check` warns when the active key is older.
    |
    */

    'signing' => [
        'keys' => env('BARKER_SIGNING_KEY') === null && env('BARKER_SIGNING_KEY_PATH') === null ? [] : [
            [
                'pem' => env('BARKER_SIGNING_KEY'),
                'path' => env('BARKER_SIGNING_KEY_PATH'),
                'status' => 'active',
                'created_at' => env('BARKER_SIGNING_KEY_CREATED_AT'),
            ],
            // ['path' => storage_path('barker/old.pem'), 'status' => 'retiring', 'created_at' => '2026-01-01'],
        ],
        'rotation_days' => (int) env('BARKER_SIGNING_ROTATION_DAYS', 90),
    ],

    /*
    |--------------------------------------------------------------------------
    | Identity
    |--------------------------------------------------------------------------
    |
    | How a bearer token on a protocol request becomes a buyer. Requests
    | without one stay public; an invalid one answers 401 identity_required.
    |
    | guards:                With Guardian off, the guards tried for the
    |                        token, whose `tokenCan` gives the scopes.
    | user_provider:         With Guardian on, the auth provider that turns
    |                        the token's `sub` into a user; null uses the
    |                        `api` guard's provider.
    | audience.enforce:      Require the token's `aud` to name this
    |                        resource (RFC 8707). Keep it on.
    | personalization.scopes: When a token earns account prices:
    |                        `any_ucp` (any UCP scope), `operation` (the
    |                        operation's own scope) or `none` (any valid
    |                        token).
    | optional_message:      Tell public callers, with an info
    |                        identity_optional message, that linking an
    |                        account may change prices.
    | binding.mode:          When a token is sent without a verified
    |                        signature, check its client against the
    |                        profile: `registered` refuses mapped clients
    |                        whose profile differs, `strict` also refuses
    |                        unmapped clients, `off` skips the check.
    | binding.clients:       client_id => list of profile URIs or hosts.
    |
    */

    'identity' => [
        'guards' => ['api'],
        'user_provider' => env('BARKER_IDENTITY_USER_PROVIDER'),
        'audience' => [
            'enforce' => filter_var(env('BARKER_IDENTITY_AUDIENCE_ENFORCE', true), FILTER_VALIDATE_BOOLEAN),
        ],
        'personalization' => [
            'scopes' => env('BARKER_IDENTITY_PERSONALIZATION_SCOPES', 'any_ucp'),
        ],
        'optional_message' => filter_var(env('BARKER_IDENTITY_OPTIONAL_MESSAGE', true), FILTER_VALIDATE_BOOLEAN),
        'binding' => [
            'mode' => env('BARKER_IDENTITY_BINDING_MODE', 'registered'),
            'clients' => [],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Identity Linking
    |--------------------------------------------------------------------------
    |
    | The dev.ucp.common.identity_linking capability: agents link a buyer's
    | account through OAuth (Guardian's authorization server) to get account
    | prices and availability.
    |
    | enabled:   Advertise the capability.
    | scopes:    Scopes that GATE their operations behind a user token,
    |            scope => policy object (`[]` means "user auth required"),
    |            e.g. ['dev.ucp.shopping.catalog.search:read' => []]. Empty
    |            by default: linking upgrades prices, it does not gate. Only
    |            scopes Barker serves are accepted (boot fails otherwise).
    | providers: Other authorization servers to advertise; never list this
    |            app's own.
    |
    */

    'identity_linking' => [
        'enabled' => filter_var(env('BARKER_IDENTITY_LINKING_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'scopes' => [],
        'providers' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Catalog
    |--------------------------------------------------------------------------
    |
    | enabled:                 Serve catalog search, lookup and product,
    |                          and advertise their capabilities.
    | taxonomy:                The `taxonomy` of every category value.
    | public_price_disclosure: Attach a disclosure policy to public prices
    |                          (a `warning` with presentation "disclosure"
    |                          per priced variant, plus one `policies[]`
    |                          entry of type {namespace}.policy.{policy}).
    |                          `description` overrides the translated text.
    |
    */

    'catalog' => [
        'enabled' => filter_var(env('BARKER_CATALOG_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'taxonomy' => env('BARKER_CATALOG_TAXONOMY', 'merchant'),
        'public_price_disclosure' => [
            'enabled' => filter_var(env('BARKER_PUBLIC_PRICE_DISCLOSURE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            'policy' => env('BARKER_PUBLIC_PRICE_DISCLOSURE_POLICY', 'public_pricing'),
            'description' => null,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Pricing
    |--------------------------------------------------------------------------
    |
    | provider: Who prices variants for a linked buyer: `null` (no account
    |           prices; linked buyers see items as unpriced), `polycart`
    |           (Polycart's price resolver; needs polycart.enabled) or a
    |           class implementing Catalog\Contracts\PriceProvider. A
    |           binding of your own wins over this. Pricing fails closed:
    |           a provider failure answers 503, never public prices.
    |
    */

    'pricing' => [
        'provider' => env('BARKER_PRICING_PROVIDER', 'null'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Default Currency
    |--------------------------------------------------------------------------
    |
    | The ISO 4217 currency prices and price filters assume when the request
    | names none in `context.currency`.
    |
    */

    'currency' => env('BARKER_CURRENCY', 'USD'),

    /*
    |--------------------------------------------------------------------------
    | Currencies
    |--------------------------------------------------------------------------
    |
    | Every currency the catalog prices in (BARKER_CURRENCIES, comma
    | separated). A price filter in another currency is ignored with a
    | warning. Barker never converts.
    |
    */

    'currencies' => array_values(array_filter(array_map('trim', explode(',', (string) env('BARKER_CURRENCIES', 'USD'))))),

    /*
    |--------------------------------------------------------------------------
    | Limits
    |--------------------------------------------------------------------------
    |
    | per_minute:        Requests per minute per principal, else profile
    |                    host, else IP (barker.throttle); 429 rate_limited
    |                    past it.
    | page_size_max:     Largest search page an agent may ask for.
    | lookup_ids:        Most ids one catalog lookup takes (400
    |                    request_too_large past it).
    | location_ids:      Most distinct ids one location lookup processes;
    |                    the rest are dropped with batch_limit_applied.
    | location_radius_m: Largest location search radius, in metres.
    |
    */

    'limits' => [
        'per_minute' => (int) env('BARKER_LIMITS_PER_MINUTE', 120),
        'page_size_max' => (int) env('BARKER_LIMITS_PAGE_SIZE_MAX', 50),
        'lookup_ids' => (int) env('BARKER_LIMITS_LOOKUP_IDS', 10),
        'location_ids' => (int) env('BARKER_LIMITS_LOCATION_IDS', 50),
        'location_radius_m' => (int) env('BARKER_LIMITS_LOCATION_RADIUS_M', 1_000_000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Search
    |--------------------------------------------------------------------------
    |
    | default_limit: Page size when the request gives none.
    | max_page:      No cursor is issued past this page.
    | read_ahead:    Keep reading source pages until a page of visible,
    |                priced, filtered products is full: at most `max_pages`
    |                source pages and `max_seconds` seconds per request.
    |
    */

    'search' => [
        'default_limit' => (int) env('BARKER_SEARCH_DEFAULT_LIMIT', 10),
        'max_page' => (int) env('BARKER_SEARCH_MAX_PAGE', 100),
        'read_ahead' => [
            'enabled' => filter_var(env('BARKER_SEARCH_READ_AHEAD_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
            'max_pages' => (int) env('BARKER_SEARCH_READ_AHEAD_MAX_PAGES', 10),
            'max_seconds' => (int) env('BARKER_SEARCH_READ_AHEAD_MAX_SECONDS', 5),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Locations
    |--------------------------------------------------------------------------
    |
    | enabled: Serve location search and lookup. The capabilities are
    |          advertised only while the location source has a location.
    | list:    The locations the default ConfigLocationSource serves, in the
    |          UCP location shape ({id, name, address?, geo?, amenities?,
    |          hours?, exception_hours?, timezone?}); BARKER_LOCATIONS_JSON
    |          holds them as JSON. Malformed entries are dropped with a
    |          warning. Bind your own LocationSource to read them elsewhere.
    |
    */

    'locations' => [
        'enabled' => filter_var(env('BARKER_LOCATIONS_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'list' => (array) json_decode((string) env('BARKER_LOCATIONS_JSON', '[]'), true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Continue URLs
    |--------------------------------------------------------------------------
    |
    | Where an agent sends the buyer when it cannot finish in band (the
    | `continue_url` of capabilities_incompatible and similar answers).
    |
    | catalog: The shop's catalog page; null uses app.url.
    |
    */

    'continue_urls' => [
        'catalog' => env('BARKER_CONTINUE_URL_CATALOG'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Errors
    |--------------------------------------------------------------------------
    |
    | retry_after: The Retry-After, in seconds, of 503 answers when a pricing,
    |              availability or catalog dependency fails.
    |
    */

    'errors' => [
        'retry_after' => (int) env('BARKER_ERRORS_RETRY_AFTER', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Extensions
    |--------------------------------------------------------------------------
    |
    | Vendor data Barker adds to catalog responses under the reverse-domain
    | namespace, e.g. metadata["com.example.pricing"].
    |
    | namespace:        Your reverse domain; null derives it from app.url's
    |                   host (shop.example.com gives com.example.shop). Boot
    |                   fails when it is not reverse-domain shaped while the
    |                   catalog is on.
    | pricing:          Say where each price came from and when.
    | quantity_pricing: Unit prices at requested quantities for linked
    |                   buyers.
    | inventory:        Stock per location for linked buyers.
    | configuration:    Questions an item needs answered before ordering.
    |
    */

    'extensions' => [
        'namespace' => env('BARKER_EXTENSIONS_NAMESPACE'),
        'pricing' => [
            'enabled' => filter_var(env('BARKER_EXTENSIONS_PRICING_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        ],
        'quantity_pricing' => [
            'enabled' => filter_var(env('BARKER_EXTENSIONS_QUANTITY_PRICING_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        ],
        'inventory' => [
            'enabled' => filter_var(env('BARKER_EXTENSIONS_INVENTORY_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        ],
        'configuration' => [
            'enabled' => filter_var(env('BARKER_EXTENSIONS_CONFIGURATION_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Showroom Integration
    |--------------------------------------------------------------------------
    |
    | Serve the catalog from refactor-circus/showroom. Off by default because
    | the attribute codes are yours to choose: enabling it without `title`
    | and `price` fails at boot.
    |
    | published_only:  Serve published products only.
    | attributes:      The Showroom attribute codes for each field. `price`
    |                  and `compare_at_price` hold [{amount, currency}].
    | external_source: The external-id source whose ids match as aliases
    |                  in lookup.
    |
    */

    'showroom' => [
        'enabled' => filter_var(env('BARKER_SHOWROOM_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'published_only' => filter_var(env('BARKER_SHOWROOM_PUBLISHED_ONLY', true), FILTER_VALIDATE_BOOLEAN),
        'attributes' => [
            'title' => env('BARKER_SHOWROOM_TITLE_ATTRIBUTE'),
            'description' => env('BARKER_SHOWROOM_DESCRIPTION_ATTRIBUTE'),
            'price' => env('BARKER_SHOWROOM_PRICE_ATTRIBUTE'),
            'compare_at_price' => env('BARKER_SHOWROOM_COMPARE_AT_PRICE_ATTRIBUTE'),
        ],
        'external_source' => env('BARKER_SHOWROOM_EXTERNAL_SOURCE'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Polycart Integration
    |--------------------------------------------------------------------------
    |
    | Price linked buyers through refactor-circus/polycart's price resolver,
    | with an unsaved cart of `cart_type`. Off by default; enabling it
    | without `cart_type` fails at boot. Select it with
    | pricing.provider = polycart.
    |
    */

    'polycart' => [
        'enabled' => filter_var(env('BARKER_POLYCART_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'cart_type' => env('BARKER_POLYCART_CART_TYPE'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Roster Integration
    |--------------------------------------------------------------------------
    |
    | Resolve a linked buyer's account from refactor-circus/roster: the
    | user's current organization and its link for `source`, whose
    | external id becomes the account id. Off by default; enabling it
    | without `source` fails at boot.
    |
    */

    'roster' => [
        'enabled' => filter_var(env('BARKER_ROSTER_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'source' => env('BARKER_ROSTER_SOURCE'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Guardian Integration
    |--------------------------------------------------------------------------
    |
    | Identity linking through refactor-circus/guardian: Barker registers
    | its UCP scopes and its REST and MCP endpoints as protected resources,
    | and validates bearer tokens with Guardian's verifier (issuer,
    | audience, expiry, revocation). Off, tokens go through
    | `identity.guards` instead.
    |
    */

    'guardian' => [
        'enabled' => filter_var(env('BARKER_GUARDIAN_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
    ],

    /*
    |--------------------------------------------------------------------------
    | Cortex Integration
    |--------------------------------------------------------------------------
    |
    | Reserved. Barker v0.1 does not offer its MCP server to Cortex agents.
    |
    */

    'cortex' => [
        'enabled' => filter_var(env('BARKER_CORTEX_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    ],

    /*
    |--------------------------------------------------------------------------
    | Auditing
    |--------------------------------------------------------------------------
    |
    | refactor-circus/keen, the suite's audit log, records each agent
    | platform profile Barker fetches from its own address. Catalog and
    | location requests only read, so they are never recorded.
    |
    | enabled: On by default (BARKER_AUDIT_ENABLED). Off, Keen records nothing
    |          of Barker's. With Laravel Pennant this is only the starting
    |          value of the `barker.keen` flag, which then decides, for
    |          everyone.
    |
    */

    'audit' => [
        'enabled' => filter_var(env('BARKER_AUDIT_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
    ],

    /*
    |--------------------------------------------------------------------------
    | Spotlight
    |--------------------------------------------------------------------------
    |
    | refactor-circus/spotlight, the suite's analytics, tracks these events
    | for signed-in users when it is installed. Without it, nothing reads
    | this section.
    |
    | enabled: On by default (BARKER_SPOTLIGHT_ENABLED). With Laravel Pennant
    |          this is only the starting value of `barker.spotlight`.
    | events:  The events to track, by class, and the name of each in your
    |          analytics. Each stores the keys of its models and its enums,
    |          numbers and booleans, never text. Remove a line to stop
    |          tracking it, or add any other event of Barker's, such as a
    |          failed one (`...FailedActionEvent`). `spotlight.events` in
    |          Spotlight's own config wins over this list.
    |
    */

    'spotlight' => [
        'enabled' => filter_var(env('BARKER_SPOTLIGHT_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'events' => [
            CatalogSearchedActionEvent::class => 'Barker Catalog Searched',
            CatalogLookedUpActionEvent::class => 'Catalog Looked Up',
            ProductShownActionEvent::class => 'Product Viewed',
            LocationsSearchedActionEvent::class => 'Locations Searched',
            LocationsLookedUpActionEvent::class => 'Locations Looked Up',
        ],
    ],

];
