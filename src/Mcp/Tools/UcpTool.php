<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Mcp\Tools;

use Illuminate\Container\Container;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Validation\ValidationException;
use RefactorCircus\Barker\Domains\Agent\Data\AgentHeader;
use RefactorCircus\Barker\Domains\Agent\Data\Negotiated;
use RefactorCircus\Barker\Domains\Agent\Support\Negotiator;
use RefactorCircus\Barker\Domains\Agent\Support\Operation;
use RefactorCircus\Barker\Domains\Discovery\Support\Surfaces;
use RefactorCircus\Barker\Domains\Identity\Data\Identity;
use RefactorCircus\Barker\Domains\Identity\Http\Middleware\ResolveIdentity;
use RefactorCircus\Barker\Exceptions\ProtocolErrorException;
use RefactorCircus\Barker\Mcp\Support\ToolSchemas;

/**
 * A UCP operation as a flat MCP tool named by its `operationId`
 * (`search_catalog`, ...), whose arguments are `{meta, catalog|location}`.
 *
 * A plain Barker class: the MCP adapter (`Mcp\Adapter`) lists it through
 * `definition()` and calls it through `call()`. A tool is listed only
 * while its surface is on: the catalog tools while `catalog.enabled` is,
 * the location tools while locations are served.
 *
 * `call()` is the whole operation: it negotiates from
 * `meta["ucp-agent"].profile` with the REST `Negotiator`, answers
 * `capabilities_incompatible` as a result, then validates the operation's
 * input with its Data rules and runs the same action as REST.
 */
abstract class UcpTool
{
    /**
     * The operation the tool runs.
     */
    abstract public function operation(): Operation;

    /**
     * Run the operation's action on its validated input.
     *
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     * @throws ProtocolErrorException
     */
    abstract protected function perform(array $input, Negotiated $negotiated, ?Identity $identity, bool $tokenPresented): array;

    public function name(): string
    {
        return $this->operation()->value;
    }

    public function title(): string
    {
        return self::text('tools.'.$this->operation()->value.'.title');
    }

    public function description(): string
    {
        return self::text('tools.'.$this->operation()->value.'.description');
    }

    /**
     * The argument holding the operation's input: `catalog` or `location`.
     */
    public function argument(): string
    {
        return $this->operation()->isCatalog() ? 'catalog' : 'location';
    }

    /**
     * Whether the tool is listed: while its surface is on.
     */
    public function listed(Surfaces $surfaces): bool
    {
        return $this->operation()->isCatalog() ? $surfaces->catalog() : $surfaces->locations();
    }

    /**
     * The tool's `tools/list` entry, with the release's schemas
     * (`ToolSchemas`) as they are built.
     *
     * @return array{name: string, title: string, description: string, inputSchema: array<string, mixed>, outputSchema: array<string, mixed>, annotations: array<string, bool|string>}
     */
    public function definition(): array
    {
        $schemas = Container::getInstance()->make(ToolSchemas::class);

        return [
            'name' => $this->name(),
            'title' => $this->title(),
            'description' => $this->description(),
            'inputSchema' => $schemas->input($this->operation()),
            'outputSchema' => $schemas->output($this->operation()),
            'annotations' => [
                'title' => $this->title(),
                'readOnlyHint' => true,
                'destructiveHint' => false,
                'idempotentHint' => true,
                'openWorldHint' => false,
            ],
        ];
    }

    /**
     * Negotiate, validate and run the operation for the call's arguments.
     * The answer is the REST response body.
     *
     * @param  array<array-key, mixed>  $arguments
     * @return array<string, mixed>
     *
     * @throws ValidationException
     * @throws ProtocolErrorException
     */
    public function call(array $arguments, HttpRequest $request): array
    {
        $negotiated = Container::getInstance()->make(Negotiator::class)->negotiate($request, self::profileUri($arguments), $this->operation());

        if (! $negotiated->compatible()) {
            return $negotiated->incompatibleBody();
        }

        $input = $arguments[$this->argument()] ?? null;

        if (! is_array($input) || ($input !== [] && array_is_list($input))) {
            throw ProtocolErrorException::invalidRequest(self::text('argument_required', ['argument' => $this->argument()]), '$.'.$this->argument());
        }

        return $this->perform($input, $negotiated, ResolveIdentity::identity($request), ResolveIdentity::tokenPresented($request));
    }

    /**
     * The platform profile of the call: `meta["ucp-agent"].profile`, null
     * when the call carries no `ucp-agent`.
     *
     * @param  array<array-key, mixed>  $arguments
     *
     * @throws ProtocolErrorException `invalid_profile_url` for anything but an acceptable https URL
     */
    public static function profileUri(array $arguments): ?string
    {
        $meta = $arguments['meta'] ?? null;

        if ($meta === null) {
            return null;
        }

        if (! is_array($meta)) {
            throw ProtocolErrorException::invalidProfileUrl();
        }

        if (! array_key_exists('ucp-agent', $meta)) {
            return null;
        }

        $agent = $meta['ucp-agent'];

        return AgentHeader::validate(is_array($agent) ? ($agent['profile'] ?? null) : null);
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        $text = __('barker::mcp.'.$key, $replace);

        return is_string($text) ? $text : $key;
    }
}
