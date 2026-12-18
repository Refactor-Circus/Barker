<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Protocol error messages
|--------------------------------------------------------------------------
|
| The `content` of the UCP error envelope (and of MCP `error.data.content`)
| for each protocol error code. Agents read these, so they say what went
| wrong and what to do, and never name a class, file or internal detail.
|
*/

return [
    'invalid_profile_url' => 'The UCP-Agent header (or meta["ucp-agent"].profile) must name the platform profile as an absolute https URL.',
    'profile_unreachable' => 'The platform profile could not be fetched.',
    'profile_malformed' => 'The platform profile is not a valid UCP platform profile.',
    'version_unsupported' => 'This business supports UCP version :version only.',
    'profile_not_trusted' => 'This platform profile is not trusted by this business.',
    'signature_missing' => 'This business requires a signed request (RFC 9421 Signature and Signature-Input).',
    'signature_invalid' => 'The request signature could not be verified.',
    'key_not_found' => 'The signature names a key the platform profile does not publish.',
    'digest_mismatch' => 'The Content-Digest does not match the request body.',
    'algorithm_unsupported' => 'The signature uses an algorithm this business does not support.',
    'invalid_request' => 'The request is invalid.',
    'request_id_required' => 'The Request-Id header is required.',
    'unsupported_media_type' => 'The request body must be application/json.',
    'invalid_json' => 'The request body is not valid JSON.',
    'request_too_large' => 'The request asks for more than this business serves in one call.',
    'invalid_cursor' => 'The pagination cursor is invalid or belongs to another query.',
    'rate_limited' => 'Too many requests. Retry after the time given.',
    'unavailable' => 'The service is temporarily unavailable. Retry after the time given.',
    'not_found' => 'The requested resource was not found.',
    'forbidden' => 'This request is not allowed.',
    'method_not_allowed' => 'This method is not allowed here.',
    'identity_required' => 'This operation requires a linked buyer identity.',
    'insufficient_scope' => 'The access token lacks the scope this operation requires.',
    'internal_error' => 'An internal error occurred.',
];
