<?php

declare(strict_types=1);

use Capell\FormBuilder\Data\FormFieldData;
use Capell\FormBuilder\Data\FormSettingsData;
use Capell\FormBuilder\Enums\FormFieldType;
use Capell\FormBuilder\Livewire\FormComponent;
use Capell\FormBuilder\Models\Form;
use Capell\FormBuilder\Models\Submission;
use Capell\Tests\Support\MySqlKeyOrder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

use function Pest\Livewire\livewire;

use Spatie\LaravelData\DataCollection;

it('casts schema and settings to structured data', function (): void {
    $form = Form::factory()->create([
        'schema' => [
            [
                'key' => 'email',
                'label' => 'Email',
                'type' => 'email',
                'required' => true,
            ],
        ],
        'settings' => [
            'success_message' => 'Thanks.',
            'store_submissions' => true,
        ],
    ]);

    $form->refresh();

    expect($form->schema)->toBeInstanceOf(DataCollection::class)
        ->and($form->schema)->toHaveCount(1)
        ->and($form->schema->first())->toBeInstanceOf(FormFieldData::class)
        ->and($form->schema->first()->type)->toBe(FormFieldType::Email)
        ->and($form->settings)->toBeInstanceOf(FormSettingsData::class)
        ->and($form->settings->successMessage)->toBe('Thanks.');
});

it('has submissions', function (): void {
    $form = Form::factory()->create();
    $submission = Submission::factory()->for($form)->create();

    expect($form->submissions()->pluck('id')->all())->toBe([$submission->getKey()]);
});

it('scopes active form-builder', function (): void {
    Form::factory()->create(['handle' => 'enabled', 'is_active' => true]);
    Form::factory()->create(['handle' => 'disabled', 'is_active' => false]);

    expect(Form::query()->active()->pluck('handle')->all())->toBe(['enabled']);
});

it('enforces unique handles per site', function (): void {
    $form = Form::factory()->create(['handle' => 'contact']);

    expect(fn (): Form => Form::factory()->create([
        'site_id' => $form->site_id,
        'handle' => 'contact',
    ]))->toThrow(QueryException::class);

    expect(Form::factory()->create(['handle' => 'contact'])->handle)->toBe('contact');
});

it('keeps the order of the choices of a field, on the form and in the editor', function (): void {
    $choices = ['large' => 'Large', 's' => 'Small', 'medium' => 'Medium', '10' => 'Size ten', '2' => 'Size two'];
    $form = Form::factory()->create(['schema' => [['key' => 'size', 'label' => 'Size', 'type' => 'select', 'options' => $choices], ['key' => 'name', 'label' => 'Name']]]);
    MySqlKeyOrder::store('forms', 'schema', $form->getKey());
    bindFormBuilderFrontendSite($form->refresh()->site);
    $html = livewire(FormComponent::class, ['handle' => $form->handle])->html();
    preg_match_all('/<option[^>]*value="([^"]+)"/', $html, $values);

    expect($form->schema?->first()?->options)->toBe($choices)
        ->and(data_get($form->attributesToArray(), 'schema.0.options'))->toBe($choices)
        ->and(data_get($form->attributesToArray(), 'schema.0'))->not->toHaveKey('option_order')
        ->and($values[1])->toBe(['large', 's', 'medium', '10', '2'])
        ->and($form->fill(['schema' => $form->attributesToArray()['schema']])->isDirty('schema'))->toBeFalse();
});

it('reads the choices of a form stored before their order was kept', function (): void {
    $form = Form::factory()->create();
    DB::table('forms')->where('id', $form->getKey())->update(['schema' => '[{"key":"size","label":"Size","type":"select","options":{"b":"B","a":"A"}}]']);

    expect($form->refresh()->schema?->first()?->options)->toEqual(['b' => 'B', 'a' => 'A']);
});
