<?php

declare(strict_types=1);

namespace Capell\FormBuilder\Support\Capabilities;

use Capell\Core\Contracts\Capabilities\FormCatalogue;
use Capell\Core\Data\Capabilities\FormReferenceData;
use Capell\FormBuilder\Data\FormFieldData;
use Capell\FormBuilder\Models\Form;

/**
 * Lists the forms a visitor of a site can be shown, for other packages to offer or map.
 *
 * Only active forms, and only those of the site that was asked about: without a site there is nothing to list, so the
 * names of another site's forms never appear.
 */
final class SiteFormCatalogue implements FormCatalogue
{
    public function forms(?int $siteId = null): array
    {
        if ($siteId === null) {
            return [];
        }

        return array_values(Form::query()
            ->active()
            ->where('site_id', $siteId)
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->map(self::reference(...))
            ->all());
    }

    public function find(int $formId): ?FormReferenceData
    {
        $form = Form::query()->active()->whereKey($formId)->first();

        return $form instanceof Form ? self::reference($form) : null;
    }

    private static function reference(Form $form): FormReferenceData
    {
        $fields = [];

        foreach ($form->schema ?? [] as $field) {
            if ($field instanceof FormFieldData) {
                $fields[$field->key] = FormFieldData::resolveLabel($field->label);
            }
        }

        return new FormReferenceData(
            id: $form->id,
            key: $form->handle,
            name: $form->name,
            siteId: $form->site_id,
            fields: $fields,
        );
    }
}
