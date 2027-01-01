<?php

declare(strict_types=1);

namespace Capell\FormBuilder\Livewire;

use Capell\Core\Models\Site;
use Capell\FormBuilder\Actions\BuildFormAgentToolManifestAction;
use Capell\FormBuilder\Actions\BuildFormComponentValidationRulesAction;
use Capell\FormBuilder\Actions\BuildFormValidationAttributesAction;
use Capell\FormBuilder\Actions\CalculateFormFieldValuesAction;
use Capell\FormBuilder\Actions\CreateFormPaymentCheckoutRedirectUrlAction;
use Capell\FormBuilder\Actions\CreateSubmissionAction;
use Capell\FormBuilder\Actions\DispatchUnstoredFormSubmissionAction;
use Capell\FormBuilder\Actions\GuardFormSubmissionRateLimitAction;
use Capell\FormBuilder\Actions\ResolveFormComponentFormAction;
use Capell\FormBuilder\Actions\ResolveFormComponentStepStateAction;
use Capell\FormBuilder\Actions\ResolveFormInitialValuesAction;
use Capell\FormBuilder\Actions\ResolveSafeSuccessRedirectUrlAction;
use Capell\FormBuilder\Actions\ResolveVisibleFormFieldsAction;
use Capell\FormBuilder\Contracts\SpamProtectionProvider;
use Capell\FormBuilder\Data\FormComponentStepStateData;
use Capell\FormBuilder\Data\FormFieldData;
use Capell\FormBuilder\Data\FormSettingsData;
use Capell\FormBuilder\Data\FormStepData;
use Capell\FormBuilder\Data\SubmissionMetaData;
use Capell\FormBuilder\Enums\FormFieldType;
use Capell\FormBuilder\Models\Form;
use Capell\FormBuilder\Support\FormRequestContext;
use Capell\FormBuilder\Support\SpamProtection\TurnstileSpamProtectionProvider;
use Capell\Frontend\Actions\Performance\RecordExtensionRenderContributionAction;
use Capell\Frontend\Facades\Frontend;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;
use Spatie\LaravelData\DataCollection;
use Throwable;

final class FormComponent extends Component
{
    use WithFileUploads;

    private const string PackageName = 'capell-app/form-builder';

    /** @var array<string, mixed> */
    public array $data = [];

    /** Set by the server only: the form on the page is the form that is sent. */
    #[Locked]
    public string $formReference = '';

    #[Locked]
    public string $instanceId = '';

    #[Locked]
    public bool $withoutName = false;

    #[Locked]
    public bool $withoutDescription = false;

    public bool $submitted = false;

    public string $currentStepKey = '';

    private ?Form $resolvedForm = null;

    private bool $formResolved = false;

    /**
     * @param  array<string, mixed>  $initialValues
     */
    public function mount(
        int|string|null $handle = null,
        ?string $instanceId = null,
        ?string $formReference = null,
        array $initialValues = [],
        bool $withoutName = false,
        bool $withoutDescription = false,
    ): void {
        $this->withoutName = $withoutName;
        $this->withoutDescription = $withoutDescription;
        $this->instanceId = $this->resolveInstanceId($instanceId);
        $this->formReference = is_string($formReference) ? $formReference : '';
        $this->resolvedForm = ResolveFormComponentFormAction::run($handle, $this->formReference, $this->currentSite());
        $this->formResolved = true;

        if ($this->resolvedForm instanceof Form) {
            $this->formReference = ResolveFormComponentFormAction::referenceFor($this->resolvedForm);
        }

        foreach ($this->allFields() as $field) {
            $this->data[$field->key] = $this->defaultValueForField($field);
        }

        if ($this->resolvedForm instanceof Form) {
            $this->data = [
                ...$this->data,
                ...ResolveFormInitialValuesAction::run($this->resolvedForm, $initialValues),
            ];
        }

        $this->currentStepKey = $this->stepState()->currentStepKey;
    }

    /** Shows a worked-out total as soon as the answers it needs are there, and not only after sending. */
    public function updatedData(): void
    {
        $form = $this->form();

        if (! $form instanceof Form) {
            return;
        }

        try {
            $this->data = CalculateFormFieldValuesAction::run($form, $this->data);
        } catch (ValidationException) {
            // Sending the form reports a value that cannot be worked out, at its field.
        }
    }

    public function nextStep(): void
    {
        $form = $this->form();
        $currentStep = $this->stepState()->currentStep;

        if (! $form instanceof Form || ! $currentStep instanceof FormStepData) {
            return;
        }

        $this->validate(
            BuildFormComponentValidationRulesAction::run($form, $this->data, $currentStep->fields),
            [],
            BuildFormValidationAttributesAction::run($form, $this->data, 'data.'),
        );

        $nextStep = $this->stepState()->stepAfter($currentStep->key);

        if ($nextStep instanceof FormStepData) {
            $this->currentStepKey = $nextStep->key;
        }
    }

    /**
     * Lets the error summary take a visitor back to a step whose answer needs fixing.
     */
    public function goToStep(string $stepKey): void
    {
        $step = $this->stepState()->steps->first(static fn (FormStepData $step): bool => $step->key === $stepKey);

        $form = $this->form();

        if (! $step instanceof FormStepData || ! $form instanceof Form) {
            return;
        }

        $this->currentStepKey = $step->key;

        // Arriving from the summary, the visitor still needs to see what is wrong on this step.
        try {
            $this->validate(
                BuildFormComponentValidationRulesAction::run($form, $this->data, $step->fields),
                [],
                BuildFormValidationAttributesAction::run($form, $this->data, 'data.'),
            );
        } catch (ValidationException) {
            // The errors are now on the error bag for this step's fields.
        }
    }

    public function previousStep(): void
    {
        $previousStep = $this->stepState()->stepBefore($this->currentStepKey);

        if ($previousStep instanceof FormStepData) {
            $this->currentStepKey = $previousStep->key;
        }
    }

    public function submit(): void
    {
        $form = $this->form();

        if (! $form instanceof Form) {
            return;
        }

        if (! $this->isFinalStep()) {
            $this->nextStep();

            return;
        }

        $metadata = $this->metadata();
        $settings = $this->settings();
        $rateLimit = GuardFormSubmissionRateLimitAction::make();
        $rateLimit->guardAddress($form, request());

        if (! $this->hasTriggeredHoneypot()) {
            try {
                $this->data = CalculateFormFieldValuesAction::run($form, $this->data);
            } catch (ValidationException $validationException) {
                throw $this->normalizeActionValidationException($validationException);
            }

            $this->validate(
                BuildFormComponentValidationRulesAction::run($form, $this->data),
                [],
                BuildFormValidationAttributesAction::run($form, $this->data, 'data.'),
            );

            // Only a valid submission can send mail, so only it spends the recipients' hourly budget. A honeypot
            // hit sends nothing, and counting it would let a bot lock a victim's address out of the form.
            $rateLimit->guardRecipients($form, $this->allFields(), $this->data);
        }

        try {
            if ($settings->storeSubmissions) {
                $submission = CreateSubmissionAction::run(
                    form: $form,
                    input: $this->data,
                    meta: $metadata,
                );

                $checkoutUrl = CreateFormPaymentCheckoutRedirectUrlAction::run($submission);
                $this->submitted = true;
                $this->reset('data');

                if ($checkoutUrl !== null) {
                    $this->redirect($checkoutUrl);

                    return;
                }

                $this->redirectAfterSuccess($settings);

                return;
            }

            DispatchUnstoredFormSubmissionAction::run(
                form: $form,
                input: $this->data,
                meta: $metadata,
            );
        } catch (ValidationException $validationException) {
            throw $this->normalizeActionValidationException($validationException);
        }

        $this->submitted = true;
        $this->reset('data');
        $this->redirectAfterSuccess($settings);
    }

    public function render(): View
    {
        $form = $this->form();

        if ($form instanceof Form) {
            $this->recordNonCacheableRenderContribution();
        }

        return view('capell-form-builder::livewire.form', [
            'agentToolManifest' => BuildFormAgentToolManifestAction::run(
                $this->stepState()->steps,
                $this->allFields(),
                'capell-form-' . $this->instanceId,
            ),
            'fields' => $this->fields(),
            'errorSteps' => $this->stepState()->steps,
            'form' => $form,
            'formInstanceId' => $this->instanceId,
            'currentStep' => $this->stepState()->currentStep,
            'currentStepIndex' => $this->stepState()->currentStepIndex,
            'hasPaymentField' => $this->hasPaymentField(),
            'liveFieldKeys' => $this->liveFieldKeys(),
            'settings' => $this->settings(),
            'steps' => $this->stepState()->steps,
            'turnstile' => $this->turnstileWidget(),
        ]);
    }

    /**
     * @return array{site_key: string, token_field: string}|null
     */
    private function turnstileWidget(): ?array
    {
        if (! (bool) config('capell-form-builder.spam_protection.enabled', false)
            || ! resolve(SpamProtectionProvider::class) instanceof TurnstileSpamProtectionProvider) {
            return null;
        }

        $siteKey = config('capell-form-builder.spam_protection.turnstile.site_key');
        $tokenField = config('capell-form-builder.spam_protection.token_field', 'cf-turnstile-response');

        if (! is_string($siteKey) || trim($siteKey) === '') {
            return null;
        }

        return [
            'site_key' => trim($siteKey),
            'token_field' => is_string($tokenField) && trim($tokenField) !== '' ? $tokenField : 'cf-turnstile-response',
        ];
    }

    private function form(): ?Form
    {
        if (! $this->formResolved) {
            $this->resolvedForm = ResolveFormComponentFormAction::run(null, $this->formReference, $this->currentSite());
            $this->formResolved = true;
        }

        return $this->resolvedForm;
    }

    private function resolveInstanceId(?string $instanceId): string
    {
        if ($instanceId !== null && trim($instanceId) !== '') {
            $normalizedInstanceId = Str::slug($instanceId);

            if ($normalizedInstanceId !== '') {
                return $normalizedInstanceId;
            }
        }

        return (string) Str::uuid();
    }

    private function defaultValueForField(FormFieldData $field): mixed
    {
        if ($field->type === FormFieldType::Payment && is_int($field->paymentAmountCents) && $field->paymentAmountCents > 0) {
            return $field->paymentAmountCents;
        }

        return $field->defaultValue;
    }

    /**
     * @return Collection<int, FormFieldData>
     */
    private function allFields(): Collection
    {
        $fields = $this->form()?->schema;

        if ($fields instanceof DataCollection) {
            return new Collection($fields->toCollection()->all());
        }

        return collect();
    }

    /**
     * @return Collection<int, FormFieldData>
     */
    private function fields(): Collection
    {
        $currentStep = $this->stepState()->currentStep;

        if ($currentStep instanceof FormStepData) {
            return $currentStep->fields;
        }

        return $this->visibleFields();
    }

    /**
     * @return Collection<int, FormFieldData>
     */
    private function visibleFields(): Collection
    {
        $form = $this->form();

        return $form instanceof Form
            ? ResolveVisibleFormFieldsAction::run($form, $this->data)
            : collect();
    }

    /**
     * The fields whose answer decides whether another field shows, or what a worked-out field says.
     *
     * @return list<string>
     */
    private function liveFieldKeys(): array
    {
        $keys = [];

        foreach ($this->allFields() as $field) {
            foreach ($field->visibilityConditions() as $condition) {
                $keys[] = $condition->fieldKey;
            }

            if ($field->type === FormFieldType::Calculation) {
                preg_match_all('/[a-zA-Z_][a-zA-Z0-9_]*/', $field->calculationExpression ?? '', $matches);
                $keys = [...$keys, ...$matches[0]];
            }
        }

        return array_values(array_unique($keys));
    }

    private function isFinalStep(): bool
    {
        return $this->stepState()->isFinalStep();
    }

    private function stepState(): FormComponentStepStateData
    {
        $form = $this->form();

        if (! $form instanceof Form) {
            return FormComponentStepStateData::empty();
        }

        $state = ResolveFormComponentStepStateAction::run($form, $this->data, $this->currentStepKey);
        $this->currentStepKey = $state->currentStepKey;

        return $state;
    }

    private function settings(): FormSettingsData
    {
        $form = $this->form();

        return $form?->settings instanceof FormSettingsData
            ? $form->settings
            : new FormSettingsData(successMessage: __('capell-form-builder::message.form_submitted'));
    }

    private function redirectAfterSuccess(FormSettingsData $settings): void
    {
        $redirectUrl = ResolveSafeSuccessRedirectUrlAction::run($settings->successRedirectUrl);

        if ($redirectUrl !== null) {
            $this->redirect($redirectUrl);
        }
    }

    private function metadata(): SubmissionMetaData
    {
        $request = request();
        $settings = $this->settings();

        return new SubmissionMetaData(
            ipAddress: $settings->collectIpAddress ? $request->ip() : null,
            userAgent: $settings->collectUserAgent ? $request->userAgent() : null,
            url: FormRequestContext::url(),
            referer: $request->headers->get('referer'),
        );
    }

    private function hasPaymentField(): bool
    {
        return $this->visibleFields()
            ->contains(static fn (FormFieldData $field): bool => $field->type === FormFieldType::Payment);
    }

    private function hasTriggeredHoneypot(): bool
    {
        foreach ($this->visibleFields() as $field) {
            if (! $field->type->isSpamTrap()) {
                continue;
            }

            if (filled($this->data[$field->key] ?? null)) {
                return true;
            }
        }

        return false;
    }

    private function normalizeActionValidationException(ValidationException $exception): ValidationException
    {
        $messages = [];

        foreach ($exception->errors() as $key => $fieldMessages) {
            $fieldKey = (string) $key;
            $messages[str_starts_with($fieldKey, 'data.') ? $fieldKey : 'data.' . $fieldKey] = $fieldMessages;
        }

        return ValidationException::withMessages($messages);
    }

    private function currentSite(): ?Site
    {
        try {
            $site = Frontend::site();

            return $site instanceof Site ? $site : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function recordNonCacheableRenderContribution(): void
    {
        RecordExtensionRenderContributionAction::run(
            packageName: self::PackageName,
            surface: 'frontend',
            contributionType: 'livewire-component',
            contributionClass: self::class,
            elapsedMilliseconds: 0.0,
            frontendRenderBudgetMs: 20,
            cacheTags: ['form-builder'],
            cacheable: false,
            sensitiveOutput: false,
            variesBy: ['site', 'locale'],
        );
    }
}
