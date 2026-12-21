<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Signing key commands
|--------------------------------------------------------------------------
|
| What `barker:keys:generate` and `barker:keys:check` print for the
| operator. No line ever quotes private key material except the newly
| generated PEM itself.
|
*/

return [
    'generate' => [
        'invalid_type' => 'Unknown key type [:type]; use ec or ed25519.',
        'unavailable' => 'Ed25519 keys need ext-sodium; install it or use --type=ec.',
        'private_key' => 'Private key (store it as a secret; it is not written anywhere):',
        'kid' => 'kid: :kid',
        'config' => 'Add it to config/barker.php under signing.keys, e.g. with BARKER_SIGNING_KEY set to the PEM:',
    ],
    'check' => [
        'invalid' => 'The signing keys are misconfigured: :reason',
        'none' => 'No signing key is active; responses are not signed.',
        'unknown_age' => 'The active key :kid has no created_at, so its age is unknown.',
        'due' => 'The active key :kid was created :days days ago, more than signing.rotation_days (:limit). Rotate it.',
        'ok' => 'The active key :kid was created :days days ago (rotate after :limit).',
    ],
];
