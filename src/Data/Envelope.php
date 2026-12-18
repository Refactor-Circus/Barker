<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Data;

use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use RefactorCircus\Barker\Protocol;

/**
 * Builds the UCP error envelope (`error_response.json`):
 *
 *     {ucp: {version, status: "error"}, messages: [...], continue_url?}
 *
 * Every non-2xx REST body is one, and so is every 200 error result such as
 * `capabilities_incompatible` (which adds `ucp.capabilities: {}` through
 * `$ucp`).
 */
final class Envelope
{
    /**
     * @return array{ucp: array<string, mixed>, messages: list<array<string, string>>, continue_url?: string}
     */
    public static function fromException(ProtocolErrorException $exception): array
    {
        return self::fromMessages([$exception->toMessage()], $exception->continueUrl);
    }

    /**
     * @param  Messages|list<Message>  $messages  at least one, as the schema requires
     * @param  array<string, mixed>  $ucp  extra `ucp` members, e.g. `['capabilities' => new \stdClass]`
     * @return array{ucp: array<string, mixed>, messages: list<array<string, string>>, continue_url?: string}
     */
    public static function fromMessages(Messages|array $messages, ?string $continueUrl = null, array $ucp = []): array
    {
        $messages = $messages instanceof Messages ? $messages : new Messages($messages);

        $body = [
            'ucp' => ['version' => Protocol::VERSION, 'status' => 'error', ...$ucp],
            'messages' => $messages->toArray(),
        ];

        if ($continueUrl !== null && $continueUrl !== '') {
            $body['continue_url'] = $continueUrl;
        }

        return $body;
    }
}
