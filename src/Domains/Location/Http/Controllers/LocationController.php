<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Location\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use RefactorCircus\Barker\Domains\Agent\Data\Negotiated;
use RefactorCircus\Barker\Domains\Agent\Support\Negotiator;
use RefactorCircus\Barker\Domains\Location\Actions\LookupLocationsAction;
use RefactorCircus\Barker\Domains\Location\Actions\SearchLocationsAction;
use RefactorCircus\Barker\Domains\Location\Data\LookupLocationsData;
use RefactorCircus\Barker\Domains\Location\Data\SearchLocationsData;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;

/**
 * `POST {prefix}/locations/search` and `POST {prefix}/locations/lookup`.
 *
 * The body is read as sent, before any input trimming, so lookup echoes
 * each id exactly. Location answers are provisional and must be
 * revalidated: `Cache-Control: private, no-cache`.
 */
final class LocationController
{
    /**
     * @throws ValidationException
     * @throws ProtocolErrorException
     */
    public function search(Request $request, SearchLocationsAction $action): JsonResponse
    {
        return $this->respond($action->execute(SearchLocationsData::from($this->body($request)), $this->negotiated($request)));
    }

    /**
     * @throws ValidationException
     * @throws ProtocolErrorException
     */
    public function lookup(Request $request, LookupLocationsAction $action): JsonResponse
    {
        return $this->respond($action->execute(LookupLocationsData::from($this->body($request)), $this->negotiated($request)));
    }

    /**
     * @return array<array-key, mixed>
     */
    private function body(Request $request): array
    {
        $content = (string) $request->getContent();

        if (trim($content) === '') {
            return [];
        }

        $body = json_decode($content, true);

        return is_array($body) && ($body === [] || ! array_is_list($body))
            ? $body
            : throw ProtocolErrorException::invalidRequest((string) __('barker::location.body_object'), '$');
    }

    private function negotiated(Request $request): Negotiated
    {
        return Negotiator::negotiated($request) ?? throw ProtocolErrorException::internal();
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function respond(array $body): JsonResponse
    {
        return new JsonResponse($body, 200, ['Cache-Control' => 'private, no-cache'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }
}
