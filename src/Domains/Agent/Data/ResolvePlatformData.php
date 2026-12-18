<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Agent\Data;

use RefactorCircus\Keystone\Data\Data;

/**
 * Input of `ResolvePlatformAction`: the platform profile URI (already
 * validated by `AgentHeader`), and whether to bypass the cache.
 *
 * - `refresh`: refetch even when cached (the unknown-`keyid` refresh).
 * - `synchronous`: fetch now even while `agent.async_discovery` is on (the
 *   queued `ResolveProfileJob` itself).
 */
final readonly class ResolvePlatformData extends Data
{
    public function __construct(
        public string $profile,
        public bool $refresh = false,
        public bool $synchronous = false,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'profile' => ['required', 'string', 'max:'.AgentHeader::MAX_LENGTH],
            'refresh' => ['sometimes', 'boolean'],
            'synchronous' => ['sometimes', 'boolean'],
        ];
    }
}
