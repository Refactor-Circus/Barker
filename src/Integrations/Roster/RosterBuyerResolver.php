<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Integrations\Roster;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Model;
use RefactorCircus\Barker\Domains\Identity\Contracts\BuyerResolver;
use RefactorCircus\Barker\Domains\Identity\Data\Buyer;
use RefactorCircus\Roster\Domains\Organization\Models\OrganizationLinkModel;
use RefactorCircus\Roster\Roster;

/**
 * The buyer resolver while `roster.enabled` is on (AC 64): the user's
 * current organization, as Roster's `currentOrganization()` answers it,
 * and that organization's link for `roster.source`. The link's external
 * id is the account id and the organization the account.
 *
 * A user that is not a model, belongs to no organization, or whose
 * organization has no link in the source, has no buyer (public prices).
 */
final readonly class RosterBuyerResolver implements BuyerResolver
{
    public function __construct(
        private Roster $roster,
        private Repository $config,
    ) {}

    public function resolve(Authenticatable $user): ?Buyer
    {
        $source = $this->config->get('barker.roster.source');

        if (! $user instanceof Model || ! is_string($source) || trim($source) === '') {
            return null;
        }

        $organization = $this->roster->organization($user);

        /** @var OrganizationLinkModel|null $link */
        $link = $organization?->links()->where('source', trim($source))->first();

        if ($organization === null || $link === null || trim($link->external_id) === '') {
            return null;
        }

        return new Buyer(accountId: $link->external_id, user: $user, account: $organization);
    }
}
