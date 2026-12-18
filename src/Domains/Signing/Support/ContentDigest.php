<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Signing\Support;

use InvalidArgumentException;
use RefactorCircus\Barker\Exceptions\InvalidStructuredFieldException;
use RefactorCircus\Barker\Support\StructuredFields;
use RefactorCircus\Barker\Support\StructuredFields\ByteSequence;
use RefactorCircus\Barker\Support\StructuredFields\Item;

/**
 * RFC 9530 `Content-Digest`: a Dictionary of algorithm to Byte Sequence,
 * computed over the message content as sent. Barker knows `sha-256` and
 * `sha-512`; other algorithms are ignored.
 */
final class ContentDigest
{
    public const string SHA256 = 'sha-256';

    public const string SHA512 = 'sha-512';

    /**
     * The algorithms Barker checks, by their RFC 9530 key.
     *
     * @var array<string, string>
     */
    private const array ALGORITHMS = [
        self::SHA256 => 'sha256',
        self::SHA512 => 'sha512',
    ];

    /**
     * The header value for the body: `sha-256=:<base64>:`.
     */
    public static function create(string $body, string $algorithm = self::SHA256): string
    {
        $hash = self::ALGORITHMS[$algorithm] ?? throw new InvalidArgumentException("Unsupported digest algorithm [{$algorithm}].");

        return StructuredFields::serializeDictionary([$algorithm => new ByteSequence(hash($hash, $body, true))]);
    }

    /**
     * The digests of the known algorithms in the header, as raw bytes by
     * algorithm key. Unknown algorithms are left out.
     *
     * @return array<string, string>
     *
     * @throws InvalidStructuredFieldException when the header is not a Dictionary, or a known digest is not a Byte Sequence
     */
    public static function parse(string $header): array
    {
        $digests = [];

        foreach (StructuredFields::parseDictionary($header) as $algorithm => $member) {
            if (! isset(self::ALGORITHMS[$algorithm])) {
                continue;
            }

            if (! $member instanceof Item || ! $member->value instanceof ByteSequence) {
                throw new InvalidStructuredFieldException("The {$algorithm} digest is not a Byte Sequence.");
            }

            $digests[$algorithm] = $member->value->bytes;
        }

        return $digests;
    }

    /**
     * Whether the header matches the body: true when every known digest
     * matches, false when one does not (or the header is malformed), and
     * null when it carries no known algorithm, so the digest is unverified.
     */
    public static function verify(string $header, string $body): ?bool
    {
        try {
            $digests = self::parse($header);
        } catch (InvalidStructuredFieldException) {
            return false;
        }

        if ($digests === []) {
            return null;
        }

        foreach ($digests as $algorithm => $digest) {
            if (! hash_equals(hash(self::ALGORITHMS[$algorithm], $body, true), $digest)) {
                return false;
            }
        }

        return true;
    }
}
