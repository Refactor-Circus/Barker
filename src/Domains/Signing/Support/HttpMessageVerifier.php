<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Signing\Support;

use Closure;
use OpenSSLAsymmetricKey;
use RefactorCircus\Barker\Domains\Signing\Contracts\Verifier;
use RefactorCircus\Barker\Domains\Signing\Data\VerificationResult;
use RefactorCircus\Barker\Domains\Signing\Exceptions\InvalidSignatureBaseException;
use RefactorCircus\Barker\Exceptions\InvalidStructuredFieldException;
use RefactorCircus\Barker\Support\StructuredFields;
use RefactorCircus\Barker\Support\StructuredFields\ByteSequence;
use RefactorCircus\Barker\Support\StructuredFields\InnerList;
use RefactorCircus\Barker\Support\StructuredFields\Item;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * RFC 9421 verification under UCP's rules.
 *
 * A body with a `Content-Digest` is checked first (`digest_mismatch`).
 * Then each signature, in `Signature-Input` order:
 *
 * 1. a signature with a `tag` (`web-bot-auth` included) is skipped;
 * 2. its `keyid` must name a signature-capable JWK (`key_not_found`);
 * 3. the JWK must give ES256, or EdDSA with sodium (`algorithm_unsupported`);
 * 4. it must cover the required components, not have expired, not be
 *    created more than `signatures.max_skew` seconds ahead, and not cover
 *    a digest that carried only unknown algorithms;
 * 5. the signature base must build and the signature verify.
 *
 * Skips and failures in 1, 4 and 5 are `signature_invalid`. The message
 * passes when one signature verifies; otherwise the result carries the
 * first signature's failure.
 */
final readonly class HttpMessageVerifier implements Verifier
{
    /**
     * Request fields a signature must cover whenever the request has them.
     *
     * @var list<string>
     */
    public const array CONDITIONAL_FIELDS = ['ucp-agent', 'signature-agent', 'idempotency-key'];

    /**
     * The components a request signature must cover: `@method`,
     * `@authority` and `@path`; `@query` with a query; each conditional
     * field that is present; `content-digest` and `content-type` with a
     * body.
     *
     * @return list<string>
     */
    public static function requiredRequestComponents(Request $request, bool $hasBody): array
    {
        $components = ['@method', '@authority', '@path'];

        if ((SignatureBase::rawQuery($request) ?? '') !== '') {
            $components[] = '@query';
        }

        foreach (self::CONDITIONAL_FIELDS as $field) {
            if ($request->headers->has($field)) {
                $components[] = $field;
            }
        }

        if ($hasBody) {
            $components[] = 'content-digest';
            $components[] = 'content-type';
        }

        return $components;
    }

    public function verify(Request $request, array $jwks, ?string $body = null, bool $required = false): VerificationResult
    {
        $body ??= (string) $request->getContent();

        return $this->verifyMessage(
            $request->headers,
            $body,
            $jwks,
            $required,
            self::requiredRequestComponents($request, $body !== ''),
            fn (InnerList $parameters): string => SignatureBase::forRequest($request, $parameters),
        );
    }

    public function verifyResponse(Response $response, array $jwks, bool $required = true): VerificationResult
    {
        $body = $response->getContent();
        $body = is_string($body) ? $body : '';
        $components = ['@status'];

        if ($body !== '') {
            $components[] = 'content-digest';

            if ($response->headers->has('Content-Type')) {
                $components[] = 'content-type';
            }
        }

        return $this->verifyMessage(
            $response->headers,
            $body,
            $jwks,
            $required,
            $components,
            fn (InnerList $parameters): string => SignatureBase::forResponse($response, $parameters),
        );
    }

    /**
     * Whether the raw signature verifies over the base with the JWK: a
     * fixed-width `r||s` for ES256, 64 bytes for EdDSA.
     *
     * @param  array<array-key, mixed>  $jwk
     */
    public function verifySignature(string $signatureBase, string $signature, array $jwk): bool
    {
        $algorithm = Jwk::algorithm($jwk);
        $key = Jwk::verificationKey($jwk);

        if ($algorithm === Jwk::ES256 && $key instanceof OpenSSLAsymmetricKey) {
            $der = strlen($signature) === 64 ? EcdsaSignature::toDer($signature) : null;

            return $der !== null && openssl_verify($signatureBase, $der, $key, OPENSSL_ALGO_SHA256) === 1;
        }

        if ($algorithm === Jwk::EDDSA && is_string($key) && strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES) {
            return sodium_crypto_sign_verify_detached($signature, $signatureBase, $key);
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $jwks
     * @param  list<string>  $requiredComponents
     * @param  Closure(InnerList): string  $signatureBase
     */
    private function verifyMessage(HeaderBag $headers, string $body, array $jwks, bool $required, array $requiredComponents, Closure $signatureBase): VerificationResult
    {
        $digestHeader = (string) $headers->get('Content-Digest');
        $digestUnverified = false;

        if ($body !== '' && $digestHeader !== '') {
            $digest = ContentDigest::verify($digestHeader, $body);

            if ($digest === false) {
                return VerificationResult::failed(VerificationResult::DIGEST_MISMATCH);
            }

            $digestUnverified = $digest === null;
        }

        $inputHeader = (string) $headers->get('Signature-Input');
        $signatureHeader = (string) $headers->get('Signature');

        if ($inputHeader === '' && $signatureHeader === '') {
            return $required
                ? VerificationResult::failed(VerificationResult::SIGNATURE_MISSING, signed: false)
                : VerificationResult::unsigned();
        }

        try {
            $inputs = StructuredFields::parseDictionary($inputHeader);
            $signatures = StructuredFields::parseDictionary($signatureHeader);
        } catch (InvalidStructuredFieldException) {
            return VerificationResult::failed(VerificationResult::SIGNATURE_INVALID);
        }

        $firstFailure = null;
        $unknownKeyId = false;

        foreach ($inputs as $label => $parameters) {
            $failure = $this->check($parameters, $signatures[$label] ?? null, $jwks, $requiredComponents, $digestUnverified, $signatureBase);

            if ($failure === null && $parameters instanceof InnerList && is_string($keyId = $parameters->parameter('keyid'))) {
                return VerificationResult::verified($keyId);
            }

            $firstFailure ??= $failure;
            $unknownKeyId = $unknownKeyId || $failure === VerificationResult::KEY_NOT_FOUND;
        }

        return VerificationResult::failed($firstFailure ?? VerificationResult::SIGNATURE_INVALID, $unknownKeyId);
    }

    /**
     * The failure code of one signature, or null when it verifies.
     *
     * @param  list<array<string, mixed>>  $jwks
     * @param  list<string>  $requiredComponents
     * @param  Closure(InnerList): string  $signatureBase
     */
    private function check(
        Item|InnerList $parameters,
        Item|InnerList|null $signature,
        array $jwks,
        array $requiredComponents,
        bool $digestUnverified,
        Closure $signatureBase,
    ): ?string {
        if (! $parameters instanceof InnerList || ! $signature instanceof Item || ! $signature->value instanceof ByteSequence) {
            return VerificationResult::SIGNATURE_INVALID;
        }

        $keyId = $parameters->parameter('keyid');

        if ($parameters->parameter('tag') !== null || ! is_string($keyId)) {
            return VerificationResult::SIGNATURE_INVALID;
        }

        $jwk = $this->findKey($jwks, $keyId);

        if ($jwk === null) {
            return VerificationResult::KEY_NOT_FOUND;
        }

        if (Jwk::algorithm($jwk) === null) {
            return VerificationResult::ALGORITHM_UNSUPPORTED;
        }

        $covered = array_values(array_filter(array_map(fn (Item $item): mixed => $item->value, $parameters->items), is_string(...)));

        if (array_diff($requiredComponents, $covered) !== []
            || ! $this->isTimely($parameters)
            || ($digestUnverified && in_array('content-digest', $covered, true))) {
            return VerificationResult::SIGNATURE_INVALID;
        }

        try {
            $base = $signatureBase($parameters);
        } catch (InvalidSignatureBaseException) {
            return VerificationResult::SIGNATURE_INVALID;
        }

        return $this->verifySignature($base, $signature->value->bytes, $jwk) ? null : VerificationResult::SIGNATURE_INVALID;
    }

    /**
     * The first signature-capable JWK with the `kid`.
     *
     * @param  list<array<string, mixed>>  $jwks
     * @return array<string, mixed>|null
     */
    private function findKey(array $jwks, string $keyId): ?array
    {
        foreach ($jwks as $jwk) {
            if (($jwk['kid'] ?? null) === $keyId && Jwk::canVerify($jwk)) {
                return $jwk;
            }
        }

        return null;
    }

    /**
     * An `expires` in the past, or a `created` more than `max_skew`
     * seconds in the future, fails the signature; both are optional.
     */
    private function isTimely(InnerList $parameters): bool
    {
        $now = now()->getTimestamp();
        $created = $parameters->parameter('created');
        $expires = $parameters->parameter('expires');

        if ($created !== null && (! is_int($created) || $created > $now + (int) config('barker.signatures.max_skew', 300))) {
            return false;
        }

        return $expires === null || (is_int($expires) && $expires >= $now);
    }
}
