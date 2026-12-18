<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Signing\Support;

use RefactorCircus\Barker\Domains\Signing\Contracts\KeyStore;
use RefactorCircus\Barker\Domains\Signing\Contracts\Signer;
use RefactorCircus\Barker\Domains\Signing\Data\SigningKey;
use RefactorCircus\Barker\Exceptions\InvalidSigningKeyException;
use RefactorCircus\Barker\Exceptions\InvalidStructuredFieldException;
use RefactorCircus\Barker\Support\StructuredFields;
use RefactorCircus\Barker\Support\StructuredFields\ByteSequence;
use RefactorCircus\Barker\Support\StructuredFields\InnerList;
use RefactorCircus\Barker\Support\StructuredFields\Item;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * RFC 9421 signing with the key store's active key. `created` is the
 * current time and `keyid` the key's thumbprint; `alg` is never sent, as
 * the verifier takes it from the JWK.
 */
final readonly class HttpMessageSigner implements Signer
{
    public function __construct(private KeyStore $keys) {}

    public function signResponse(Response $response): Response
    {
        $key = $this->keys->active();

        if ($key === null) {
            return $response;
        }

        $components = ['@status'];
        $body = $response->getContent();

        if (is_string($body) && $body !== '') {
            $response->headers->set('Content-Digest', ContentDigest::create($body));
            $components[] = 'content-digest';

            if ($response->headers->has('Content-Type')) {
                $components[] = 'content-type';
            }
        }

        $parameters = $this->signatureParameters($components, $key, []);

        $this->attach($response->headers, $parameters, $this->sign(SignatureBase::forResponse($response, $parameters), $key));

        return $response;
    }

    public function signRequest(Request $request, ?array $components = null, ?SigningKey $key = null, array $parameters = []): Request
    {
        $key ??= $this->activeKey();
        $body = (string) $request->getContent();

        if ($body !== '' && ! $request->headers->has('Content-Digest')) {
            $request->headers->set('Content-Digest', ContentDigest::create($body));
        }

        $signatureParameters = $this->signatureParameters(
            $components ?? HttpMessageVerifier::requiredRequestComponents($request, $body !== ''),
            $key,
            $parameters,
        );

        $this->attach($request->headers, $signatureParameters, $this->sign(SignatureBase::forRequest($request, $signatureParameters), $key));

        return $request;
    }

    public function sign(string $signatureBase, ?SigningKey $key = null): string
    {
        return ($key ?? $this->activeKey())->sign($signatureBase);
    }

    private function activeKey(): SigningKey
    {
        return $this->keys->active() ?? throw new InvalidSigningKeyException('No signing key is active: configure barker.signing.keys.');
    }

    /**
     * @param  list<string>  $components
     * @param  array<string, int|string|bool>  $overrides
     */
    private function signatureParameters(array $components, SigningKey $key, array $overrides): InnerList
    {
        return new InnerList(
            array_map(fn (string $component): Item => new Item($component), $components),
            [...['created' => now()->getTimestamp(), 'keyid' => $key->kid], ...$overrides],
        );
    }

    /**
     * Add the signature under the first free `sig{n}` label, keeping any
     * signatures already on the message.
     */
    private function attach(HeaderBag $headers, InnerList $parameters, string $signature): void
    {
        $inputs = $this->dictionary($headers, 'Signature-Input');
        $signatures = $this->dictionary($headers, 'Signature');
        $number = 1;

        while (isset($inputs['sig'.$number]) || isset($signatures['sig'.$number])) {
            $number++;
        }

        $inputs['sig'.$number] = $parameters;
        $signatures['sig'.$number] = new Item(new ByteSequence($signature));

        $headers->set('Signature-Input', StructuredFields::serializeDictionary($inputs));
        $headers->set('Signature', StructuredFields::serializeDictionary($signatures));
    }

    /**
     * @return array<string, Item|InnerList>
     */
    private function dictionary(HeaderBag $headers, string $name): array
    {
        $value = $headers->get($name);

        try {
            return $value === null || $value === '' ? [] : StructuredFields::parseDictionary($value);
        } catch (InvalidStructuredFieldException) {
            return [];
        }
    }
}
