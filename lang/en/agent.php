<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Agent negotiation
|--------------------------------------------------------------------------
|
| The `content` agents read when negotiation with their platform profile
| does not go through. The other negotiation errors (invalid_profile_url,
| profile_unreachable, version_unsupported, ...) read `barker::http`.
| Never name a class or internal detail.
|
*/

return [
    'capabilities_incompatible' => 'This platform profile shares no version of the capability this operation needs (:capability). Continue at the business\'s site instead.',
    'discovery_throttled' => 'Too many unknown platform profiles are being fetched right now. Retry after the time given.',
    'discovery_pending' => 'The platform profile is being fetched. Retry after the time given.',
];
