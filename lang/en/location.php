<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Locations
|--------------------------------------------------------------------------
|
| The `content` agents read about location search and lookup requests.
| Never name a class or internal detail.
|
*/

return [
    'body_object' => 'The request body must be a JSON object.',
    'serves_one_target' => 'serves must hold exactly one target: point or address.',
    'serves_unsupported' => 'The serves target [:target] is not supported here; use point or address.',
    'serves_address' => 'serves.address needs a non-empty address_country, address_region or postal_code.',
    'filter_unsupported' => 'The filter [:filter] is not supported here; the supported filters are amenities, hours and items.',
    'open_at' => 'filters.hours.open_at must be an RFC 3339 date-time with Z or a numeric offset.',
    'batch_limit_applied' => 'Processed the first :max of :total distinct identifiers; :skipped identifier(s) were not processed.',
];
