<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Agent\Support;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use RefactorCircus\Barker\Domains\Agent\Actions\NegotiateCapabilitiesAction;
use RefactorCircus\Barker\Domains\Agent\Actions\ResolvePlatformAction;
use RefactorCircus\Barker\Domains\Agent\Data\NegotiateCapabilitiesData;
use RefactorCircus\Barker\Domains\Agent\Data\Negotiated;
use RefactorCircus\Barker\Domains\Agent\Data\PlatformProfile;
use RefactorCircus\Barker\Domains\Agent\Data\ResolvePlatformData;
use RefactorCircus\Barker\Domains\Identity\Contracts\AgentBinding;
use RefactorCircus\Barker\Domains\Identity\Http\Middleware\ResolveIdentity;
use RefactorCircus\Barker\Domains\Signing\Contracts\Verifier;
use RefactorCircus\Barker\Domains\Signing\Support\ContentDigest;
use RefactorCircus\Barker\Exceptions\InvalidConfigurationException;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use RefactorCircus\Barker\Protocol;

/**
 * Negotiation of one protocol request, shared by both transports. REST's
 * `barker.negotiate` passes the `UCP-Agent` profile, MCP's `tools/call`
 * the `meta["ucp-agent"].profile`, each already checked by `AgentHeader`:
 *
 * 1. no profile: 400 `invalid_profile_url` while `agent.required` is on,
 *    else an unnegotiated caller (the business's own capabilities);
 * 2. resolve the platform (`ResolvePlatformAction`);
 * 3. check the version (`NegotiateCapabilitiesAction`);
 * 4. check `Content-Digest` and the signatures against the profile's keys
 *    per `signatures.inbound` (`off` checks the digest only); an unknown
 *    `keyid` refetches the profile once (per origin per 60 s) and retries;
 * 5. identity binding: a bearer token with no verified signature must be
 *    bound to the profile (`AgentBinding`), else 403 `profile_not_trusted`;
 * 6. set the request attributes `barker.platform`, `barker.negotiated` and
 *    `barker.signature_verified`, and the scoped container instances.
 *
 * The result may be incompatible: the caller answers `incompatibleBody()`
 * then, without running the operation.
 */
final readonly class Negotiator
{
    public const string PLATFORM = 'barker.platform';

    public const string NEGOTIATED = 'barker.negotiated';

    public const string SIGNATURE_VERIFIED = 'barker.signature_verified';

    public const string OFF = 'off';

    public const string OPTIONAL = 'optional';

    public const string REQUIRED = 'required';

    public function __construct(
        private ResolvePlatformAction $resolve,
        private NegotiateCapabilitiesAction $negotiate,
        private Verifier $verifier,
        private ProfileCache $cache,
        private AgentBinding $binding,
        private BusinessCapabilities $business,
        private Repository $config,
        private Container $container,
    ) {}

    /**
     * @throws ProtocolErrorException
     * @throws InvalidConfigurationException on an unknown `signatures.inbound`
     */
    public function negotiate(Request $request, ?string $profileUri, Operation $operation): Negotiated
    {
        if ($profileUri === null) {
            if ($this->agentRequired()) {
                throw ProtocolErrorException::invalidProfileUrl();
            }

            return $this->remember($request, null, $this->unnegotiated($operation), false);
        }

        $platform = $this->resolve->execute(new ResolvePlatformData($profileUri));
        $negotiated = $this->negotiateWith($platform, $operation);
        $verified = false;

        if ($this->inboundMode() === self::OFF) {
            $this->assertDigest($request);
        } else {
            $required = $this->inboundMode() === self::REQUIRED;
            $result = $this->verifier->verify($request, $platform->keys, null, $required);

            if (! $result->verified && $result->unknownKeyId && $this->cache->refreshOnce($profileUri)) {
                $platform = $this->resolve->execute(new ResolvePlatformData($profileUri, refresh: true));
                $negotiated = $this->negotiateWith($platform, $operation);
                $result = $this->verifier->verify($request, $platform->keys, null, $required);
            }

            $exception = $result->verified ? null : $result->toException();

            if ($exception !== null) {
                throw $exception;
            }

            $verified = $result->verified;
        }

        $identity = ResolveIdentity::identity($request);

        if ($identity !== null && ! $verified && ! $this->binding->allows($identity, $profileUri)) {
            throw ProtocolErrorException::profileNotTrusted();
        }

        return $this->remember($request, $platform, $negotiated, $verified);
    }

    /**
     * The negotiated request of the current request, if any.
     */
    public static function negotiated(Request $request): ?Negotiated
    {
        $negotiated = $request->attributes->get(self::NEGOTIATED);

        return $negotiated instanceof Negotiated ? $negotiated : null;
    }

    /**
     * The platform profile of the current request, if one was negotiated.
     */
    public static function platform(Request $request): ?PlatformProfile
    {
        $platform = $request->attributes->get(self::PLATFORM);

        return $platform instanceof PlatformProfile ? $platform : null;
    }

    /**
     * Whether a request signature verified against the platform's keys.
     */
    public static function signatureVerified(Request $request): bool
    {
        return $request->attributes->get(self::SIGNATURE_VERIFIED) === true;
    }

    /**
     * The business's own capabilities standing in for an unnegotiated
     * caller: each at its highest version.
     */
    public function unnegotiated(Operation $operation): Negotiated
    {
        $capabilities = [];

        foreach ($this->business->versions() as $name => $entries) {
            $versions = array_column($entries, 'version');
            usort($versions, strcmp(...));

            if ($versions !== []) {
                $capabilities[$name] = $versions[count($versions) - 1];
            }
        }

        return new Negotiated(Protocol::VERSION, $capabilities, $operation, $this->negotiate->continueUrl());
    }

    private function negotiateWith(PlatformProfile $platform, Operation $operation): Negotiated
    {
        return $this->negotiate->execute(new NegotiateCapabilitiesData($platform, $operation));
    }

    /**
     * With signatures off, only a `Content-Digest` sent with a body is
     * checked.
     *
     * @throws ProtocolErrorException `digest_mismatch`
     */
    private function assertDigest(Request $request): void
    {
        $header = (string) $request->headers->get('Content-Digest');
        $body = (string) $request->getContent();

        if ($header !== '' && $body !== '' && ContentDigest::verify($header, $body) === false) {
            throw ProtocolErrorException::digestMismatch();
        }
    }

    private function remember(Request $request, ?PlatformProfile $platform, Negotiated $negotiated, bool $verified): Negotiated
    {
        $request->attributes->set(self::NEGOTIATED, $negotiated);
        $request->attributes->set(self::SIGNATURE_VERIFIED, $verified);
        $this->container->instance(self::NEGOTIATED, $negotiated);

        if ($platform !== null) {
            $request->attributes->set(self::PLATFORM, $platform);
            $this->container->instance(self::PLATFORM, $platform);
        }

        return $negotiated;
    }

    private function agentRequired(): bool
    {
        $value = $this->config->get('barker.agent.required', true);

        return is_bool($value) ? $value : (filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true);
    }

    /**
     * @return self::OFF|self::OPTIONAL|self::REQUIRED
     *
     * @throws InvalidConfigurationException
     */
    private function inboundMode(): string
    {
        return match ($this->config->get('barker.signatures.inbound', self::OPTIONAL)) {
            null, '', self::OPTIONAL => self::OPTIONAL,
            self::OFF => self::OFF,
            self::REQUIRED => self::REQUIRED,
            default => throw InvalidConfigurationException::forKey(
                'barker.signatures.inbound',
                sprintf('use %s, %s or %s.', self::OFF, self::OPTIONAL, self::REQUIRED),
            ),
        };
    }
}
