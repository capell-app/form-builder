<?php

declare(strict_types=1);

use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\FormBuilder\Filament\Clusters\FormBuilderCluster;
use Capell\FormBuilder\Filament\Resources\Forms\FormResource;
use Capell\FormBuilder\Filament\Resources\Submissions\SubmissionResource;

it('shows form builder as one Marketing sidebar item with its two screens inside the cluster', function (): void {
    expect(FormBuilderCluster::getNavigationGroup())->toBe(NavigationGroupEnum::Marketing)
        ->and(FormBuilderCluster::getNavigationLabel())->toBe('Form builder')
        ->and(FormResource::getCluster())->toBe(FormBuilderCluster::class)
        ->and(SubmissionResource::getCluster())->toBe(FormBuilderCluster::class)
        ->and(FormResource::getNavigationGroup())->toBeNull()
        ->and(SubmissionResource::getNavigationGroup())->toBeNull()
        // Catches: a screen sharing the cluster's name, so the breadcrumb repeats it.
        ->and(FormResource::getPluralModelLabel())->not->toBe(FormBuilderCluster::getClusterBreadcrumb());
});

it('keeps the clustered form builder screens at their existing admin addresses', function (): void {
    // The cluster adds its own slug in front, so screen slugs leave the package prefix out.
    expect(FormBuilderCluster::getSlug() . '/' . FormResource::getSlug())->toBe('form-builder/forms')
        ->and(FormBuilderCluster::getSlug() . '/' . SubmissionResource::getSlug())->toBe('form-builder/submissions');
});
