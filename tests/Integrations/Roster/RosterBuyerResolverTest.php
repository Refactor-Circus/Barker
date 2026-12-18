<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use RefactorCircus\Barker\Domains\Identity\Contracts\BuyerResolver;
use RefactorCircus\Barker\Integrations\Roster\RosterBuyerResolver;
use RefactorCircus\Roster\Domains\Organization\Models\MembershipModel;
use RefactorCircus\Roster\Domains\Organization\Models\OrganizationLinkModel;
use RefactorCircus\Roster\Domains\Organization\Models\OrganizationModel;
use RefactorCircus\Roster\Domains\User\Models\ProfileModel;
use Workbench\App\Models\User;

function integrationRosterResolver(): RosterBuyerResolver
{
    config(['barker.roster.enabled' => true, 'barker.roster.source' => 'erp']);
    app()->forgetScopedInstances();

    $resolver = app(BuyerResolver::class);

    return $resolver instanceof RosterBuyerResolver ? $resolver : throw new LogicException('Roster is not the buyer resolver.');
}

/**
 * An organization the user belongs to, linked as `{source => external id}`.
 *
 * @param  array<string, string>  $links
 */
function integrationOrganization(User $user, array $links): OrganizationModel
{
    $organization = OrganizationModel::factory()->createOne();
    MembershipModel::factory()->createOne(['organization_id' => $organization->id, 'user_id' => $user->getKey()]);

    foreach ($links as $source => $externalId) {
        OrganizationLinkModel::factory()->createOne(['organization_id' => $organization->id, 'source' => $source, 'external_id' => $externalId]);
    }

    return $organization;
}

it('resolves the buyer from the current organization and its link in the source', function () {
    $user = testUser();
    $organization = integrationOrganization($user, ['erp' => 'C-1001', 'crm' => 'X-9']);

    $buyer = integrationRosterResolver()->resolve($user);

    expect($buyer?->accountId)->toBe('C-1001')
        ->and($buyer?->user)->toBe($user)
        ->and($buyer?->account?->is($organization))->toBeTrue();
});

it('uses the organization the user is working in', function () {
    $user = testUser();
    integrationOrganization($user, ['erp' => 'C-1001']);
    $current = integrationOrganization($user, ['erp' => 'C-2002']);

    ProfileModel::factory()->createOne(['user_id' => $user->getKey()])
        ->forceFill(['current_organization_id' => $current->id])
        ->save();

    expect(integrationRosterResolver()->resolve($user)?->accountId)->toBe('C-2002');
});

it('has no buyer without an organization link in the source', function () {
    $user = testUser();
    integrationOrganization($user, ['crm' => 'X-9']);

    expect(integrationRosterResolver()->resolve($user))->toBeNull();
});

it('has no buyer for a user in no organization, or not a model', function () {
    expect(integrationRosterResolver()->resolve(testUser()))->toBeNull()
        ->and(integrationRosterResolver()->resolve(new GenericUser(['id' => 1])))->toBeNull();
});
