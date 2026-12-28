<?php

declare(strict_types=1);

namespace Capell\FormBuilder\Providers;

use Capell\Admin\Contracts\Dashboard\DashboardContentCountContributor;
use Capell\Admin\Data\AdminSurfaceContributionData;
use Capell\Admin\Data\MarketingStudioActionData;
use Capell\Admin\Enums\MarketingStudioSectionEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Core\Actions\RegisterBlazeOptimizedViewsAction;
use Capell\Core\Contracts\Capabilities\FormCatalogue;
use Capell\Core\Contracts\Privacy\RetainsSiteRecords;
use Capell\Core\Contracts\SiteSpec\SiteSpecApplier;
use Capell\Core\Data\RenderableDefinitionData;
use Capell\Core\Data\VendorAssetData;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Site;
use Capell\Core\Support\Capabilities\CapabilityRegistry;
use Capell\Core\Support\Packages\AbstractPackageServiceProvider;
use Capell\Core\Support\Packages\RouteGroupIsolation;
use Capell\Core\Support\Privacy\PrivacySubjectRegistry;
use Capell\Core\Support\Renderables\RenderableRegistry;
use Capell\FormBuilder\Actions\ApplyFormSiteSpecAction;
use Capell\FormBuilder\Actions\DeleteSiteSubmissionsAction;
use Capell\FormBuilder\Actions\InstallThemeDemoFormsAction;
use Capell\FormBuilder\Bridges\LayoutBuilder\FormBuilderLayoutBuilderBridge;
use Capell\FormBuilder\Console\Commands\ExportSubmissionsCommand;
use Capell\FormBuilder\Console\Commands\PruneExpiredFormSubmissionsCommand;
use Capell\FormBuilder\Console\Commands\RecoverSubmissionDeliveriesCommand;
use Capell\FormBuilder\Console\Commands\SeedFormBuilderScreenshotFixtureCommand;
use Capell\FormBuilder\Contracts\FormBuilderWebhookHostResolver;
use Capell\FormBuilder\Contracts\SpamProtectionProvider;
use Capell\FormBuilder\Enums\LivewireComponentEnum;
use Capell\FormBuilder\Enums\ResourceEnum;
use Capell\FormBuilder\Filament\Resources\Forms\FormResource;
use Capell\FormBuilder\Filament\Resources\Submissions\SubmissionResource;
use Capell\FormBuilder\Livewire\FormComponent;
use Capell\FormBuilder\Livewire\FormElementComponent;
use Capell\FormBuilder\Models\Form;
use Capell\FormBuilder\Models\Submission;
use Capell\FormBuilder\Policies\FormPolicy;
use Capell\FormBuilder\Policies\SubmissionPolicy;
use Capell\FormBuilder\Support\Capabilities\SiteFormCatalogue;
use Capell\FormBuilder\Support\Dashboard\FormBuilderDashboardContentCountContributor;
use Capell\FormBuilder\Support\DnsFormBuilderWebhookHostResolver;
use Capell\FormBuilder\Support\FormRequestContext;
use Capell\FormBuilder\Support\FormSubmissionThrottle;
use Capell\FormBuilder\Support\Privacy\FormBuilderPrivacyContributor;
use Capell\FormBuilder\Support\Privacy\FormBuilderSiteRecordRetainer;
use Capell\FormBuilder\Support\SpamProtection\NullSpamProtectionProvider;
use Composer\InstalledVersions;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

use function Livewire\on;

use Override;
use Spatie\LaravelPackageTools\Package;

final class FormBuilderServiceProvider extends AbstractPackageServiceProvider
{
    public static string $name = 'capell-form-builder';

    public static string $packageName = 'capell-app/form-builder';

    #[Override]
    public function configurePackage(Package $package): void
    {
        $package
            ->name(self::$name)
            ->hasConfigFile()
            ->hasViews(self::$name)
            ->hasTranslations()
            ->hasCommand(ExportSubmissionsCommand::class)
            ->hasCommand(PruneExpiredFormSubmissionsCommand::class)
            ->hasCommand(RecoverSubmissionDeliveriesCommand::class)
            ->hasCommand(SeedFormBuilderScreenshotFixtureCommand::class)
            ->hasMigrations([
                '2026_05_10_190849_01_create_form-builder_table',
                '2026_05_10_190849_02_create_submissions_table',
                '2026_07_12_000001_add_retention_to_submissions_table',
                '2026_11_12_000001_add_subject_and_delivery_to_submissions_table',
                '2026_11_19_000001_add_payment_rail_to_submissions_table',
                '2026_11_26_000001_add_erasure_requested_at_to_submissions_table',
                '2026_11_27_000001_restrict_form_deletion_while_submissions_remain',
                '2026_11_27_000002_restrict_site_deletion_while_submissions_remain',
                '2026_11_27_000003_mark_submissions_kept_by_earlier_erasures',
            ]);
    }

    #[Override]
    public function registeringPackage(): void
    {
        parent::registeringPackage();

        $this->app->singleton(FormBuilderWebhookHostResolver::class, DnsFormBuilderWebhookHostResolver::class);
        $this->app->singleton(SpamProtectionProvider::class, function (): SpamProtectionProvider {
            $provider = config('capell-form-builder.spam_protection.provider', NullSpamProtectionProvider::class);

            if (! is_string($provider) || ! class_exists($provider)) {
                return new NullSpamProtectionProvider;
            }

            $instance = $this->app->make($provider);

            return $instance instanceof SpamProtectionProvider
                ? $instance
                : new NullSpamProtectionProvider;
        });
    }

    #[Override]
    protected function isLivewireV3(): bool
    {
        if (! class_exists(InstalledVersions::class) || ! InstalledVersions::isInstalled('livewire/livewire')) {
            return true;
        }

        $version = InstalledVersions::getVersion('livewire/livewire');

        if (! is_string($version)) {
            return true;
        }

        return version_compare($version, '0.0.0', '<');
    }

    #[Override]
    protected function bootInstalledRuntime(): void
    {
        // Activation can occur inside another package's or Filament's route group.
        RouteGroupIsolation::run($this->app->make(Router::class), function (): void {
            $this->loadRoutesFrom(__DIR__ . '/../../routes/payments.php');
        });
        Gate::policy(Form::class, FormPolicy::class);
        Gate::policy(Submission::class, SubmissionPolicy::class);
        // The database refuses to delete a site that still has submissions; they go first, through the delete routine.
        Site::deleting(static function (Site $site): void {
            if ($site->isForceDeleting()) {
                DeleteSiteSubmissionsAction::run($site);
            }
        });
        // Other packages list and offer this site's forms through Core's contract.
        $this->app->make(CapabilityRegistry::class)->provide(FormCatalogue::class, SiteFormCatalogue::class);
        $this->app->tag([ApplyFormSiteSpecAction::class], SiteSpecApplier::TAG);
        Relation::morphMap([
            'form' => Form::class,
            'form_submission' => Submission::class,
        ], merge: true);

        if (config('capell-form-builder.retention.schedule_enabled', true) === true) {
            $this->registerSchedule(static function (Schedule $schedule): void {
                $schedule->command('capell:form-builder:prune')->daily()->withoutOverlapping();
            });
        }

        $this->registerSchedule(static function (Schedule $schedule): void {
            $schedule->command('capell:form-builder:recover-deliveries')->everyFiveMinutes()->withoutOverlapping();
        });

        $this
            ->registerModels()
            ->registerThrottles()
            ->registerPackageAssets()
            ->registerBlazeComponents()
            ->registerRenderables()
            ->registerResources()
            ->registerMarketingStudioActions()
            ->registerPrivacyContributors()
            ->registerDashboardContentCounts()
            ->registerPackageLivewireComponents()
            ->registerBladeComponents()
            ->registerLayoutBuilderWidget()
            ->registerThemeDemoForms();
    }

    /**
     * With Layout Builder installed, editors can add a widget that shows a
     * chosen form; without it, nothing here loads a Layout Builder class.
     */
    private function registerThrottles(): self
    {
        FormSubmissionThrottle::register();

        return $this;
    }

    private function registerLayoutBuilderWidget(): self
    {
        if (! CapellCore::isPackageAvailable('capell-app/layout-builder')) {
            return $this;
        }

        if (! CapellCore::isPackageInstalled('capell-app/layout-builder')) {
            return $this;
        }

        FormBuilderLayoutBuilderBridge::register($this->app);

        return $this;
    }

    private function registerThemeDemoForms(): self
    {
        Event::listen(
            'capell.theme-demo.forms',
            static function (int|string $siteId, string $formsPayload): void {
                InstallThemeDemoFormsAction::run(
                    siteId: $siteId,
                    formsPayload: $formsPayload,
                );
            },
        );

        return $this;
    }

    private function registerDashboardContentCounts(): self
    {
        $this->app->tag([FormBuilderDashboardContentCountContributor::class], DashboardContentCountContributor::TAG);

        return $this;
    }

    private function registerPrivacyContributors(): self
    {
        $this->app->tag([FormBuilderPrivacyContributor::class], PrivacySubjectRegistry::EXPORTER_TAG);
        $this->app->tag([FormBuilderPrivacyContributor::class], PrivacySubjectRegistry::ERASER_TAG);
        $this->app->tag([FormBuilderSiteRecordRetainer::class], RetainsSiteRecords::TAG);

        return $this;
    }

    private function registerModels(): self
    {
        $this->surface()->models([
            Form::class,
            Submission::class,
        ]);

        return $this;
    }

    private function registerPackageAssets(): self
    {
        CapellCore::registerVendorAsset(
            VendorAssetData::tailwindSource('resources/views/**/*.blade.php', self::$packageName),
        );

        return $this;
    }

    private function registerBlazeComponents(): self
    {
        RegisterBlazeOptimizedViewsAction::run(__DIR__ . '/../../resources/views/components');

        return $this;
    }

    private function registerResources(): self
    {
        foreach (ResourceEnum::cases() as $resource) {
            if (! class_exists($resource->value)) {
                continue;
            }

            CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::resource(
                class: $resource->value,
                group: $resource->name,
            ));
        }

        return $this;
    }

    private function registerMarketingStudioActions(): self
    {
        CapellAdmin::registerMarketingStudioAction(new MarketingStudioActionData(
            key: 'form-builder.forms',
            label: fn (): string => __('capell-form-builder::navigation.forms'),
            url: fn (): string => FormResource::getUrl(),
            section: MarketingStudioSectionEnum::Forms,
            icon: 'heroicon-o-clipboard-document-list',
            sort: 9,
        ));

        CapellAdmin::registerMarketingStudioAction(new MarketingStudioActionData(
            key: 'form-builder.submissions',
            label: fn (): string => __('capell-form-builder::navigation.submissions'),
            url: fn (): string => SubmissionResource::getUrl(),
            section: MarketingStudioSectionEnum::Forms,
            icon: 'heroicon-o-inbox-stack',
            sort: 10,
        ));

        return $this;
    }

    private function registerRenderables(): self
    {
        resolve(RenderableRegistry::class)->register(new RenderableDefinitionData(
            key: 'capell-form-builder::block.form',
            type: 'layout-block',
            livewire: FormComponent::class,
        ));

        resolve(RenderableRegistry::class)->register(new RenderableDefinitionData(
            key: LivewireComponentEnum::FormElement->value,
            type: 'form-field',
            livewire: FormElementComponent::class,
        ));

        return $this;
    }

    private function registerPackageLivewireComponents(): self
    {
        on('snapshot-verified', FormRequestContext::captureVerifiedSnapshot(...));
        on('dehydrate', FormRequestContext::dehydrate(...));

        Livewire::component(LivewireComponentEnum::PublicFormFields->value, FormComponent::class);
        Livewire::component(LivewireComponentEnum::PublicForm->value, FormElementComponent::class);

        if ($this->isLivewireV3()) {
            foreach (LivewireComponentEnum::getComponents() as $name => $component) {
                if ($component === null) {
                    continue;
                }

                if (! class_exists($component)) {
                    continue;
                }

                Livewire::component($name, $component);
            }
        } else {
            Livewire::addNamespace(
                namespace: 'capell-form-builder',
                classNamespace: 'Capell\\FormBuilder\\Livewire',
                classPath: __DIR__ . '/../Livewire',
                classViewPath: __DIR__ . '/../../resources/views/livewire',
            );
        }

        return $this;
    }

    private function registerBladeComponents(): self
    {
        Blade::componentNamespace('Capell\\FormBuilder\\View\\Components', 'capell-form-builder');
        Blade::anonymousComponentNamespace('Capell\\FormBuilder\\View\\Components');

        return $this;
    }
}
