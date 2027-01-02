<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Queue\SerializesModels;
use RefactorCircus\Barker\Domains\Catalog\Data\SearchCatalogData;
use RefactorCircus\Keystone\Contracts\ActionFailedEvent;
use RefactorCircus\Keystone\Contracts\ReadActionEvent;
use RefactorCircus\Keystone\Events\DispatchesFailure;
use Throwable;

/**
 * `SearchCatalogAction` threw after it announced
 * `CatalogSearchingActionEvent`. Carries what that event does, plus the
 * exception, which still reaches the caller.
 */
final class CatalogSearchingFailedActionEvent implements ActionFailedEvent, ReadActionEvent
{
    use DispatchesFailure;
    use SerializesModels;

    public function __construct(
        public Throwable $exception,
        public SearchCatalogData $data,
        public ?Authenticatable $actor,
    ) {}
}
