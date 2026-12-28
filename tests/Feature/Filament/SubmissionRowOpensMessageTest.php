<?php

declare(strict_types=1);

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
    test()->actingAsAdmin();
});

/** @param array<string, string> $values */
function submissionWithAnswers(array $values): Submission
{
    $form = Form::factory()->create(['schema' => array_map(
        static fn (string $key): array => ['key' => $key, 'label' => $key, 'type' => 'text', 'required' => false],
        array_keys($values),
    )]);

    return Submission::factory()->for($form)->create(['payload' => ['values' => $values]]);
}

it('opens the message when its row is pressed', function (): void {
    $submission = submissionWithAnswers(['name' => 'Tamsin Rudge', 'message' => 'Do you sweep chimneys?']);
    $list = livewire(ListSubmissions::class);
    $page = $list->instance();
    throw_unless($page instanceof ListSubmissions, RuntimeException::class, 'The list did not open.');

    expect($page->getTable()->getRecordAction($submission))->toBe('view_payload');

    $list->mountTableAction('view_payload', $submission)->assertMountedActionModalSee('Do you sweep chimneys?');
});

it('shows who wrote', function (array $answers, string $name): void {
    livewire(ListSubmissions::class)->assertTableColumnStateSet('sender', $name, submissionWithAnswers($answers));
})->with([
    'one name' => [['name' => ' Tamsin Rudge ', 'message' => 'Hello'], 'Tamsin Rudge'],
    'two names' => [['last_name' => 'Rudge', 'first_name' => 'Tamsin'], 'Tamsin Rudge'],
    'no name asked' => [['company_name' => 'Hollin', 'message' => 'Hello'], '—'],
]);
