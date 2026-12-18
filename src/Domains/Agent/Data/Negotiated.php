<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Agent\Data;

use RefactorCircus\Barker\Data\Envelope;
use RefactorCircus\Barker\Data\Message;
use RefactorCircus\Barker\Domains\Agent\Support\Operation;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use stdClass;

/**
 * The outcome of negotiation for one operation: the protocol version, the
 * capabilities the business and platform share (name => version), and
 * where to send the buyer when the operation cannot run in band.
 *
 * Transport-neutral: REST answers `incompatibleBody()` with HTTP 200, MCP
 * as the tool result. A compatible request prefixes its response with
 * `responseUcp()`.
 *
 * `profileUri` is null for an unnegotiated caller (`agent.required` off,
 * no `UCP-Agent`): the business's own capabilities stand in.
 */
final readonly class Negotiated
{
    /**
     * @param  array<string, string>  $capabilities  name => negotiated version
     */
    public function __construct(
        public string $version,
        public array $capabilities,
        public Operation $operation,
        public ?string $continueUrl = null,
        public ?string $profileUri = null,
    ) {}

    /**
     * Whether the operation's capability survived negotiation.
     */
    public function compatible(): bool
    {
        return isset($this->capabilities[$this->operation->capability()]);
    }

    /**
     * Whether a platform profile was negotiated with (false for an
     * unnegotiated caller).
     */
    public function isNegotiated(): bool
    {
        return $this->profileUri !== null;
    }

    /**
     * The `ucp` member of a successful response: the version and the
     * operation's capability, `{version, capabilities: {name: [{version}]}}`.
     *
     * @return array{version: string, capabilities: array<string, list<array{version: string}>>}
     */
    public function responseUcp(): array
    {
        $capability = $this->operation->capability();
        $capabilities = isset($this->capabilities[$capability])
            ? [$capability => [['version' => $this->capabilities[$capability]]]]
            : [];

        return ['version' => $this->version, 'capabilities' => $capabilities];
    }

    /**
     * The 200 `capabilities_incompatible` body: the error envelope with
     * `ucp.capabilities: {}` and the `continue_url`.
     *
     * @return array{ucp: array<string, mixed>, messages: list<array<string, string>>, continue_url?: string}
     */
    public function incompatibleBody(): array
    {
        $content = __('barker::agent.capabilities_incompatible', ['capability' => $this->operation->capability()]);

        return Envelope::fromMessages(
            [Message::error('capabilities_incompatible', is_string($content) ? $content : 'capabilities_incompatible', ProtocolErrorException::UNRECOVERABLE)],
            $this->continueUrl,
            ['capabilities' => new stdClass],
        );
    }
}
