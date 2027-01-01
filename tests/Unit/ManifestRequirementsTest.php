<?php

declare(strict_types=1);

use Capell\Core\Contracts\Extensions\RegistersExtensionAdminResource;
use Capell\Core\Contracts\Extensions\RegistersExtensionFrontendComponent;
use Capell\Core\Contracts\Extensions\RegistersExtensionRoute;
use Capell\FormBuilder\Actions\BuildFormAgentToolManifestAction;
use Capell\FormBuilder\Actions\BuildFormStepsAction;
use Capell\FormBuilder\Actions\BuildFormValidationRulesAction;
use Capell\FormBuilder\Actions\BuildSubmissionPayloadDataAction;
use Capell\FormBuilder\Actions\CalculateFormFieldValuesAction;
use Capell\FormBuilder\Actions\CalculateSubmissionSpamScoreAction;
use Capell\FormBuilder\Actions\CreateFormPaymentCheckoutRedirectUrlAction;
use Capell\FormBuilder\Actions\CreateFormPaymentCheckoutUrlAction;
use Capell\FormBuilder\Actions\CreateSubmissionAction;
use Capell\FormBuilder\Actions\DispatchUnstoredFormSubmissionAction;
use Capell\FormBuilder\Actions\EvaluateFormFieldVisibilityAction;
use Capell\FormBuilder\Actions\ResolveVisibleFormFieldsAction;
use Capell\FormBuilder\Bridges\Payments\CreateFormPaymentCheckoutSessionAction;
use Capell\FormBuilder\Filament\Resources\Forms\FormResource;
use Capell\FormBuilder\Filament\Resources\Submissions\SubmissionResource;
use Capell\FormBuilder\Livewire\FormElementComponent;
use Capell\FormBuilder\Manifest\FormBuilderPaymentRoutesContribution;
use Capell\FormBuilder\Manifest\FormElementComponentContribution;
use Capell\FormBuilder\Manifest\FormModelContribution;
use Capell\FormBuilder\Manifest\FormResourceContribution;
use Capell\FormBuilder\Manifest\SubmissionModelContribution;
use Capell\FormBuilder\Manifest\SubmissionResourceContribution;
use Capell\FormBuilder\Models\Form;
use Capell\FormBuilder\Models\Submission;
use Illuminate\Support\Facades\File;

describe('form-builder capell.json manifest', function (): void {
    it('declares requires using full composer package names', function (): void {
        $manifest = formBuilderManifest();

        $requires = $manifest['dependencies']['requires'];

        foreach ($requires as $requirement) {
            expect($requirement)->toContain('/');
        }
    });

    it('requires the Capell packages it imports directly', function (): void {
        $manifest = formBuilderManifest();

        expect($manifest['dependencies']['requires'])->toContain('capell-app/core')
            ->and($manifest['dependencies']['requires'])->toContain('capell-app/admin')
            ->and($manifest['dependencies']['requires'])->toContain('capell-app/frontend')
            ->and($manifest['dependencies']['supports'])->toContain('capell-app/payments');
    });

    it('declares implemented advanced form features and payment integration', function (): void {
        $manifest = formBuilderManifest();

        expect($manifest['capabilities'])->toBe(['form-builder', 'form-builder-admin', 'form-builder-frontend', 'public-form', 'requires-livewire', 'cache-blocking'])
            ->and($manifest['actions'])->toHaveKey('buildFormSteps', BuildFormStepsAction::class)
            ->and($manifest['actions'])->toHaveKey('buildFormValidationRules', BuildFormValidationRulesAction::class)
            ->and($manifest['actions'])->toHaveKey('buildSubmissionPayloadData', BuildSubmissionPayloadDataAction::class)
            ->and($manifest['actions'])->toHaveKey('calculateFormFieldValues', CalculateFormFieldValuesAction::class)
            ->and($manifest['actions'])->toHaveKey('calculateSubmissionSpamScore', CalculateSubmissionSpamScoreAction::class)
            ->and($manifest['actions'])->toHaveKey('createFormPaymentCheckoutRedirectUrl', CreateFormPaymentCheckoutRedirectUrlAction::class)
            ->and($manifest['actions'])->toHaveKey('createFormPaymentCheckoutUrl', CreateFormPaymentCheckoutUrlAction::class)
            ->and($manifest['actions'])->toHaveKey('createFormPaymentCheckout', CreateFormPaymentCheckoutSessionAction::class)
            ->and($manifest['actions'])->toHaveKey('createSubmission', CreateSubmissionAction::class)
            ->and($manifest['actions'])->toHaveKey('dispatchUnstoredFormSubmission', DispatchUnstoredFormSubmissionAction::class)
            ->and($manifest['actions'])->toHaveKey('evaluateFormFieldVisibility', EvaluateFormFieldVisibilityAction::class)
            ->and($manifest['actions'])->toHaveKey('resolveVisibleFormFields', ResolveVisibleFormFieldsAction::class)
            ->and($manifest['actions'])->toHaveKey('buildFormAgentToolManifest', BuildFormAgentToolManifestAction::class);
    });

    it('declares implemented admin resource frontend component and models', function (): void {
        $manifest = formBuilderManifest();

        expect($manifest['contributes'])->toContain([
            'type' => 'admin-resource',
            'label' => 'Forms',
            'class' => FormResourceContribution::class,
            'resourceClass' => FormResource::class,
        ])
            ->and($manifest['contributes'])->toContain([
                'type' => 'admin-resource',
                'label' => 'Form submissions',
                'class' => SubmissionResourceContribution::class,
                'resourceClass' => SubmissionResource::class,
            ])
            ->and($manifest['contributes'])->toContain([
                'type' => 'frontend-component',
                'class' => FormElementComponentContribution::class,
                'componentClass' => FormElementComponent::class,
                'surface' => 'frontend',
            ])
            ->and($manifest['contributes'])->toContain([
                'type' => 'route',
                'class' => FormBuilderPaymentRoutesContribution::class,
                'routes' => ['capell-payments.form-builder.checkout', 'capell-payments.form-builder.selected-checkout'],
            ])
            ->and($manifest['contributes'])->toContain([
                'type' => 'model',
                'class' => FormModelContribution::class,
                'modelClass' => Form::class,
            ])
            ->and($manifest['contributes'])->toContain([
                'type' => 'model',
                'class' => SubmissionModelContribution::class,
                'modelClass' => Submission::class,
            ])
            ->and(class_implements(FormResourceContribution::class))->toContain(RegistersExtensionAdminResource::class)
            ->and(class_implements(SubmissionResourceContribution::class))->toContain(RegistersExtensionAdminResource::class)
            ->and(class_implements(FormElementComponentContribution::class))->toContain(RegistersExtensionFrontendComponent::class)
            ->and(class_implements(FormBuilderPaymentRoutesContribution::class))->toContain(RegistersExtensionRoute::class)
            ->and($manifest['permissions'])->toBe([
                'ViewAny:Form',
                'View:Form',
                'Create:Form',
                'Update:Form',
                'Delete:Form',
                'DeleteAny:Form',
                'Restore:Form',
                'RestoreAny:Form',
                'ForceDelete:Form',
                'ForceDeleteAny:Form',
                'Reorder:Form',
                'ViewAny:Submission',
                'View:Submission',
                'Reply:Submission',
                'Update:Submission',
                'Delete:Submission',
                'DeleteAny:Submission',
                'Export:Submission',
            ])
            ->and($manifest['contributionTraceability']['deferredContributions'])->not->toContain('admin-resource')->not->toContain('model');
    });

    it('declares the typed public form tool contract', function (): void {
        $manifest = formBuilderManifest();

        expect($manifest['agent_tools'])->toBe([
            [
                'name' => 'form.submit',
                'description' => 'Submit this public form after user confirmation.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [],
                    'required' => [],
                    'additionalProperties' => false,
                ],
                'outputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'status' => ['type' => 'string', 'enum' => ['submitted', 'pending']],
                        'cancelled' => ['type' => 'boolean'],
                    ],
                    'required' => ['status'],
                    'additionalProperties' => false,
                ],
                'effect' => 'write',
                'binding' => ['type' => 'form', 'target' => 'capell-form'],
            ],
        ]);
    });

    it('declares the shipped marketplace screenshot set', function (): void {
        $manifest = formBuilderManifest();

        $screenshots = $manifest['marketplace']['screenshots'] ?? [];
        $screenshotPaths = [];

        if (is_array($screenshots)) {
            foreach ($screenshots as $screenshot) {
                if (! is_array($screenshot)) {
                    continue;
                }

                $path = $screenshot['path'] ?? null;

                if (is_string($path)) {
                    $screenshotPaths[] = $path;
                }
            }
        }

        expect($screenshotPaths)->toBe([
            'docs/screenshots/form-builder-close-up.webp',
            'docs/assets/marketplace/extension-card.jpg',
            'docs/screenshots/create-edit-form-schema-screen.png',
            'docs/screenshots/submissions-index.png',
            'docs/screenshots/frontend-form-output.png',
        ]);

        foreach ($screenshotPaths as $path) {
            expect(File::exists(__DIR__ . '/../../' . $path))->toBeTrue();
        }
    });
});

/**
 * @return array{
 *     dependencies: array{requires: list<string>, supports: list<string>},
 *     capabilities: list<string>,
 *     agent_tools: list<array<string, mixed>>,
 *     actions: array<string, class-string>,
 *     contributes: list<array<string, string|list<string>>>,
 *     permissions: list<string>,
 *     contributionTraceability: array{deferredContributions: list<string>},
 *     marketplace: array{screenshots: list<array{path?: string}>}
 * }
 */
function formBuilderManifest(): array
{
    $manifest = json_decode(
        File::get(__DIR__ . '/../../capell.json'),
        associative: true,
        flags: JSON_THROW_ON_ERROR,
    );

    throw_unless(is_array($manifest), RuntimeException::class, 'Expected form-builder manifest to decode as an array.');

    $dependencies = is_array($manifest['dependencies'] ?? null) ? $manifest['dependencies'] : [];
    $contributionTraceability = is_array($manifest['contributionTraceability'] ?? null) ? $manifest['contributionTraceability'] : [];
    $marketplace = is_array($manifest['marketplace'] ?? null) ? $manifest['marketplace'] : [];

    return [
        'dependencies' => [
            'requires' => formBuilderStringList($dependencies['requires'] ?? []),
            'supports' => formBuilderStringList($dependencies['supports'] ?? []),
        ],
        'capabilities' => formBuilderStringList($manifest['capabilities'] ?? []),
        'agent_tools' => formBuilderAgentTools($manifest['agent_tools'] ?? []),
        'actions' => formBuilderClassMap($manifest['actions'] ?? []),
        'contributes' => formBuilderStringMapList($manifest['contributes'] ?? []),
        'permissions' => formBuilderStringList($manifest['permissions'] ?? []),
        'contributionTraceability' => [
            'deferredContributions' => formBuilderStringList($contributionTraceability['deferredContributions'] ?? []),
        ],
        'marketplace' => [
            'screenshots' => formBuilderOptionalPathList($marketplace['screenshots'] ?? []),
        ],
    ];
}

/**
 * @return list<string>
 */
function formBuilderStringList(mixed $values): array
{
    if (! is_array($values)) {
        return [];
    }

    return array_values(array_filter($values, is_string(...)));
}

/**
 * @return array<string, class-string>
 */
function formBuilderClassMap(mixed $values): array
{
    if (! is_array($values)) {
        return [];
    }

    $map = [];

    foreach ($values as $key => $value) {
        if (is_string($key) && is_string($value) && class_exists($value)) {
            $map[$key] = $value;
        }
    }

    return $map;
}

/**
 * @return list<array<string, mixed>>
 */
function formBuilderAgentTools(mixed $values): array
{
    if (! is_array($values)) {
        return [];
    }

    $tools = [];

    foreach ($values as $value) {
        if (is_array($value)) {
            $tool = [];
            foreach ($value as $key => $entry) {
                if (is_string($key)) {
                    $tool[$key] = $entry;
                }
            }

            $tools[] = $tool;
        }
    }

    return $tools;
}

/**
 * @return list<array<string, string|list<string>>>
 */
function formBuilderStringMapList(mixed $values): array
{
    if (! is_array($values)) {
        return [];
    }

    $maps = [];

    foreach ($values as $value) {
        if (! is_array($value)) {
            continue;
        }

        $map = [];

        foreach ($value as $key => $item) {
            if (is_string($key) && is_string($item)) {
                $map[$key] = $item;

                continue;
            }

            if (is_string($key)) {
                $stringItems = formBuilderStringList($item);

                if ($stringItems !== []) {
                    $map[$key] = $stringItems;
                }
            }
        }

        $maps[] = $map;
    }

    return $maps;
}

/**
 * @return list<array{path?: string}>
 */
function formBuilderOptionalPathList(mixed $values): array
{
    if (! is_array($values)) {
        return [];
    }

    $paths = [];

    foreach ($values as $value) {
        if (! is_array($value)) {
            continue;
        }

        $path = $value['path'] ?? null;
        $paths[] = is_string($path) ? ['path' => $path] : [];
    }

    return $paths;
}
