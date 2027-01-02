<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use RefactorCircus\Barker\Domains\Catalog\Data\GetProductData;
use RefactorCircus\Keystone\Contracts\ActionFinishedEvent;
use RefactorCircus\Keystone\Contracts\ReadActionEvent;

/**
 * One product was read. `found` is false when the answer says it was not found or has no price.
 *
 * `actor` is the buyer a linked token speaks for, or null.
 */
final class ProductShownActionEvent implements ActionFinishedEvent, ReadActionEvent
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public GetProductData $data,
        public bool $found,
        public ?Authenticatable $actor,
    ) {}
}
