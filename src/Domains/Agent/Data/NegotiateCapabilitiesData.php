<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Agent\Data;

use Illuminate\Validation\Rule;
use RefactorCircus\Barker\Domains\Agent\Support\Operation;
use RefactorCircus\Keystone\Data\Data;

/**
 * Input of `NegotiateCapabilitiesAction`: the resolved platform profile
 * and the operation being called. Built with `new` by the transports.
 */
final readonly class NegotiateCapabilitiesData extends Data
{
    public function __construct(
        public PlatformProfile $platform,
        public Operation $operation,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'platform' => ['required'],
            'operation' => ['required', Rule::enum(Operation::class)],
        ];
    }
}
