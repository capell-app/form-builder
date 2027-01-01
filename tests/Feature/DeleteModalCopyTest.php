<?php

declare(strict_types=1);

use Capell\FormBuilder\Data\SubmissionPayloadData;
use Capell\FormBuilder\Filament\Resources\Forms\Pages\EditForm;
use Capell\FormBuilder\Models\Form;
use Capell\FormBuilder\Models\Submission;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Livewire\Component;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

/**
 * @param  class-string<Component>  $page
 * @param  Closure(): Model  $makeRecord
 */
it('renders translated delete consequences in the real admin surface', function (string $page, Closure $makeRecord, string $mode, string $actionName, string $translation, bool $force): void {
    test()->actingAsAdmin();
    $heading = __($translation . '.heading');
    $description = __($translation . '.description');

    expect($heading)->toBeString()->not->toBeEmpty()->not->toBe($translation . '.heading')
        ->and($description)->toBeString()->not->toBeEmpty()->not->toBe($translation . '.description');

    $record = $makeRecord();
    if ($force) {
        $record->delete();
    }

    $parameters = $mode === 'page' ? ['record' => $record->getRouteKey()] : [];
    $component = Livewire::test($page, $parameters)->assertSuccessful();
    if ($mode === 'page') {
        $component->mountAction($actionName);
    } else {
        if ($force) {
            $component->filterTable('trashed', true);
        }

        if ($mode === 'bulk') {
            $component->mountTableBulkAction($actionName, [$record->getKey()]);
        } else {
            $component->mountTableAction($actionName, $record);
        }
    }

    $component->assertMountedActionModalSee($heading)->assertMountedActionModalSee($description);
})->with([
    'EditForm DeleteAction' => [EditForm::class, fn (): Model => Form::factory()->create(), 'page', 'delete', 'capell-form-builder::form.delete_modal', false],
]);

/* Bug caught: a form that could not be deleted got its entries back, but their files were already gone. */
it('never brings an entry back without its files', function (): void {
    test()->actingAsAdmin();
    Filament::setCurrentPanel(Filament::getCurrentOrDefaultPanel());
    Storage::fake('local');
    Storage::disk('local')->put('form-builder/submissions/cv.pdf', 'cv');
    $form = Form::factory()->create();
    Submission::factory()->for($form)->create(['payload' => new SubmissionPayloadData(['cv' => ['disk' => 'local', 'path' => 'form-builder/submissions/cv.pdf']])]);
    Event::listen('eloquent.deleting: ' . Form::class, static fn () => throw new RuntimeException('The form is needed'));

    Livewire::test(EditForm::class, ['record' => $form->getRouteKey()])->callAction('delete')->assertSuccessful();

    $files = Storage::disk('local')->allFiles();

    expect($form->fresh())->not->toBeNull()
        ->and(Submission::query()->count())->toBe(count($files));
});
