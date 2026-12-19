<?php

declare(strict_types=1);

namespace Capell\FormBuilder\Tests;

use Capell\Admin\Providers\AdminServiceProvider;
use Capell\Admin\Providers\Filament\AdminPanelProvider;
use Capell\Core\Facades\CapellCore;
use Capell\FormBuilder\Models\Form;
use Capell\FormBuilder\Models\Submission;
use Capell\FormBuilder\Providers\FormBuilderServiceProvider;
use Capell\Frontend\Providers\FrontendServiceProvider;
use Capell\Payments\Providers\PaymentsServiceProvider;
use Capell\Tests\AbstractTestCase;
use Capell\Tests\Support\ManifestProviders;
use Livewire\LivewireServiceProvider;
use Override;

class FormBuilderTestCase extends AbstractTestCase
{
    protected function getPackageServiceName(): string
    {
        return 'capell-form-builder';
    }

    /**
     * @return class-string[]
     */
    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return [
            ...parent::getPackageProviders($app),
            FrontendServiceProvider::class,
            AdminServiceProvider::class,
            ...ManifestProviders::for('payments'),
            FormBuilderServiceProvider::class,
            LivewireServiceProvider::class,
            AdminPanelProvider::class,
        ];
    }

    #[Override]
    protected function getEnvironmentSetUp(mixed $app): void
    {
        parent::getEnvironmentSetUp($app);

        CapellCore::forcePackageInstalled(AdminServiceProvider::$packageName);
        CapellCore::forcePackageInstalled(PaymentsServiceProvider::$packageName);
        CapellCore::forcePackageInstalled(FormBuilderServiceProvider::$packageName);
        CapellCore::registerModels([
            Form::class,
            Submission::class,
        ]);
    }
}
