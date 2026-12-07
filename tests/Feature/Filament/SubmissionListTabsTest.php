<?php

declare(strict_types=1);

use Capell\FormBuilder\Enums\SubmissionStatus;
use Capell\FormBuilder\Filament\Resources\Submissions\Pages\ListSubmissions;
use Capell\FormBuilder\Models\Form;
use Capell\FormBuilder\Models\Submission;
use Capell\FormBuilder\Support\SubmissionSiteAccess;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Facades\Filament;

use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    SubmissionSiteAccess::flushMemoizedPermissions();
});

it('counts new submissions on the tab and shows only each tab\'s submissions', function (string $tab, SubmissionStatus $status): void {
    $this->actingAsAdmin();
    $form = Form::factory()->create();
    $submissions = collect([SubmissionStatus::New, SubmissionStatus::New, SubmissionStatus::Read, SubmissionStatus::Archived, SubmissionStatus::Spam])
        ->map(fn (SubmissionStatus $state): Submission => Submission::factory()->for($form)->create(['status' => $state]));
    $expected = $submissions->where('status', $status);

    $page = livewire(ListSubmissions::class)
        ->set('activeTab', $tab)
        ->assertSuccessful()
        ->assertCountTableRecords($expected->count())
        ->assertCanSeeTableRecords($expected)
        ->assertCanNotSeeTableRecords($submissions->diff($expected));

    expect(capell_test_instance($page->instance(), ListSubmissions::class)->getTabs()['new']->getBadge())->toBe('2');
})->with([
    'new' => ['new', SubmissionStatus::New],
    'read' => ['read', SubmissionStatus::Read],
    'archived' => ['archived', SubmissionStatus::Archived],
]);
