<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Catalog
|--------------------------------------------------------------------------
|
| The `content` of the catalog's messages, errors and policies, read by
| agents and often shown to buyers. Say what happened and what to do; never
| name a class or internal detail.
|
*/

return [
    'search_input_required' => 'A search needs a query or at least one filter.',
    'invalid_quantities' => 'The requested quantities must be one to three distinct whole numbers from 1 to 10,000.',
    'not_found' => 'Product not found: :id',
    'product_unpriced' => 'This product has no price available to this caller. Continue at the business\'s site, or link the buyer\'s account to see account prices.',
    'pricing_unavailable' => 'Product :id is carried by this business, but no price is available to this caller. Do not treat it as unavailable.',
    'pricing_unavailable_error' => 'Prices are temporarily unavailable. Retry after the time given.',
    'availability_unavailable' => 'Availability is temporarily unavailable. Retry after the time given.',
    'catalog_unavailable' => 'The catalog is temporarily unavailable. Retry after the time given.',
    'identity_optional' => 'Linking the buyer\'s account may show account prices and availability.',
    'filter_currency_assumed' => 'No context.currency was given, so the price filter was applied in :currency.',
    'filter_ignored' => 'The price filter was ignored: this business does not price in :currency.',
    'quantity_pricing_requires_account' => 'Quantity pricing needs a linked buyer account.',
    'configuration_review' => 'Product :id needs configuration before it can be ordered. Review its questions with the buyer.',
    'public_price_disclosure' => 'Public price. Account prices may differ; the final price is confirmed at checkout.',
];
