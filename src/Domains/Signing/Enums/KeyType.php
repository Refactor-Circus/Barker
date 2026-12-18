<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Signing\Enums;

use RefactorCircus\Barker\Domains\Signing\Support\Jwk;

/**
 * The signing key types Barker supports, by their `--type` token.
 */
enum KeyType: string
{
    case Ec = 'ec';
    case Ed25519 = 'ed25519';

    /**
     * The JWS algorithm the key signs with.
     */
    public function algorithm(): string
    {
        return match ($this) {
            self::Ec => Jwk::ES256,
            self::Ed25519 => Jwk::EDDSA,
        };
    }

    /**
     * Whether this PHP can use the key type: Ed25519 needs ext-sodium.
     */
    public function isAvailable(): bool
    {
        return $this === self::Ec || extension_loaded('sodium');
    }
}
