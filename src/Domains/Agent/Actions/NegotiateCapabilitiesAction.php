<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Agent\Actions;

use Illuminate\Contracts\Config\Repository;
use RefactorCircus\Barker\Domains\Agent\Data\NegotiateCapabilitiesData;
use RefactorCircus\Barker\Domains\Agent\Data\Negotiated;
use RefactorCircus\Barker\Domains\Agent\Events\CapabilitiesNegotiatedActionEvent;
use RefactorCircus\Barker\Domains\Agent\Events\CapabilitiesNegotiatingActionEvent;
use RefactorCircus\Barker\Domains\Agent\Events\CapabilitiesNegotiatingFailedActionEvent;
use RefactorCircus\Barker\Domains\Agent\Support\BusinessCapabilities;
use RefactorCircus\Barker\Domains\Agent\Support\CapabilityIntersection;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use RefactorCircus\Barker\Protocol;
use RefactorCircus\Keystone\Actions\Action;
use Throwable;

/**
 * Version and capability negotiation with a platform profile:
 *
 * - a platform `ucp.version` other than `Protocol::VERSION` answers 422
 *   `version_unsupported`, naming the supported version;
 * - the business capabilities are intersected with the platform's
 *   (`CapabilityIntersection`).
 *
 * The result says whether the operation can run (`compatible()`); when it
 * cannot, the caller answers `incompatibleBody()` (REST 200, MCP result).
 * A read action: no events, no transaction.
 */
final class NegotiateCapabilitiesAction extends Action
{
    public function __construct(
        private readonly BusinessCapabilities $business,
        private readonly Repository $config,
    ) {}

    /**
     * @throws ProtocolErrorException `version_unsupported`
     */
    protected function handle(NegotiateCapabilitiesData $data): Negotiated
    {
        CapabilitiesNegotiatingActionEvent::dispatch($data);

        try {
            $response = $this->negotiate($data);
        } catch (Throwable $exception) {
            CapabilitiesNegotiatingFailedActionEvent::dispatch($exception, $data);

            throw $exception;
        }

        CapabilitiesNegotiatedActionEvent::dispatch($data, $response);

        return $response;
    }

    /**
     * @throws ProtocolErrorException `version_unsupported`
     */
    private function negotiate(NegotiateCapabilitiesData $data): Negotiated
    {
        if ($data->platform->version !== Protocol::VERSION) {
            throw ProtocolErrorException::versionUnsupported()->withContinueUrl($this->continueUrl());
        }

        return new Negotiated(
            Protocol::VERSION,
            CapabilityIntersection::intersect($this->business->versions(), $data->platform->capabilities),
            $data->operation,
            $this->continueUrl(),
            $data->platform->uri,
        );
    }

    /**
     * Where the buyer continues when the agent cannot: `continue_urls.catalog`,
     * else `app.url`.
     */
    public function continueUrl(): ?string
    {
        foreach (['barker.continue_urls.catalog', 'app.url'] as $key) {
            $url = $this->config->get($key);

            if (is_string($url) && $url !== '') {
                return $url;
            }
        }

        return null;
    }
}
