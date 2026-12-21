<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Signing\Contracts;

use RefactorCircus\Barker\Domains\Signing\Data\SigningKey;
use RefactorCircus\Barker\Exceptions\InvalidSigningKeyException;

/**
 * The business's own signing keys. The default reads `barker.signing.keys`;
 * bind your own to keep keys in a vault or KMS.
 */
interface KeyStore
{
    /**
     * Every usable key, the active one first: what the profile publishes
     * in `keys`.
     *
     * @return list<SigningKey>
     *
     * @throws InvalidSigningKeyException when more than one key is active
     */
    public function published(): array;

    /**
     * The key that signs, or null when none is active.
     *
     * @throws InvalidSigningKeyException when more than one key is active
     */
    public function active(): ?SigningKey;
}
