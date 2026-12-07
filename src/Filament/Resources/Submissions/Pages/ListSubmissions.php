<?php

declare(strict_types=1);

namespace Capell\FormBuilder\Filament\Resources\Submissions\Pages;

use Capell\FormBuilder\Enums\SubmissionStatus;
use Capell\FormBuilder\Filament\Resources\Submissions\SubmissionResource;
use Capell\FormBuilder\Models\Submission;
use Capell\FormBuilder\Support\SubmissionSiteAccess;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Override;

final class ListSubmissions extends ListRecords
{
    protected static string $resource = SubmissionResource::class;

    /** @return array<string, Tab> */
    #[Override]
    public function getTabs(): array
    {
        /** @var Builder<Model> $query */
        $query = Submission::query();
        $new = SubmissionSiteAccess::applyToQuery($query)
            ->where('status', SubmissionStatus::New)
            ->count();

        $tab = fn (SubmissionStatus $status): Tab => Tab::make(__('capell-form-builder::generic.submission_status.' . $status->value))
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', $status));

        return [
            'all' => Tab::make(__('capell-admin::generic.all')),
            'new' => $tab(SubmissionStatus::New)
                ->badge($new ?: null)
                ->badgeColor('warning'),
            'read' => $tab(SubmissionStatus::Read),
            'archived' => $tab(SubmissionStatus::Archived),
        ];
    }
}
