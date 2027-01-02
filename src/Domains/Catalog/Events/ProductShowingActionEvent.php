<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use RefactorCircus\Barker\Domains\Catalog\Data\GetProductData;
use RefactorCircus\Keystone\Contracts\ActionStartingEvent;
use RefactorCircus\Keystone\Contracts\ReadActionEvent;

/**
 * One product is about to be read.
 *
 * `actor` is the buyer a linked token speaks for, or null.
 */
final class ProductShowingActionEvent implements ActionStartingEvent, ReadActionEvent
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public GetProductData $data,
        public ?Authenticatable $actor,
    ) {}
}
