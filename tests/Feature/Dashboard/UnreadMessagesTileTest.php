<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Dashboard\DashboardContentCountContributor;
use Capell\Core\Models\Site;
use Capell\FormBuilder\Enums\SubmissionStatus;
use Capell\FormBuilder\Filament\Resources\Submissions\Pages\ListSubmissions;
use Capell\FormBuilder\Models\Submission;
use Capell\FormBuilder\Support\Dashboard\FormBuilderDashboardContentCountContributor;
use Capell\FormBuilder\Support\SubmissionSiteAccess;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    SubmissionSiteAccess::flushMemoizedPermissions();
});

it('is registered as a dashboard content count contributor', function (): void {
    $tagged = collect(iterator_to_array(app()->tagged(DashboardContentCountContributor::TAG)));

    expect($tagged->contains(fn (object $contributor): bool => $contributor instanceof FormBuilderDashboardContentCountContributor))->toBeTrue();
});

it('counts unread messages and links to the list with the same site filter', function (): void {
    test()->actingAsAdmin();
    $siteA = Site::factory()->create();
    $siteB = Site::factory()->create();
    Submission::factory()->site($siteA)->count(2)->create(['status' => SubmissionStatus::New]);
    Submission::factory()->site($siteA)->create(['status' => SubmissionStatus::Read]);
    Submission::factory()->site($siteB)->count(3)->create(['status' => SubmissionStatus::New]);
    $actor = auth()->user();
    assert($actor instanceof Authenticatable);
    $contributor = new FormBuilderDashboardContentCountContributor;

    $all = $contributor->counts($actor, null)[0];
    $scoped = $contributor->counts($actor, $siteA->id)[0];

    expect($all->count)->toBe(5)
        ->and($scoped->count)->toBe(2)
        ->and($scoped->url)->toContain('site_id');

    // The list the link opens shows exactly the counted messages.
    parse_str(str($scoped->url)->after('?')->toString(), $query);
    Livewire::withQueryParams($query)->test(ListSubmissions::class)
        ->assertCountTableRecords($scoped->count);
});

it('shows no tile to someone who cannot open submissions', function (): void {
    $actor = User::factory()->create();

    expect((new FormBuilderDashboardContentCountContributor)->counts($actor, null))->toBe([]);
});

it('counts only the sites a person has a role on, and the link opens exactly those messages', function (): void {
    Permission::findOrCreate('ViewAny:Submission');
    $siteA = Site::factory()->create();
    $siteB = Site::factory()->create();
    Submission::factory()->site($siteA)->count(2)->create(['status' => SubmissionStatus::New]);
    Submission::factory()->site($siteB)->count(3)->create(['status' => SubmissionStatus::New]);
    $user = test()->createUserWithPermission(['ViewAny:Submission']);
    assert($user instanceof User);
    $role = Role::findOrCreate('unread-tile-site-a');
    $role->givePermissionTo('ViewAny:Submission');
    DB::table('model_has_roles')->insert([
        'role_id' => $role->getKey(),
        'model_type' => $user->getMorphClass(),
        'model_id' => $user->getKey(),
        'team_id' => $siteA->id,
    ]);
    test()->actingAs($user);
    $contributor = new FormBuilderDashboardContentCountContributor;

    $all = $contributor->counts($user, null)[0];
    $siteBSelected = $contributor->counts($user, $siteB->id)[0];

    // Site B's three never appear, whether or not it is the selected site.
    expect($all->count)->toBe(2)
        ->and($siteBSelected->count)->toBe(0);

    parse_str(str($all->url)->after('?')->toString(), $query);
    Livewire::withQueryParams($query)->test(ListSubmissions::class)
        ->assertCountTableRecords(2);
});
