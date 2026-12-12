<?php

declare(strict_types=1);

use Capell\Admin\Filament\ListKit\Widgets\ListKitStatsWidget;
use Capell\FormBuilder\Enums\SubmissionStatus;
use Capell\FormBuilder\Filament\Resources\Submissions\Pages\ListSubmissions;
use Capell\FormBuilder\Filament\Resources\Submissions\SubmissionResource;
use Capell\FormBuilder\Models\Form;
use Capell\FormBuilder\Models\Submission;
use Capell\FormBuilder\Support\SubmissionSiteAccess;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class);

/**
 * Each rendered tile as label => [count, link], as a person sees it.
 *
 * @param  class-string  $resource
 * @return array<string, array{value: string, url: string}>
 */
function formBuilderSubmissionTiles(string $resource): array
{
    $html = Livewire::test(ListKitStatsWidget::class, ['resource' => $resource])->html();

    preg_match_all(
        '/<(?:a|div)\b([^>]*)>\s*<div class="fi-wi-stats-overview-stat-content">.*?fi-wi-stats-overview-stat-label">\s*(.*?)\s*<.*?fi-wi-stats-overview-stat-value">\s*(.*?)\s*</s',
        $html,
        $matches,
        PREG_SET_ORDER,
    );

    $tiles = [];

    foreach ($matches as $match) {
        preg_match('/href="([^"]*)"/', $match[1], $href);
        $tiles[html_entity_decode($match[2])] = ['value' => html_entity_decode($match[3]), 'url' => html_entity_decode($href[1] ?? '')];
    }

    return $tiles;
}

/** @return Collection<int, Submission> */
function formBuilderSubmissionsInEveryStatus(): Collection
{
    $form = Form::factory()->create();

    return collect([SubmissionStatus::New, SubmissionStatus::New, SubmissionStatus::Read, SubmissionStatus::Archived, SubmissionStatus::Spam])
        ->map(fn (SubmissionStatus $status): Submission => Submission::factory()->for($form)->create(['status' => $status]));
}

/** Gives the user Submission view access on one site only, as a site-scoped role. */
function formBuilderTilesGrantSite(User $user, int $siteId): void
{
    Permission::findOrCreate('ViewAny:Submission');
    $role = Role::findOrCreate('form-builder-tiles-site-member');
    $role->givePermissionTo('ViewAny:Submission');

    DB::table('model_has_roles')->insert([
        'role_id' => $role->getKey(),
        'model_type' => $user->getMorphClass(),
        'model_id' => $user->getKey(),
        'team_id' => $siteId,
    ]);
}

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    SubmissionSiteAccess::flushMemoizedPermissions();
    Cache::flush();
    Livewire::withoutLazyLoading();
    $this->actingAsAdmin();
});

it('shows filtering count tiles above the submissions instead of tabs', function (): void {
    $page = Livewire::test(ListSubmissions::class)
        ->assertSuccessful()
        ->assertSee(trim(htmlspecialchars((string) json_encode(['name' => ListKitStatsWidget::class])), '{}'), false);

    expect(capell_test_instance($page->instance(), ListSubmissions::class)->getTabs())->toBe([]);
});

it('counts submissions by status on the tiles, leaving spam out', function (): void {
    formBuilderSubmissionsInEveryStatus();

    $tiles = formBuilderSubmissionTiles(SubmissionResource::class);

    expect(array_map(static fn (array $tile): string => $tile['value'], $tiles))->toBe([
        'All' => '4',
        'New' => '2',
        'Read' => '1',
        'Archived' => '1',
    ]);
});

it('lists only the submissions a tile counted when its link is followed', function (): void {
    $submissions = formBuilderSubmissionsInEveryStatus();
    $new = $submissions->where('status', SubmissionStatus::New);

    parse_str((string) parse_url(formBuilderSubmissionTiles(SubmissionResource::class)['New']['url'], PHP_URL_QUERY), $query);

    Livewire::withQueryParams($query)
        ->test(ListSubmissions::class)
        ->assertCountTableRecords(2)
        ->assertCanSeeTableRecords($new)
        ->assertCanNotSeeTableRecords($submissions->diff($new));
});

it('clears the status filter when the All tile is followed', function (): void {
    $submissions = formBuilderSubmissionsInEveryStatus();
    $tiles = formBuilderSubmissionTiles(SubmissionResource::class);

    parse_str((string) parse_url($tiles['New']['url'], PHP_URL_QUERY), $newQuery);
    Livewire::withQueryParams($newQuery)->test(ListSubmissions::class)->assertCountTableRecords(2);

    parse_str((string) parse_url($tiles['All']['url'], PHP_URL_QUERY), $allQuery);

    Livewire::withQueryParams($allQuery)
        ->test(ListSubmissions::class)
        ->assertCountTableRecords(4)
        ->assertCanSeeTableRecords($submissions->where('status', '!=', SubmissionStatus::Spam));
});

it('shows a one-site user only that site\'s counts, even after an admin filled the cache', function (): void {
    $form = Form::factory()->create();
    $otherForm = Form::factory()->create();
    Submission::factory()->for($form)->count(2)->create(['status' => SubmissionStatus::New]);
    Submission::factory()->for($otherForm)->count(3)->create(['status' => SubmissionStatus::New]);

    expect(formBuilderSubmissionTiles(SubmissionResource::class)['New']['value'])->toBe('5');

    Permission::findOrCreate('ViewAny:Submission');
    $user = test()->createUserWithPermission(['ViewAny:Submission']);
    throw_unless($user instanceof User, RuntimeException::class, 'Expected the Capell test user.');
    formBuilderTilesGrantSite($user, (int) $form->site_id);
    SubmissionSiteAccess::flushMemoizedPermissions();
    test()->actingAs($user);

    expect(array_map(static fn (array $tile): string => $tile['value'], formBuilderSubmissionTiles(SubmissionResource::class)))->toBe([
        'All' => '2',
        'New' => '2',
        'Read' => '0',
        'Archived' => '0',
    ]);
});

it('says spam is hidden while the Hide spam filter is on', function (): void {
    Livewire::test(ListSubmissions::class)
        ->assertSeeText(__('capell-form-builder::table.spam_hidden'))
        ->filterTable('hide_spam', false)
        ->assertDontSeeText(__('capell-form-builder::table.spam_hidden'));
});

it('keeps Reply as the only row action and puts the rest behind one menu', function (): void {
    $page = capell_test_instance(Livewire::test(ListSubmissions::class)->instance(), ListSubmissions::class);
    $actions = array_values($page->getTable()->getRecordActions());

    expect($actions)->toHaveCount(2)
        ->and($actions[0] instanceof Action ? $actions[0]->getName() : null)->toBe('reply')
        ->and($actions[1])->toBeInstanceOf(ActionGroup::class);
});
