<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use RefactorCircus\Barker\Domains\Catalog\Data\LookupCatalogData;
use RefactorCircus\Keystone\Contracts\ActionStartingEvent;
use RefactorCircus\Keystone\Contracts\ReadActionEvent;

/**
 * A catalog lookup by id is starting.
 *
 * `actor` is the buyer a linked token speaks for, or null.
 */
final class CatalogLookingUpActionEvent implements ActionStartingEvent, ReadActionEvent
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public LookupCatalogData $data,
        public ?Authenticatable $actor,
    ) {}
}
