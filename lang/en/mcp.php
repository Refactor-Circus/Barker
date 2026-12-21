<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| MCP
|--------------------------------------------------------------------------
|
| What MCP clients read about Barker's server: its instructions, each
| tool's title and description, and the `content` of MCP-only failures.
| Never name a class or internal detail.
|
*/

return [
    'instructions' => 'This server speaks the Universal Commerce Protocol (UCP) for this business: search and look up its catalog, read one product with its options, and find its physical locations. '
        .'Every call needs arguments.meta["ucp-agent"].profile, the https URL of your platform\'s UCP profile, and the operation\'s input under catalog (catalog tools) or location (location tools). '
        .'Answers are the UCP response objects, in structuredContent and as JSON text. Prices are integers in minor units of their currency. '
        .'A result whose ucp.status is "error" is a business outcome (not found, an incompatible capability) to act on; a JSON-RPC error is a protocol failure whose error.data carries the UCP code and content.',

    'tools' => [
        'search_catalog' => [
            'title' => 'Search the catalog',
            'description' => 'Search for products using query text, filters and pagination. Pass at least a query or a filter.',
        ],
        'lookup_catalog' => [
            'title' => 'Look up catalog items',
            'description' => 'Batch lookup of products or variants by identifier. Unknown identifiers are reported as not_found messages.',
        ],
        'get_product' => [
            'title' => 'Get a product',
            'description' => 'Retrieve complete product detail by identifier, with optional interactive option selection.',
        ],
        'search_locations' => [
            'title' => 'Search locations',
            'description' => 'Search for physical locations using query text, distance, the target served and structured filters. An empty location object browses every location.',
        ],
        'lookup_locations' => [
            'title' => 'Look up locations',
            'description' => 'Batch lookup of physical locations by identifier, optionally refined by distance, the target served and structured filters.',
        ],
    ],

    'argument_required' => 'The :argument argument is required and must be a JSON object.',

    'origin_not_allowed' => 'The request origin is not allowed.',
];
