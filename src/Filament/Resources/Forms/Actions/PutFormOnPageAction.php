<?php

declare(strict_types=1);

namespace Capell\FormBuilder\Filament\Resources\Forms\Actions;

use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Support\Pages\VisitorAccess;
use Capell\Admin\Support\PageUrlPresenter;
use Capell\Core\Actions\ContentLocks\FindConflictingContentLockAction;
use Capell\Core\Models\ContentLock;
use Capell\Core\Models\Page;
use Capell\FormBuilder\Actions\BuildFormPlacementAction;
use Capell\FormBuilder\Actions\PlaceFormOnPageAction;
use Capell\FormBuilder\Filament\Resources\Forms\FormResource;
use Capell\FormBuilder\Models\Form;
use Capell\FormBuilder\Support\PagesForForm;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\View\View;
use Override;

/**
 * "Put this form on a page". With Layout Builder it asks for the page and puts the form there; without it, it says what
 * a developer has to do.
 */
final class PutFormOnPageAction extends Action
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->label(__('capell-form-builder::placement.title'))
            ->visible(static fn (Form $record): bool => FormResource::canEdit($record))
            ->modalContent(static fn (Form $record): View => view('capell-form-builder::filament.form-placement', [
                'placement' => BuildFormPlacementAction::run($record),
            ]))
            ->schema(static fn (Form $record): array => self::asksForPage($record) ? [self::pageSelect()] : [])
            ->modalSubmitAction(static fn (Action $action, Form $record): Action|false => self::asksForPage($record) ? $action : false)
            ->modalSubmitActionLabel(__('capell-form-builder::placement.submit'))
            ->modalCancelActionLabel(__('capell-form-builder::placement.close'))
            ->action(static function (Action $action, Form $record, array $data): void {
                if (! self::put($record, is_numeric($data['page_id'] ?? null) ? (int) $data['page_id'] : 0)) {
                    $action->halt();
                }
            });
    }

    #[Override]
    public static function getDefaultName(): string
    {
        return 'placement';
    }

    private static function asksForPage(Form $form): bool
    {
        $placement = BuildFormPlacementAction::run($form);

        return $placement->layoutBuilderAvailable && $placement->handle !== null;
    }

    private static function pageSelect(): Select
    {
        return Select::make('page_id')
            ->label(__('capell-form-builder::placement.page'))
            ->helperText(__('capell-form-builder::placement.page_help'))
            ->options(static fn (Form $record): array => PagesForForm::options($record))
            ->getSearchResultsUsing(static fn (Form $record, string $search): array => PagesForForm::options($record, $search))
            ->getOptionLabelUsing(static function (Form $record, mixed $value): ?string {
                $page = is_numeric($value) ? PagesForForm::find($record, (int) $value) : null;

                return $page instanceof Page ? PagesForForm::label($page) : null;
            })
            ->searchable()
            ->required();
    }

    private static function put(Form $form, int $pageId): bool
    {
        // Rights, or the form itself, may have changed since the window was opened.
        $page = self::asksForPage($form) ? PagesForForm::find($form, $pageId) : null;

        if (! $page instanceof Page) {
            return self::refuse('page_unavailable');
        }

        $actor = Filament::auth()->user();

        if ($actor instanceof Authenticatable && FindConflictingContentLockAction::run($page, $actor) instanceof ContentLock) {
            return self::refuse('page_held');
        }

        if (! PlaceFormOnPageAction::run($form, $page)) {
            return self::refuse('page_has_no_place');
        }

        self::sayWhereItStands($form, $page->refresh());

        return true;
    }

    private static function refuse(string $reason): false
    {
        Notification::make('form-builder-form-not-placed')
            ->title(__('capell-form-builder::placement.not_placed'))
            ->body(__('capell-form-builder::placement.' . $reason))
            ->danger()
            ->send();

        return false;
    }

    private static function sayWhereItStands(Form $form, Page $page): void
    {
        $address = VisitorAccess::canOpen($page, $page->pageUrl) ? PageUrlPresenter::fullUrl($page->pageUrl) : null;

        Notification::make('form-builder-form-placed')
            ->title(__('capell-form-builder::placement.placed', ['form' => e($form->name), 'page' => e($page->name)]))
            ->body($address === null ? __('capell-form-builder::placement.placed_hidden') : __('capell-form-builder::placement.placed_live'))
            ->success()
            ->persistent()
            ->actions([
                $address === null
                    ? Action::make('edit-page')
                        ->label(__('capell-form-builder::placement.edit_page'))
                        ->url(AdminSurfaceLookup::resource(ResourceEnum::Page)::getUrl('edit', ['record' => $page]))
                        ->button()
                    : Action::make('view-page')
                        ->label(__('capell-form-builder::placement.view_page'))
                        ->url($address)
                        ->openUrlInNewTab()
                        ->button(),
            ])
            ->send();
    }
}
