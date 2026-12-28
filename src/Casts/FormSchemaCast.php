<?php

declare(strict_types=1);

namespace Capell\FormBuilder\Casts;

use Capell\FormBuilder\Data\FormFieldData;
use Illuminate\Database\Eloquent\Model;
use Override;
use Spatie\LaravelData\DataCollection;
use Spatie\LaravelData\Support\EloquentCasts\DataCollectionEloquentCast;

/**
 * The fields of a form, whose choices keep the order they were given.
 *
 * A field's choices are labels under their values. MySQL sorts the keys of a JSON object when it stores it, so visitors
 * saw them in another order than the editor gave them. Each stored field therefore also lists its values in order.
 * Fields stored without that list keep the order the database returns.
 *
 * @extends DataCollectionEloquentCast<FormFieldData, DataCollection<int, FormFieldData>>
 */
final class FormSchemaCast extends DataCollectionEloquentCast
{
    private const string ORDER = 'option_order';

    public function __construct()
    {
        parent::__construct(FormFieldData::class);
    }

    /**
     * @param  Model  $model
     * @param  mixed  $value
     * @param  array<string, mixed>  $attributes
     */
    #[Override]
    public function get($model, string $key, $value, array $attributes): ?DataCollection
    {
        return parent::get($model, $key, $this->eachField($value, static function (array $field): array {
            $order = array_filter(is_array($field[self::ORDER] ?? null) ? $field[self::ORDER] : [], is_string(...));
            unset($field[self::ORDER]);

            if ($order !== [] && is_array($field['options'] ?? null)) {
                // Not merged: a value such as "10" is a whole number as a key, and a merge would renumber it.
                $field['options'] = array_replace(array_intersect_key(array_flip($order), $field['options']), $field['options']);
            }

            return $field;
        }), $attributes);
    }

    /**
     * @param  Model  $model
     * @param  DataCollection<int, FormFieldData>|array<array-key, mixed>|null  $value
     * @param  array<string, mixed>  $attributes
     */
    #[Override]
    public function set($model, string $key, $value, array $attributes): ?string
    {
        return $this->eachField(parent::set($model, $key, $value, $attributes), static fn (array $field): array => is_array($field['options'] ?? null) && $field['options'] !== []
            ? [...$field, self::ORDER => array_map(strval(...), array_keys($field['options']))]
            : $field);
    }

    /** @param  callable(array<array-key, mixed>): array<array-key, mixed>  $change */
    private function eachField(mixed $stored, callable $change): ?string
    {
        if (! is_string($stored)) {
            return null;
        }

        $fields = json_decode($stored, true, flags: JSON_THROW_ON_ERROR);

        return is_array($fields)
            ? json_encode(array_map(static fn (mixed $field): mixed => is_array($field) ? $change($field) : $field, $fields), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)
            : $stored;
    }
}
