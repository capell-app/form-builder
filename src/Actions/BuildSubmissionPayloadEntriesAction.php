<?php

declare(strict_types=1);

namespace Capell\FormBuilder\Actions;

use Capell\FormBuilder\Data\FormFieldData;
use Capell\FormBuilder\Models\Form;
use Capell\FormBuilder\Models\Submission;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\LaravelData\DataCollection;

final class BuildSubmissionPayloadEntriesAction
{
    use AsFake;
    use AsObject;

    /**
     * @return Collection<int, array{key: string, label: string, value: string}>
     */
    public function handle(Submission $submission): Collection
    {
        $values = $submission->payload->values ?? [];
        ['labels' => $labels, 'choices' => $choices] = $this->fieldWords($submission);

        return collect($values)
            ->map(fn (mixed $value, string $key): array => [
                'key' => $key,
                'label' => $labels[$key] ?? str($key)->headline()->value(),
                'value' => $this->formatValue($value, $choices[$key] ?? []),
            ])
            ->values();
    }

    /**
     * What the form calls its questions, and the choices it offers for each.
     *
     * @return array{labels: array<string, string>, choices: array<string, array<array-key, mixed>>}
     */
    private function fieldWords(Submission $submission): array
    {
        $form = $submission->getRelationValue('form');

        if (! $form instanceof Form) {
            return ['labels' => [], 'choices' => []];
        }

        $schema = $form->schema;

        if ($schema === null) {
            return ['labels' => [], 'choices' => []];
        }

        $fields = $schema instanceof DataCollection ? $schema->items() : $schema;

        $labels = [];
        $choices = [];

        foreach ($fields as $field) {
            if ($field instanceof FormFieldData) {
                $labels[$field->key] = $field->displayLabel();
                $choices[$field->key] = $field->options;

                continue;
            }

            if (is_array($field) && is_string($field['key'] ?? null) && is_string($field['label'] ?? null)) {
                $labels[$field['key']] = $field['label'];
                $choices[$field['key']] = is_array($field['options'] ?? null) ? $field['options'] : [];
            }
        }

        return ['labels' => $labels, 'choices' => $choices];
    }

    /**
     * @param  array<array-key, mixed>  $choices
     */
    private function formatValue(mixed $value, array $choices = []): string
    {
        // A choice reads as the visitor saw it. One that the form no longer offers keeps what was stored.
        if ((is_string($value) || is_int($value)) && is_string($choices[$value] ?? null) && $choices[$value] !== '') {
            return $choices[$value];
        }

        if (is_bool($value)) {
            return $value ? __('capell-form-builder::generic.boolean.yes') : __('capell-form-builder::generic.boolean.no');
        }

        $storedFileReference = $this->storedFileReference($value);

        if ($storedFileReference !== null) {
            return (string) __('capell-form-builder::table.file_reference', [
                'name' => $storedFileReference['original_name'],
                'size' => (string) Number::fileSize((int) $storedFileReference['size'], precision: 1),
            ]);
        }

        // A message that looked like spam keeps the name of its file, not the file.
        if (is_array($value) && is_string($value['original_name'] ?? null) && array_key_exists('mime_type', $value)) {
            return (string) __('capell-form-builder::table.file_not_kept', ['name' => $value['original_name']]);
        }

        if (is_array($value)) {
            return collect($value)
                ->map(fn (mixed $item): string => $this->formatValue($item, $choices))
                ->implode(', ');
        }

        if ($value === null || $value === '') {
            return (string) __('capell-form-builder::generic.empty_value');
        }

        return (string) $value;
    }

    /**
     * @return array{original_name: string, disk: string, path: string, size: numeric}|null
     */
    private function storedFileReference(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        if (! is_string($value['original_name'] ?? null)) {
            return null;
        }

        if (! is_string($value['disk'] ?? null)) {
            return null;
        }

        if (! is_string($value['path'] ?? null)) {
            return null;
        }

        if (! is_numeric($value['size'] ?? null)) {
            return null;
        }

        return [
            'original_name' => $value['original_name'],
            'disk' => $value['disk'],
            'path' => $value['path'],
            'size' => $value['size'],
        ];
    }
}
