<?php

declare(strict_types=1);

namespace Capell\FormBuilder\Filament\Resources\Submissions;

use BackedEnum;
use Capell\Admin\Filament\ListKit\Contracts\DeclaresListKit;
use Capell\Admin\Filament\ListKit\ListKitChart;
use Capell\Admin\Filament\ListKit\ListKitTile;
use Capell\FormBuilder\Enums\SubmissionStatus;
use Capell\FormBuilder\Filament\Clusters\FormBuilderCluster;
use Capell\FormBuilder\Filament\Resources\Submissions\Pages\ListSubmissions;
use Capell\FormBuilder\Filament\Resources\Submissions\Tables\SubmissionsTable;
use Capell\FormBuilder\Models\Submission;
use Capell\FormBuilder\Support\SubmissionSiteAccess;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Override;

final class SubmissionResource extends Resource implements DeclaresListKit
{
    protected static ?string $cluster = FormBuilderCluster::class;

    protected static ?string $slug = 'submissions';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInbox;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::Inbox;

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'id';

    #[Override]
    public static function form(Schema $schema): Schema
    {
        return $schema;
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return SubmissionsTable::configure($table);
    }

    #[Override]
    public static function getModel(): string
    {
        return Submission::class;
    }

    #[Override]
    public static function getEloquentQuery(): Builder
    {
        return SubmissionSiteAccess::applyToQuery(parent::getEloquentQuery()->with(['form', 'site']));
    }

    /** The submissions the table lists by default: its Hide spam filter starts switched on. */
    #[Override]
    public static function listKitQuery(): Builder
    {
        return self::getEloquentQuery()->setEagerLoads([])->where('status', '!=', SubmissionStatus::Spam->value);
    }

    #[Override]
    public static function listKitTiles(): array
    {
        $tile = static fn (SubmissionStatus $status, string $icon, string $color): ListKitTile => ListKitTile::make($status->value)
            ->label((string) __('capell-form-builder::generic.submission_status.' . $status->value))
            ->icon($icon)
            ->color($color)
            ->query(static fn (Builder $query): Builder => $query->where('status', $status->value))
            ->filters(['status' => ['value' => $status->value]]);

        return [
            ListKitTile::make('all')
                ->label((string) __('capell-admin::generic.all'))
                ->icon('heroicon-o-inbox'),
            $tile(SubmissionStatus::New, 'heroicon-o-envelope', 'warning'),
            $tile(SubmissionStatus::Read, 'heroicon-o-envelope-open', 'primary'),
            $tile(SubmissionStatus::Archived, 'heroicon-o-archive-box', 'gray'),
        ];
    }

    #[Override]
    public static function listKitChart(): ?ListKitChart
    {
        return null;
    }

    #[Override]
    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof Authenticatable && Gate::forUser($user)->allows('viewAny', Submission::class);
    }

    #[Override]
    public static function canViewAny(): bool
    {
        $user = auth()->user();

        return $user instanceof Authenticatable && Gate::forUser($user)->allows('viewAny', Submission::class);
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('capell-form-builder::navigation.submissions');
    }

    #[Override]
    public static function getModelLabel(): string
    {
        return (string) __('capell-form-builder::navigation.submission');
    }

    #[Override]
    public static function getPluralModelLabel(): string
    {
        return (string) __('capell-form-builder::navigation.submissions');
    }

    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListSubmissions::route('/'),
        ];
    }
}
