<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Identity linking
|--------------------------------------------------------------------------
|
| What agents and buyers read about Barker's OAuth scopes and protected
| resources (shown on consent screens and in RFC 9728 metadata), and the
| `content` of the identity errors. Never name a class or internal detail.
|
*/

return [
    'scopes' => [
        'CatalogSearch' => 'Search the catalog with your account\'s prices and availability.',
        'CatalogLookup' => 'Look up products with your account\'s prices and availability.',
    ],

    'resources' => [
        'barker-rest' => 'UCP REST API',
        'barker-mcp' => 'UCP MCP server',
    ],

    'invalid_token' => 'The access token is invalid, expired, revoked or not issued for this endpoint. Link the buyer\'s account again.',
    'identity_required' => 'This operation requires a linked buyer account. Link the buyer\'s account and retry with its access token.',
    'insufficient_scope' => 'The access token lacks the scope this operation requires. Ask the buyer to grant it.',
];
