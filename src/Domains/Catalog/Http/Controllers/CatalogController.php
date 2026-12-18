<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Http\Controllers;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RefactorCircus\Barker\Domains\Agent\Data\Negotiated;
use RefactorCircus\Barker\Domains\Agent\Support\Negotiator;
use RefactorCircus\Barker\Domains\Agent\Support\Operation;
use RefactorCircus\Barker\Domains\Catalog\Actions\GetProductAction;
use RefactorCircus\Barker\Domains\Catalog\Actions\LookupCatalogAction;
use RefactorCircus\Barker\Domains\Catalog\Actions\SearchCatalogAction;
use RefactorCircus\Barker\Domains\Catalog\Data\GetProductData;
use RefactorCircus\Barker\Domains\Catalog\Data\LookupCatalogData;
use RefactorCircus\Barker\Domains\Catalog\Data\SearchCatalogData;
use RefactorCircus\Barker\Domains\Identity\Data\Identity;
use RefactorCircus\Barker\Domains\Identity\Http\Middleware\ResolveIdentity;
use RefactorCircus\Barker\Domains\Identity\Support\ScopePolicy;
use RefactorCircus\Barker\Domains\Signing\Contracts\Signer;
use Symfony\Component\HttpFoundation\Response;

/**
 * The catalog's REST binding: `POST {prefix}/catalog/{search,lookup,product}`.
 *
 * The body becomes the operation's Data (a `ValidationException` answers
 * 400 through `barker.http`), the action runs with the negotiated request
 * and identity, and the JSON answers with `Cache-Control: private,
 * no-store` for a linked buyer (`private, no-cache` otherwise) and
 * `Vary: Authorization, UCP-Agent`. Responses of operations listed in
 * `signatures.responses` are signed.
 */
final readonly class CatalogController
{
    public function __construct(
        private Negotiator $negotiator,
        private ScopePolicy $scopes,
        private Signer $signer,
        private Repository $config,
    ) {}

    public function search(Request $request, SearchCatalogAction $action): Response
    {
        return $this->respond($request, Operation::SearchCatalog, fn (Negotiated $negotiated, ?Identity $identity, bool $token): array => $action->execute(
            SearchCatalogData::from($this->body($request)),
            $negotiated,
            $identity,
            $token,
        ));
    }

    public function lookup(Request $request, LookupCatalogAction $action): Response
    {
        return $this->respond($request, Operation::LookupCatalog, fn (Negotiated $negotiated, ?Identity $identity, bool $token): array => $action->execute(
            LookupCatalogData::from($this->body($request)),
            $negotiated,
            $identity,
            $token,
        ));
    }

    public function product(Request $request, GetProductAction $action): Response
    {
        return $this->respond($request, Operation::GetProduct, fn (Negotiated $negotiated, ?Identity $identity, bool $token): array => $action->execute(
            GetProductData::from($this->body($request)),
            $negotiated,
            $identity,
            $token,
        ));
    }

    /**
     * @param  Closure(Negotiated, ?Identity, bool): array<string, mixed>  $operation
     */
    private function respond(Request $request, Operation $operationId, Closure $operation): Response
    {
        $negotiated = Negotiator::negotiated($request) ?? $this->negotiator->unnegotiated($operationId);
        $identity = ResolveIdentity::identity($request);
        $body = $operation($negotiated, $identity, ResolveIdentity::tokenPresented($request));
        $linked = $this->scopes->buyer($identity, $operationId->scope()->value ?? '') !== null;

        $response = new JsonResponse($body, 200, [
            'Cache-Control' => $linked ? 'private, no-store' : 'private, no-cache',
            'Vary' => 'Authorization, UCP-Agent',
        ]);

        $signed = $this->config->get('barker.signatures.responses', []);

        if (is_array($signed) && in_array($operationId->value, $signed, true)) {
            return $this->signer->signResponse($response);
        }

        return $response;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function body(Request $request): array
    {
        return $request->json()->all();
    }
}
