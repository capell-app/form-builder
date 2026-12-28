<?php

declare(strict_types=1);

namespace Capell\FormBuilder\Actions;

use Capell\FormBuilder\Data\FormFieldData;
use Capell\FormBuilder\Enums\FormFieldType;
use Capell\FormBuilder\Models\Submission;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The name somebody filled in, for a form that asks for one: a text field called "name" or "full_name",
 * or a first and a last name together.
 *
 * @method static ?string run(Submission $submission)
 */
final class ResolveSubmissionSenderNameAction
{
    use AsFake;
    use AsObject;

    private const array WHOLE = ['name', 'full_name', 'your_name', 'contact_name'];

    private const array PARTS = ['first_name', 'last_name'];

    public function handle(Submission $submission): ?string
    {
        $submission->loadMissing('form');

        $values = $submission->payload->values ?? [];
        $names = [];

        foreach ($submission->form->schema ?? [] as $field) {
            $field = is_array($field) ? FormFieldData::from($field) : $field;
            $value = $values[$field->key] ?? null;

            if ($field->type === FormFieldType::Text && is_string($value) && trim($value) !== '') {
                $names[str_replace('-', '_', mb_strtolower($field->key))] = trim($value);
            }
        }

        foreach (self::WHOLE as $key) {
            if (isset($names[$key])) {
                return $names[$key];
            }
        }

        $parts = array_filter(array_map(static fn (string $key): ?string => $names[$key] ?? null, self::PARTS));

        return $parts === [] ? null : implode(' ', $parts);
    }
}
