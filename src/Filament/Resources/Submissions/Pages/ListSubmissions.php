<?php

declare(strict_types=1);

namespace Capell\FormBuilder\Filament\Resources\Submissions\Pages;

use Capell\Admin\Filament\ListKit\ListKit;
use Capell\FormBuilder\Filament\Resources\Submissions\SubmissionResource;
use Filament\Resources\Pages\ListRecords;
use Override;

final class ListSubmissions extends ListRecords
{
    protected static string $resource = SubmissionResource::class;

    #[Override]
    public function getHeaderWidgetsColumns(): int
    {
        return 1;
    }

    #[Override]
    protected function getHeaderWidgets(): array
    {
        return ListKit::headerWidgets(SubmissionResource::class);
    }
}
