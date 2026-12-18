# Build log

## Group 1: Foundation
Implemented by an implementer subagent; reviewed by the lead. Gate: phpstan 0, pint pass, type coverage 100 %, 217 tests.
Decisions taken (pending owner review): `->authorization(false)` on the Keystone package (no policies on a public protocol surface); framework 401/403/404/405/413/415/429/503 map to UCP codes `identity_required`/`forbidden`/`not_found`/`method_not_allowed`/`request_too_large`/`unsupported_media_type`/`rate_limited`/`unavailable`; extra config keys `search.default_limit`, `catalog.public_price_disclosure.{policy,description}`, `BARKER_SIGNING_KEY*`, `BARKER_LOCATIONS_JSON`, `BARKER_CURRENCIES`; brick/math narrowed to ^1.0 (Money uses `RoundingMode::HalfUp`).
Outside the file list: `Domains/Identity/Enums/UcpScope.php` (needed by the AC 4 check), `Support/StructuredFields/*` value classes, `tests/Unit/{Protocol,UcpSchema}Test.php`; removed placeholder `lang/en/messages.php`.
