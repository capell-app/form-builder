<?php

declare(strict_types=1);

namespace Capell\FormBuilder\Filament\Resources\Forms\Pages;

use Capell\Admin\Filament\Concerns\KeepsTypedWork;
use Capell\FormBuilder\Actions\DeleteFormSubmissionsAction;
use Capell\FormBuilder\Actions\ValidateFormFieldKeysAction;
use Capell\FormBuilder\Actions\ValidateFormSchemaAuthoringAction;
use Capell\FormBuilder\Exceptions\FormHasSubmissionsUnderLegalHoldException;
use Capell\FormBuilder\Filament\Resources\Forms\Actions\PutFormOnPageAction;
use Capell\FormBuilder\Filament\Resources\Forms\FormResource;
use Capell\FormBuilder\Models\Form;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Override;

final class EditForm extends EditRecord
{
    use KeepsTypedWork;

    protected static string $resource = FormResource::class;

    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            PutFormOnPageAction::make(),
            DeleteAction::make()
                // The files of an entry are gone with it and cannot come back, so each entry is deleted for good by itself.
                ->databaseTransaction(false)
                ->modalHeading(__('capell-form-builder::form.delete_modal.heading'))
                ->modalDescription(__('capell-form-builder::form.delete_modal.description'))
                ->using(static function (Form $record, DeleteAction $action): bool {
                    try {
                        DeleteFormSubmissionsAction::run($record);

                        return (bool) $record->delete();
                    } catch (FormHasSubmissionsUnderLegalHoldException $formHasSubmissionsUnderLegalHoldException) {
                        // Some submissions had to be kept, so the form was kept too: say how many and why.
                        Notification::make('form-builder-form-delete-blocked')
                            ->title($formHasSubmissionsUnderLegalHoldException->getMessage())
                            ->danger()
                            ->persistent()
                            ->send();
                        $action->halt();

                        return false;
                    }
                }),
        ];
    }

    protected function beforeValidate(): void
    {
        $schema = $this->data['schema'] ?? [];

        /** @var array<array<string, mixed>> $schema */
        ValidateFormFieldKeysAction::run($schema);
        ValidateFormSchemaAuthoringAction::run($schema);
    }
}
