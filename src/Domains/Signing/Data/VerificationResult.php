<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Signing\Data;

use RefactorCircus\Barker\Exceptions\ProtocolErrorException;

/**
 * What the verifier found on a message: a verified signature (and its
 * `keyid`), no signature at all, or the UCP code of the first failure.
 *
 * The verifier only reports. The caller applies `signatures.inbound`:
 * an unsigned result passes under `optional`, and `toException()` gives
 * the protocol error for a failure.
 */
final readonly class VerificationResult
{
    public const string SIGNATURE_MISSING = 'signature_missing';

    public const string SIGNATURE_INVALID = 'signature_invalid';

    public const string KEY_NOT_FOUND = 'key_not_found';

    public const string ALGORITHM_UNSUPPORTED = 'algorithm_unsupported';

    public const string DIGEST_MISMATCH = 'digest_mismatch';

    /**
     * @param  bool  $verified  at least one signature verified
     * @param  bool  $signed  the message carried `Signature` / `Signature-Input`
     * @param  string|null  $code  the UCP code of the first failure, when not verified and signed (or required)
     * @param  string|null  $keyId  the `keyid` of the verified signature
     * @param  bool  $unknownKeyId  a signature named a `keyid` the given keys lack: refetch the profile once and retry
     */
    private function __construct(
        public bool $verified,
        public bool $signed,
        public ?string $code = null,
        public ?string $keyId = null,
        public bool $unknownKeyId = false,
    ) {}

    public static function verified(string $keyId): self
    {
        return new self(true, true, keyId: $keyId);
    }

    /**
     * No signature on the message, and none required.
     */
    public static function unsigned(): self
    {
        return new self(false, false);
    }

    public static function failed(string $code, bool $unknownKeyId = false, bool $signed = true): self
    {
        return new self(false, $signed, $code, unknownKeyId: $unknownKeyId);
    }

    /**
     * The protocol error for a failure, or null when there is none.
     */
    public function toException(): ?ProtocolErrorException
    {
        return match ($this->code) {
            self::SIGNATURE_MISSING => ProtocolErrorException::signatureMissing(),
            self::SIGNATURE_INVALID => ProtocolErrorException::signatureInvalid(),
            self::KEY_NOT_FOUND => ProtocolErrorException::keyNotFound(),
            self::ALGORITHM_UNSUPPORTED => ProtocolErrorException::algorithmUnsupported(),
            self::DIGEST_MISMATCH => ProtocolErrorException::digestMismatch(),
            default => null,
        };
    }
}
