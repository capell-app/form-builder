<?php

declare(strict_types=1);

namespace Capell\FormBuilder\Support\Dashboard;

use Capell\Admin\Contracts\Dashboard\DashboardContentCountContributor;
use Capell\Admin\Data\Dashboard\DashboardContentCountData;
use Capell\FormBuilder\Enums\SubmissionStatus;
use Capell\FormBuilder\Filament\Resources\Submissions\SubmissionResource;
use Capell\FormBuilder\Models\Submission;
use Capell\FormBuilder\Support\SubmissionSiteAccess;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Override;

/** Adds an "Unread messages" tile to the dashboard for people who can open form submissions. */
final class FormBuilderDashboardContentCountContributor implements DashboardContentCountContributor
{
    #[Override]
    public function counts(Authenticatable $actor, ?int $siteId): array
    {
        if (! Gate::forUser($actor)->allows('viewAny', Submission::class)) {
            return [];
        }

        /** @var Builder<Model> $submissions */
        $submissions = Submission::query();
        $unread = SubmissionSiteAccess::applyToQuery($submissions, $actor)
            ->when($siteId !== null, fn ($query) => $query->where('site_id', $siteId))
            ->where('status', SubmissionStatus::New->value)
            ->count();

        return [
            new DashboardContentCountData(
                key: 'unread-messages',
                label: __('capell-form-builder::widget.dashboard_unread_messages'),
                count: $unread,
                url: SubmissionResource::getUrl('index', [
                    'filters' => [
                        'status' => ['value' => SubmissionStatus::New->value],
                        ...($siteId !== null ? ['site_id' => ['value' => $siteId]] : []),
                    ],
                ]),
                sort: 30,
            ),
        ];
    }
}
