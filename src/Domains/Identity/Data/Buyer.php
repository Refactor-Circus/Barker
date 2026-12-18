<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Identity\Data;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * The account a linked buyer buys for: what prices and availability are
 * personalised against. `accountId` is the host's account number (for
 * example an ERP customer id); `account` is the model behind it, when the
 * host has one.
 */
final readonly class Buyer
{
    public function __construct(
        public string $accountId,
        public Authenticatable $user,
        public ?Model $account = null,
    ) {}
}
