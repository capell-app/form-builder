<?php

declare(strict_types=1);

use Capell\Core\Models\Site;
use Capell\FormBuilder\Contracts\FormPaymentCheckoutRail;
use Capell\FormBuilder\Data\SubmissionMetaData;
use Capell\FormBuilder\Data\SubmissionPayloadData;
use Capell\FormBuilder\Enums\FormFieldType;
use Capell\FormBuilder\Enums\SubmissionStatus;
use Capell\FormBuilder\Events\FormSubmitted;
use Capell\FormBuilder\Jobs\DispatchSubmissionWebhookJob;
use Capell\FormBuilder\Livewire\FormComponent;
use Capell\FormBuilder\Livewire\FormElementComponent;
use Capell\FormBuilder\Mail\FormSubmissionAutoresponderMail;
use Capell\FormBuilder\Mail\FormSubmissionNotificationMail;
use Capell\FormBuilder\Models\Form;
use Capell\FormBuilder\Models\Submission;
use Capell\Frontend\Actions\Performance\RecordExtensionRenderContributionAction;
use Capell\Frontend\Contracts\FrontendContextReader;
use Capell\Frontend\Facades\Frontend;
use Capell\Frontend\Support\State\FrontendState;
use Capell\Tests\Support\RenderedHtml;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;

use function Pest\Livewire\livewire;

use Sinnbeck\DomAssertions\Asserts\AssertElement;
use Sinnbeck\DomAssertions\Asserts\BaseAssert;

it('renders editor labels in validation errors without exposing field paths or unescaped markup', function (string $method, string $label): void {
    app()->setLocale('en');
    $form = Form::factory()->create([
        'handle' => 'label-validation',
        'schema' => [
            [
                'key' => 'company_name', 'label' => $label, 'type' => 'text', 'required' => true,
                'step_key' => $method === 'nextStep' ? 'Company' : null,
            ],
            [
                'key' => 'contact_name', 'label' => 'Contact name', 'type' => 'text',
                'required' => $method === 'nextStep',
                'step_key' => $method === 'nextStep' ? 'Contact' : null,
            ],
        ],
    ]);
    bindFormBuilderFrontendSite($form->site);

    $component = livewire(FormComponent::class, ['handle' => 'label-validation'])
        ->call($method)
        ->assertHasErrors(['data.company_name' => 'required'])
        ->assertHasNoErrors(['data.contact_name'])
        ->assertSee('The ' . $label . ' field is required.')
        ->assertDontSee('The data.company name field is required.')
        ->assertDontSeeHtml('<script>alert(1)</script>');

    if ($method === 'nextStep') {
        $component->assertSet('currentStepKey', 'company');
    }
})->with([
    'submit label' => ['submit', 'Company name'],
    'step label' => ['nextStep', 'Company name'],
    'submit escaped label' => ['submit', '<script>alert(1)</script>'],
    'step escaped label' => ['nextStep', '<script>alert(1)</script>'],
]);

it('keeps public form workflow buttons at the primary touch target size', function (): void {
    $form = Form::factory()->create([
        'handle' => 'touch-workflow',
        'schema' => [
            ['key' => 'company', 'label' => 'Company', 'type' => 'text', 'step_key' => 'Company'],
            ['key' => 'contact', 'label' => 'Contact', 'type' => 'text', 'step_key' => 'Contact'],
        ],
    ]);
    bindFormBuilderFrontendSite($form->site);
    $component = livewire(FormComponent::class, ['handle' => 'touch-workflow']);
    foreach (['next', 'previous', 'submit'] as $action) {
        if ($action === 'previous') {
            $component->call('nextStep')->assertHasNoErrors();
        }

        $html = (new RenderedHtml($component->html()));
        $button = $html->element('//button[contains(concat(" ", normalize-space(@class), " "), " capell-form__' . $action . ' ")]');
        // This single Tailwind safety token gives each rendered workflow control a 44px minimum touch target.
        expect(explode(' ', $button->getAttribute('class')))->toContain('min-h-11')
            ->and(trim($button->textContent))->not->toBe('');
    }
});

it('renders and stores a submitted form', function (): void {
    resolve(RecordExtensionRenderContributionAction::class)->clear();

    $form = Form::factory()->create([
        'name' => 'Lead form',
        'handle' => 'lead-form',
        'schema' => [
            [
                'key' => 'email',
                'label' => 'Email',
                'type' => FormFieldType::Email->value,
                'required' => true,
            ],
        ],
    ]);
    bindFormBuilderFrontendSite($form->site);

    livewire(FormComponent::class, ['handle' => 'lead-form'])
        ->assertSee('Email')
        ->set('data.email', 'ben@example.com')
        ->call('submit')
        ->assertSet('submitted', true);

    $submission = Submission::query()->firstOrFail();
    $payload = formComponentSubmissionPayload($submission);
    $meta = formComponentSubmissionMeta($submission);

    expect($submission->form_id)->toBe($form->getKey())
        ->and($payload->values)->toBe(['email' => 'ben@example.com'])
        ->and($meta->url)->toBeString();

    $contribution = collect(resolve(RecordExtensionRenderContributionAction::class)->recorded())
        ->first(fn (mixed $record): bool => $record->contributionClass === FormComponent::class);

    expect($contribution?->cacheable)->toBeFalse();
});

it('renders a scoped public agent tool for eligible single-step forms', function (): void {
    $form = Form::factory()->create([
        'handle' => 'agent-contact',
        'schema' => [
            [
                'key' => 'email',
                'label' => 'Email',
                'type' => FormFieldType::Email->value,
                'required' => true,
            ],
        ],
    ]);
    bindFormBuilderFrontendSite($form->site);

    livewire(FormComponent::class, [
        'handle' => 'agent-contact',
        'instanceId' => 'contact-form',
    ])
        ->assertSee('data-capell-agent-tools', false)
        ->assertSee('form.submit.capell-form-contact-form', false)
        ->assertSee('Submit this form', false)
        ->assertSee('id="capell-form-contact-form"', false)
        ->assertSee('name="email"', false);
});

it('does not expose a public agent tool for forms with unsupported controls', function (): void {
    $form = Form::factory()->create([
        'handle' => 'agent-upload',
        'schema' => [
            [
                'key' => 'attachment',
                'label' => 'Attachment',
                'type' => FormFieldType::File->value,
            ],
        ],
    ]);
    bindFormBuilderFrontendSite($form->site);

    livewire(FormComponent::class, ['handle' => 'agent-upload'])
        ->assertDontSee('data-capell-agent-tools', false);
});

it('prefills declared hidden fields without overriding visible fields', function (): void {
    $form = Form::factory()->create([
        'name' => 'Guided handoff',
        'handle' => 'guided-handoff',
        'schema' => [
            [
                'key' => 'conversation_path',
                'label' => 'Conversation path',
                'type' => FormFieldType::Hidden->value,
            ],
            [
                'key' => 'email',
                'label' => 'Email',
                'type' => FormFieldType::Email->value,
            ],
        ],
    ]);
    bindFormBuilderFrontendSite($form->site);

    livewire(FormComponent::class, [
        'handle' => 'guided-handoff',
        'initialValues' => [
            'conversation_path' => 'visit-type/routine',
            'email' => 'must-not-prefill@example.com',
            'unknown' => 'must-not-leak',
        ],
    ])
        ->assertSet('data.conversation_path', 'visit-type/routine')
        ->assertSet('data.email', null)
        ->assertSet('data.unknown', null);
});

it('rate limits repeated public form submissions for the same form, email, and ip', function (): void {
    config()->set('capell-form-builder.throttle.max_attempts', 2);
    config()->set('capell-form-builder.throttle.decay_seconds', 60);

    $form = Form::factory()->create([
        'name' => 'Lead form',
        'handle' => 'limited-lead-form',
        'schema' => [
            [
                'key' => 'email',
                'label' => 'Email',
                'type' => FormFieldType::Email->value,
                'required' => true,
            ],
        ],
    ]);
    bindFormBuilderFrontendSite($form->site);

    foreach (range(1, 2) as $attempt) {
        livewire(FormComponent::class, ['handle' => 'limited-lead-form'])
            ->set('data.email', 'ben@example.com')
            ->call('submit')
            ->assertSet('submitted', true);
    }

    livewire(FormComponent::class, ['handle' => 'limited-lead-form'])
        ->set('data.email', 'ben@example.com')
        ->call('submit')
        ->assertHasErrors(['data'])
        ->assertSet('submitted', false);

    expect(Submission::query()->count())->toBe(2);
});

it('submits after hydration without a frontend site context', function (): void {
    $form = Form::factory()->create([
        'name' => 'Lead form',
        'handle' => 'lead-form',
        'schema' => [
            [
                'key' => 'email',
                'label' => 'Email',
                'type' => FormFieldType::Email->value,
                'required' => true,
            ],
        ],
    ]);
    bindFormBuilderFrontendSite($form->site);

    $component = livewire(FormComponent::class, ['handle' => 'lead-form']);

    app()->instance(FrontendContextReader::class, new FrontendState);
    Frontend::clearResolvedInstance(FrontendContextReader::class);

    $component
        ->set('data.email', 'ben@example.com')
        ->call('submit')
        ->assertSet('submitted', true);

    expect(Submission::query()->first()?->form_id)->toBe($form->getKey());
});

it('does not render inactive public forms', function (): void {
    $form = Form::factory()->create([
        'name' => 'Inactive form',
        'handle' => 'inactive-form',
        'is_active' => false,
    ]);
    bindFormBuilderFrontendSite($form->site);

    livewire(FormComponent::class, ['handle' => 'inactive-form'])
        ->assertDontSee('Inactive form')
        ->call('submit')
        ->assertSet('submitted', false);

    expect(Submission::query()->count())->toBe(0);
});

it('does not resolve public forms without a frontend site context', function (): void {
    Form::factory()->create([
        'name' => 'Lead form',
        'handle' => 'lead-form',
    ]);

    livewire(FormComponent::class, ['handle' => 'lead-form'])
        ->assertDontSee('Lead form')
        ->call('submit')
        ->assertSet('submitted', false);

    expect(Submission::query()->count())->toBe(0);
});

it('scopes public form lookup to the current frontend site', function (): void {
    $currentSite = Site::factory()->withTranslations()->create();
    $otherSite = Site::factory()->withTranslations()->create();
    bindFormBuilderFrontendSite($currentSite);

    Form::factory()->for($otherSite, 'site')->create([
        'name' => 'Other site form',
        'handle' => 'shared-handle',
    ]);

    livewire(FormComponent::class, ['handle' => 'shared-handle'])
        ->assertDontSee('Other site form')
        ->call('submit')
        ->assertSet('submitted', false);

    expect(Submission::query()->count())->toBe(0);
});

it('rejects a public form reference replayed under another frontend site', function (): void {
    $currentSite = Site::factory()->withTranslations()->create();
    $otherSite = Site::factory()->withTranslations()->create();
    $form = Form::factory()->for($otherSite, 'site')->create([
        'name' => 'Other site form',
        'schema' => [
            [
                'key' => 'email',
                'label' => 'Email',
                'type' => FormFieldType::Email->value,
                'required' => true,
            ],
        ],
    ]);

    bindFormBuilderFrontendSite($currentSite);

    $formReference = Crypt::encryptString(json_encode([
        'form_id' => $form->getKey(),
        'site_id' => $otherSite->getKey(),
    ], JSON_THROW_ON_ERROR));

    livewire(FormComponent::class, ['formReference' => $formReference])
        ->assertDontSee('Other site form')
        ->set('data.email', 'ben@example.com')
        ->call('submit')
        ->assertSet('submitted', false);

    expect(Submission::query()->count())->toBe(0);
});

it('renders accessible public form states', function (): void {
    $form = Form::factory()->create([
        'name' => 'Lead form',
        'handle' => 'lead-form',
        'schema' => [
            [
                'key' => 'email',
                'label' => 'Email',
                'type' => FormFieldType::Email->value,
                'required' => true,
                'help_text' => 'Use your work email.',
            ],
            [
                'key' => 'terms',
                'label' => 'Terms',
                'type' => FormFieldType::Checkbox->value,
                'required' => true,
            ],
        ],
    ]);
    bindFormBuilderFrontendSite($form->site);

    $emailFieldId = 'capell-form-accessible-lead-email';

    livewire(FormComponent::class, ['handle' => 'lead-form', 'instanceId' => 'accessible-lead'])
        ->assertElementExists('button', fn (AssertElement $button): BaseAssert => $button->has('wire:loading.attr', 'disabled'))
        ->assertElementExists(fn (AssertElement $body): BaseAssert => $body->doesntContain('#capell-form-' . $form->getKey() . '-email'))
        ->assertElementExists('input[required]')
        ->set('data.terms', false)
        ->call('submit')
        ->assertHasErrors([
            'data.email' => 'required',
            'data.terms' => 'accepted',
        ])
        ->assertElementExists('input[aria-describedby="' . $emailFieldId . '-help ' . $emailFieldId . '-error"][aria-invalid="true"]')
        ->assertElementExists('[role="alert"]')
        ->assertSee(__('capell-form-builder::form.errors_heading'))
        ->assertElementExists('a[href="#' . $emailFieldId . '"]')
        ->set('data.email', 'ben@example.com')
        ->set('data.terms', true)
        ->call('submit')
        ->assertSet('submitted', true)
        ->assertElementExists('[role="status"]')
        ->assertElementExists('[x-init]', fn (AssertElement $element): BaseAssert => $element->has('x-init', '$nextTick(() => $el.focus())'));
});

it('renders multi-step forms with step navigation and validates before advancing', function (): void {
    $form = Form::factory()->create([
        'name' => 'Project enquiry',
        'handle' => 'project-enquiry',
        'schema' => [
            [
                'key' => 'email',
                'label' => 'Email',
                'type' => FormFieldType::Email->value,
                'required' => true,
                'step_key' => 'Contact',
            ],
            [
                'key' => 'budget',
                'label' => 'Budget',
                'type' => FormFieldType::Number->value,
                'required' => true,
                'step_key' => 'Project',
            ],
        ],
    ]);
    bindFormBuilderFrontendSite($form->site);

    livewire(FormComponent::class, ['handle' => 'project-enquiry', 'instanceId' => 'project-enquiry'])
        ->assertSee(__('capell-form-builder::form.step_progress', ['current' => 1, 'total' => 2]))
        ->assertSee('Contact')
        ->assertSee('Email')
        ->assertDontSee('Budget')
        ->call('nextStep')
        ->assertHasErrors(['data.email' => 'required'])
        ->assertSet('currentStepKey', 'contact')
        ->set('data.email', 'ben@example.com')
        ->call('nextStep')
        ->assertHasNoErrors()
        ->assertSet('currentStepKey', 'project')
        ->assertSee(__('capell-form-builder::form.step_progress', ['current' => 2, 'total' => 2]))
        ->assertSee('Budget')
        ->assertDontSee('Email')
        ->set('data.budget', 5000)
        ->call('submit')
        ->assertHasNoErrors()
        ->assertSet('submitted', true);

    expect(formComponentSubmissionPayload(Submission::query()->firstOrFail())->values)->toBe([
        'email' => 'ben@example.com',
        'budget' => 5000,
    ]);
});

it('renders a form element component from widget data for the current frontend site', function (): void {
    resolve(RecordExtensionRenderContributionAction::class)->clear();

    $form = Form::factory()->create([
        'name' => 'Contact',
        'handle' => 'contact',
        'schema' => [
            [
                'key' => 'email',
                'label' => 'Email',
                'type' => FormFieldType::Email->value,
                'required' => true,
            ],
        ],
    ]);
    bindFormBuilderFrontendSite($form->site);

    livewire(FormElementComponent::class, ['widgetData' => ['form_handle' => 'contact', 'instance_id' => 'contact-block']])
        ->call('loadForm')
        ->assertSee('Contact')
        ->assertSee('Email')
        ->assertElementExists('#capell-form-contact-block-email');

    $contribution = collect(resolve(RecordExtensionRenderContributionAction::class)->recorded())
        ->first(fn (mixed $record): bool => $record->contributionClass === FormElementComponent::class);

    expect($contribution?->cacheable)->toBeFalse();
});

it('leaves out its name or its description where the page says its own', function (array $said, bool $name, bool $description): void {
    $form = Form::factory()->create(['handle' => 'contact', 'name' => 'Contact form name', 'description' => 'Contact form words', 'schema' => [['key' => 'email', 'label' => 'Email', 'type' => FormFieldType::Email->value, 'required' => true]]]);
    bindFormBuilderFrontendSite($form->site);

    // Bug caught: a page with its own heading showed the name of the form below it as a second one.
    $html = livewire(FormElementComponent::class, ['handle' => 'contact', 'widgetData' => $said])->call('loadForm')->html();

    expect(str_contains($html, 'Contact form name'))->toBe($name)
        ->and(str_contains($html, 'Contact form words'))->toBe($description)
        ->and($html)->toContain('Email');
})->with([
    'the page says nothing' => [[], true, true],
    'a heading' => [['without_name' => true], false, true],
    'a text' => [['without_description' => true], true, false],
    'both' => [['without_name' => true, 'without_description' => true], false, false],
]);

it('loads a deferred public form after the original frontend request state has gone', function (): void {
    $form = Form::factory()->create([
        'handle' => 'deferred-enquiry',
        'schema' => [['key' => 'email', 'label' => 'Email', 'type' => FormFieldType::Email->value, 'required' => true]],
    ]);
    bindFormBuilderFrontendSite($form->site);
    $component = livewire(FormElementComponent::class, ['handle' => 'deferred-enquiry']);

    app()->instance(FrontendContextReader::class, new FrontendState);
    Frontend::clearResolvedInstance(FrontendContextReader::class);

    $component->call('loadForm')->assertSeeHtml('<form')->assertSee('Email');

    expect(static fn (): Testable => $component->set('siteReference', 'another-site'))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    // The form on the page is the form that is sent.
    expect(static fn (): Testable => $component->set('formHandle', '1'))
        ->toThrow(CannotUpdateLockedPropertyException::class)
        ->and(static fn (): Testable => $component->set('formReference', ''))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

it('renders a safe fallback when a public form handle is unavailable', function (): void {
    $site = Site::factory()->withTranslations()->create();
    bindFormBuilderFrontendSite($site);

    livewire('public-form', [
        'handle' => 'missing-form',
        'widgetData' => [
            'instance_id' => 'missing-form',
            'fallback_message' => 'Send the brief by email instead.',
            'fallback_label' => 'Email the team',
            'fallback_url' => 'mailto:hello@example.test',
        ],
    ])
        ->assertSee('Send the brief by email instead.')
        ->assertSee('Email the team')
        ->assertSeeHtml('href="mailto:hello@example.test"');
});

it('does not call a form unavailable before it has been asked for', function (bool $exists): void {
    $site = Site::factory()->withTranslations()->create();
    bindFormBuilderFrontendSite($site);
    if ($exists) {
        Form::factory()->for($site)->create(['handle' => 'enquiry']);
    }

    $component = livewire('public-form', ['widgetData' => [
        'form_handle' => 'enquiry',
        'fallback_label' => 'Email the team',
        'fallback_url' => 'mailto:hello@example.test',
    ]])
        ->assertDontSee(__('capell-form-builder::message.form_unavailable'))
        ->assertSeeHtml('<noscript>')
        ->assertSee('Email the team')
        ->call('loadForm')
        ->assertDontSeeHtml('<noscript>');

    $exists
        ? $component->assertSeeHtml('<form')->assertDontSee('Email the team')
        : $component->assertSee(__('capell-form-builder::message.form_unavailable'))->assertSee('Email the team');
})->with(['a form of the site' => true, 'no such form' => false]);

it('uses unique child form keys for repeated form elements', function (): void {
    $form = Form::factory()->create([
        'name' => 'Contact',
        'handle' => 'contact',
        'schema' => [
            [
                'key' => 'email',
                'label' => 'Email',
                'type' => FormFieldType::Email->value,
                'required' => true,
            ],
        ],
    ]);
    bindFormBuilderFrontendSite($form->site);

    livewire(FormElementComponent::class, ['widgetData' => ['form_handle' => 'contact', 'instance_id' => 'first-contact-block']])
        ->call('loadForm')
        ->assertElementExists('#capell-form-first-contact-block-email');

    livewire(FormElementComponent::class, ['widgetData' => ['form_handle' => 'contact', 'instance_id' => 'second-contact-block']])
        ->call('loadForm')
        ->assertElementExists('#capell-form-second-contact-block-email');
});

it('stores submissions and sends notification mail when configured', function (): void {
    Mail::fake();

    $form = Form::factory()->create([
        'name' => 'Contact',
        'handle' => 'contact',
        'settings' => [
            'store_submissions' => true,
            'notification_email' => 'hello@capell.app',
        ],
        'schema' => [
            [
                'key' => 'name',
                'label' => 'Name',
                'type' => FormFieldType::Text->value,
                'required' => true,
            ],
            [
                'key' => 'email',
                'label' => 'Email',
                'type' => FormFieldType::Email->value,
                'required' => true,
            ],
            [
                'key' => 'message',
                'label' => 'Message',
                'type' => FormFieldType::Textarea->value,
                'required' => true,
            ],
            [
                'key' => 'newsletter',
                'label' => 'Newsletter',
                'type' => FormFieldType::Checkbox->value,
            ],
        ],
    ]);
    bindFormBuilderFrontendSite($form->site);

    livewire(FormComponent::class, ['handle' => 'contact'])
        ->set('data.name', 'Ben Johnson')
        ->set('data.email', 'ben@example.com')
        ->set('data.message', 'Can you help with a Capell migration?')
        ->set('data.newsletter', true)
        ->call('submit')
        ->assertSet('submitted', true);

    $submission = Submission::query()->firstOrFail();
    $payload = formComponentSubmissionPayload($submission);

    expect($payload->values)->toBe([
        'name' => 'Ben Johnson',
        'email' => 'ben@example.com',
        'message' => 'Can you help with a Capell migration?',
        'newsletter' => true,
    ]);

    Mail::assertQueued(
        FormSubmissionNotificationMail::class,
        fn (FormSubmissionNotificationMail $mail): bool => $mail->hasTo('hello@capell.app')
            && $mail->hasReplyTo('ben@example.com'),
    );

    $mail = new FormSubmissionNotificationMail($submission->load('form'), 'ben@example.com');
    $renderedMail = $mail->render();

    expect($renderedMail)
        ->toContain('Name')
        ->toContain('Ben Johnson')
        ->toContain('Email')
        ->toContain('ben@example.com')
        ->toContain('Message')
        ->toContain('Can you help with a Capell migration?')
        ->toContain('Newsletter')
        ->toContain(__('capell-form-builder::generic.boolean.yes'));
});

it('queues submitter autoresponder mail when configured', function (): void {
    Mail::fake();

    $form = Form::factory()->create([
        'name' => 'Contact',
        'handle' => 'autoresponder-contact',
        'settings' => [
            'store_submissions' => true,
            'autoresponder_subject' => 'We received your enquiry',
            'autoresponder_body' => "Thanks for getting in touch.\nWe will reply soon.",
        ],
        'schema' => [
            [
                'key' => 'email',
                'label' => 'Email',
                'type' => FormFieldType::Email->value,
                'required' => true,
            ],
        ],
    ]);
    bindFormBuilderFrontendSite($form->site);

    livewire(FormComponent::class, ['handle' => 'autoresponder-contact'])
        ->set('data.email', 'ben@example.com')
        ->call('submit')
        ->assertSet('submitted', true);

    Mail::assertQueued(
        FormSubmissionAutoresponderMail::class,
        fn (FormSubmissionAutoresponderMail $mail): bool => $mail->hasTo('ben@example.com')
            && $mail->subjectLine === 'We received your enquiry'
            && $mail->messageBody === "Thanks for getting in touch.\nWe will reply soon.",
    );
});

it('redirects after successful public submission when configured', function (): void {
    $form = Form::factory()->create([
        'name' => 'Contact',
        'handle' => 'redirect-contact',
        'settings' => [
            'store_submissions' => true,
            'success_redirect_url' => '/thanks',
        ],
        'schema' => [
            [
                'key' => 'email',
                'label' => 'Email',
                'type' => FormFieldType::Email->value,
                'required' => true,
            ],
        ],
    ]);
    bindFormBuilderFrontendSite($form->site);

    livewire(FormComponent::class, ['handle' => 'redirect-contact'])
        ->set('data.email', 'ben@example.com')
        ->call('submit')
        ->assertRedirect('/thanks');
});

it('stores file upload metadata through the Livewire form path', function (): void {
    Storage::fake('form-builder-test');
    config()->set('capell-form-builder.uploads.disk', 'form-builder-test');

    $form = Form::factory()->create([
        'name' => 'Upload form',
        'handle' => 'upload-form',
        'schema' => [
            [
                'key' => 'brief',
                'label' => 'Brief',
                'type' => FormFieldType::File->value,
                'required' => true,
                'accepted_file_types' => ['pdf'],
                'max_file_size_kilobytes' => 128,
            ],
        ],
    ]);
    bindFormBuilderFrontendSite($form->site);

    livewire(FormComponent::class, ['handle' => 'upload-form'])
        ->set('data.brief', UploadedFile::fake()->create('brief.pdf', 12, 'application/pdf'))
        ->call('submit')
        ->assertHasNoErrors()
        ->assertSet('submitted', true);

    $payload = formComponentSubmissionPayload(Submission::query()->firstOrFail());

    $fileReference = formComponentStoredFileReference($payload, 'brief');

    expect($fileReference['original_name'])->toBe('brief.pdf')
        ->and($fileReference['mime_type'])->toBeString()
        ->and($fileReference['size'])->toBeInt()
        ->and($fileReference['disk'])->toBe('form-builder-test')
        ->and($fileReference['path'])->toBeString();

    Storage::disk('form-builder-test')->assertExists($fileReference['path']);
});

it('stores payment field values through the Livewire form path', function (): void {
    $form = Form::factory()->create([
        'name' => 'Payment form',
        'handle' => 'payment-form',
        'schema' => [
            [
                'key' => 'amount_cents',
                'label' => 'Amount',
                'type' => FormFieldType::Payment->value,
                'required' => true,
                'payment_amount_cents' => 2500,
                'payment_currency' => 'GBP',
            ],
        ],
    ]);
    bindFormBuilderFrontendSite($form->site);

    livewire(FormComponent::class, ['handle' => 'payment-form'])
        ->assertSee(__('capell-form-builder::form.continue_to_payment'))
        ->assertSee(__('capell-form-builder::form.payment_fixed_amount', ['amount' => '25.00', 'currency' => 'GBP']))
        ->set('data.amount_cents', 2500)
        ->call('submit')
        ->assertHasNoErrors()
        ->assertSet('submitted', true);

    expect(formComponentSubmissionPayload(Submission::query()->firstOrFail())->values)->toBe([
        'amount_cents' => 2500,
    ]);
});

it('redirects payment form submissions to a signed Payments checkout URL when Payments is installed', function (): void {
    URL::forceRootUrl('https://example.test');
    URL::forceScheme('https');

    Route::get('capell/payments/forms/{submission}/checkout', static fn (): string => '')
        ->middleware('signed')
        ->name('capell-payments.form-builder.checkout');

    $form = Form::factory()->create([
        'name' => 'Payment form',
        'handle' => 'payment-checkout-form',
        'schema' => [
            [
                'key' => 'amount_cents',
                'label' => 'Amount',
                'type' => FormFieldType::Payment->value,
                'required' => true,
                'payment_amount_cents' => 2500,
                'payment_currency' => 'GBP',
            ],
        ],
    ]);
    bindFormBuilderFrontendSite($form->site);

    livewire(FormComponent::class, ['handle' => 'payment-checkout-form'])
        ->call('submit')
        ->assertHasNoErrors()
        ->assertSet('submitted', true)
        ->assertRedirect();

    $submission = Submission::query()->firstOrFail();

    expect(formComponentSubmissionPayload($submission)->values)->toBe([
        'amount_cents' => 2500,
    ]);
});

it('keeps retries from storing or delivering a payment submission when the selected route is missing', function (): void {
    config()->set('capell-form-builder.uploads.disk', 'form-selected-route-test');
    $disk = Storage::fake('form-selected-route-test');
    Queue::fake();
    Mail::fake();
    Event::fake([FormSubmitted::class]);
    app()->instance(FormPaymentCheckoutRail::class, new class implements FormPaymentCheckoutRail
    {
        #[Override]
        public function key(): string
        {
            return 'fixture-checkout';
        }

        #[Override]
        public function selects(Submission $submission): bool
        {
            return true;
        }

        #[Override]
        public function checkoutUrl(Submission $submission): ?string
        {
            throw new LogicException('Checkout must stay unavailable.');
        }
    });
    $form = Form::factory()->create([
        'handle' => 'selected-route-missing',
        'settings' => ['store_submissions' => true, 'notification_email' => 'operator@example.test'],
        'schema' => [
            [
                'key' => 'amount', 'label' => 'Amount', 'type' => FormFieldType::Payment->value,
                'required' => true, 'payment_amount_cents' => 2500, 'payment_currency' => 'GBP',
            ],
            [
                'key' => 'brief', 'label' => 'Brief', 'type' => FormFieldType::File->value,
                'required' => true, 'accepted_file_types' => ['pdf'],
            ],
        ],
    ]);
    bindFormBuilderFrontendSite($form->site);
    $routes = new RouteCollection;
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if ($route->getName() !== 'capell-payments.form-builder.selected-checkout') {
            $routes->add($route);
        }
    }

    Route::setRoutes($routes);
    expect(Route::has('capell-payments.form-builder.selected-checkout'))->toBeFalse();

    $component = livewire(FormComponent::class, ['handle' => 'selected-route-missing'])
        ->set('data.brief', UploadedFile::fake()->create('brief.pdf', 12, 'application/pdf'));
    for ($attempt = 0; $attempt < 2; $attempt++) {
        $component->call('submit')->assertHasErrors(['data.payment'])->assertSet('submitted', false);
    }

    expect($disk->allFiles())->toBe([]);
    expect(Submission::query()->where('form_id', $form->getKey())->count())->toBe(0);
    Event::assertNotDispatched(FormSubmitted::class);
    Mail::assertNothingSent();
    Mail::assertNothingQueued();
    Queue::assertNotPushed(DispatchSubmissionWebhookJob::class);
});

it('displays calculation validation errors on the public field without accepting a submission', function (bool $storeSubmissions): void {
    Event::fake([FormSubmitted::class]);
    $form = Form::factory()->create([
        'handle' => 'invalid-calculation',
        'settings' => ['store_submissions' => $storeSubmissions],
        'schema' => [[
            'key' => 'total',
            'label' => 'Total',
            'type' => FormFieldType::Calculation->value,
            'calculation_expression' => '2 *',
        ]],
    ]);
    bindFormBuilderFrontendSite($form->site);

    livewire(FormComponent::class, ['handle' => $form->handle])
        ->call('submit')
        ->assertHasErrors(['data.total'])
        ->assertSee(__('capell-form-builder::form.calculation_failed'))
        ->assertSet('submitted', false);

    expect(Submission::query()->count())->toBe(0);
    Event::assertNotDispatched(FormSubmitted::class);
})->with([true, false]);

it('calculates and stores calculation fields through the Livewire form path', function (): void {
    $form = Form::factory()->create([
        'name' => 'Quote form',
        'handle' => 'quote-form',
        'schema' => [
            [
                'key' => 'quantity',
                'label' => 'Quantity',
                'type' => FormFieldType::Number->value,
                'required' => true,
            ],
            [
                'key' => 'unit_price',
                'label' => 'Unit price',
                'type' => FormFieldType::Number->value,
                'required' => true,
            ],
            [
                'key' => 'total',
                'label' => 'Total',
                'type' => FormFieldType::Calculation->value,
                'required' => true,
                'calculation_expression' => 'quantity * unit_price',
            ],
        ],
    ]);
    bindFormBuilderFrontendSite($form->site);

    livewire(FormComponent::class, ['handle' => 'quote-form'])
        ->set('data.quantity', 3)
        ->set('data.unit_price', 120)
        ->call('submit')
        ->assertHasNoErrors()
        ->assertSet('submitted', true);

    expect(formComponentSubmissionPayload(Submission::query()->firstOrFail())->values)->toBe([
        'quantity' => 3,
        'unit_price' => 120,
        'total' => 360,
    ]);
});

it('dispatches submitted payloads when submissions are not stored', function (): void {
    Event::fake([FormSubmitted::class]);

    $form = Form::factory()->create([
        'name' => 'Lead form',
        'handle' => 'lead-form',
        'settings' => [
            'store_submissions' => false,
        ],
        'schema' => [
            [
                'key' => 'email',
                'label' => 'Email',
                'type' => FormFieldType::Email->value,
                'required' => true,
            ],
        ],
    ]);
    bindFormBuilderFrontendSite($form->site);

    livewire(FormComponent::class, ['handle' => 'lead-form'])
        ->set('data.email', 'ben@example.com')
        ->call('submit')
        ->assertSet('submitted', true);

    Event::assertDispatched(
        FormSubmitted::class,
        fn (FormSubmitted $event): bool => ! $event->submission instanceof Submission
            && $event->payload === ['email' => 'ben@example.com']
            && ! $event->submissionData->stored
            && $event->submissionData->payload->values === ['email' => 'ben@example.com'],
    );

    expect(Submission::query()->count())->toBe(0);
});

it('uses full schema validation when submissions are not stored', function (): void {
    Event::fake([FormSubmitted::class]);

    $form = Form::factory()->create([
        'name' => 'Lead form',
        'handle' => 'lead-form',
        'settings' => [
            'store_submissions' => false,
        ],
        'schema' => [
            [
                'key' => 'interest',
                'label' => 'Interest',
                'type' => FormFieldType::Select->value,
                'required' => true,
                'options' => [
                    'migration' => 'Migration',
                    'support' => 'Support',
                ],
            ],
            [
                'key' => 'terms',
                'label' => 'Terms',
                'type' => FormFieldType::Checkbox->value,
                'required' => true,
            ],
        ],
    ]);
    bindFormBuilderFrontendSite($form->site);

    livewire(FormComponent::class, ['handle' => 'lead-form'])
        ->set('data.interest', 'not-an-option')
        ->set('data.terms', false)
        ->call('submit')
        ->assertHasErrors([
            'data.interest' => 'in',
            'data.terms' => 'accepted',
        ])
        ->assertSet('submitted', false);

    Event::assertNotDispatched(FormSubmitted::class);
});

it('renders and validates only fields visible under conditional logic', function (): void {
    $form = Form::factory()->create([
        'name' => 'Lead form',
        'handle' => 'conditional-lead-form',
        'schema' => [
            [
                'key' => 'interest',
                'label' => 'Interest',
                'type' => FormFieldType::Select->value,
                'required' => true,
                'options' => [
                    'sales' => 'Sales',
                    'support' => 'Support',
                ],
            ],
            [
                'key' => 'support_message',
                'label' => 'Support message',
                'type' => FormFieldType::Textarea->value,
                'required' => true,
                'visibility_conditions' => [
                    [
                        'field_key' => 'interest',
                        'operator' => 'equals',
                        'value' => 'support',
                    ],
                ],
            ],
        ],
    ]);
    bindFormBuilderFrontendSite($form->site);

    livewire(FormComponent::class, ['handle' => 'conditional-lead-form'])
        ->assertSee('Interest')
        ->assertDontSee('Support message')
        ->set('data.interest', 'sales')
        ->call('submit')
        ->assertHasNoErrors()
        ->assertSet('submitted', true);

    expect(formComponentSubmissionPayload(Submission::query()->firstOrFail())->values)->toBe([
        'interest' => 'sales',
    ]);

    livewire(FormComponent::class, ['handle' => 'conditional-lead-form'])
        ->set('data.interest', 'support')
        ->assertSee('Support message')
        ->call('submit')
        ->assertHasErrors([
            'data.support_message' => 'required',
        ]);
});

it('asks the server at once when a visitor answers a question that another field waits for', function (): void {
    $form = Form::factory()->create([
        'handle' => 'kitchen-quote',
        'schema' => [
            ['key' => 'room', 'label' => 'Room', 'type' => FormFieldType::Select->value, 'options' => ['kitchen' => 'Kitchen', 'bath' => 'Bathroom']],
            ['key' => 'metres', 'label' => 'Metres', 'type' => FormFieldType::Number->value],
            ['key' => 'town', 'label' => 'Town', 'type' => FormFieldType::Text->value],
            [
                'key' => 'worktop', 'label' => 'Worktop', 'type' => FormFieldType::Text->value,
                'visibility_conditions' => [['field_key' => 'room', 'operator' => 'equals', 'value' => 'kitchen']],
            ],
            ['key' => 'total', 'label' => 'Total', 'type' => FormFieldType::Calculation->value, 'calculation_expression' => 'metres * 120'],
        ],
    ]);
    bindFormBuilderFrontendSite($form->site);

    // A browser sends an answer before the form is sent only where the field is bound live.
    livewire(FormComponent::class, ['handle' => 'kitchen-quote'])
        ->assertSeeHtml('wire:model.live="data.room"')
        ->assertSeeHtml('wire:model.live.blur="data.metres"')
        ->assertSeeHtml('wire:model="data.town"')
        ->set('data.room', 'kitchen')
        ->assertSee('Worktop')
        ->set('data.metres', 3)
        ->assertSet('data.total', 360)
        ->assertSet('submitted', false);
});

it('honours public metadata collection settings', function (): void {
    Event::fake([FormSubmitted::class]);

    $form = Form::factory()->create([
        'name' => 'Lead form',
        'handle' => 'lead-form',
        'settings' => [
            'store_submissions' => false,
            'collect_ip_address' => false,
            'collect_user_agent' => false,
        ],
        'schema' => [
            [
                'key' => 'email',
                'label' => 'Email',
                'type' => FormFieldType::Email->value,
                'required' => true,
            ],
        ],
    ]);
    bindFormBuilderFrontendSite($form->site);

    livewire(FormComponent::class, ['handle' => 'lead-form'])
        ->set('data.email', 'ben@example.com')
        ->call('submit')
        ->assertSet('submitted', true);

    Event::assertDispatched(
        FormSubmitted::class,
        function (FormSubmitted $event): bool {
            $metadata = $event->metadata;

            return $metadata instanceof SubmissionMetaData
                && $metadata->ipAddress === null
                && $metadata->userAgent === null;
        },
    );
});

it('records honeypot submissions as spam regardless of public field validity', function (?string $email): void {
    Event::fake([FormSubmitted::class]);

    $form = Form::factory()->create([
        'name' => 'Lead form',
        'handle' => 'lead-form',
        'schema' => [
            [
                'key' => 'email',
                'label' => 'Email',
                'type' => FormFieldType::Email->value,
                'required' => true,
            ],
            [
                'key' => 'company_website',
                'label' => 'Company website',
                'type' => FormFieldType::Honeypot->value,
            ],
        ],
    ]);
    bindFormBuilderFrontendSite($form->site);

    $component = livewire(FormComponent::class, ['handle' => 'lead-form']);

    if ($email !== null) {
        $component->set('data.email', $email);
    }

    $component->set('data.company_website', 'https://spam.example')
        ->call('submit')
        ->assertHasNoErrors()
        ->assertSet('submitted', true);

    $submission = Submission::query()->firstOrFail();
    $payload = formComponentSubmissionPayload($submission);

    expect($submission->form_id)->toBe($form->getKey())
        ->and($submission->status)->toBe(SubmissionStatus::Spam)
        ->and($payload->values)->toBe([]);

    Event::assertNotDispatched(FormSubmitted::class);
})->with([
    'valid email' => ['bot@example.com'],
    'missing required email' => [null],
]);

it('silently swallows honeypot submissions when submissions are not stored', function (): void {
    Event::fake([FormSubmitted::class]);

    $form = Form::factory()->create([
        'name' => 'Lead form',
        'handle' => 'lead-form',
        'settings' => [
            'store_submissions' => false,
        ],
        'schema' => [
            [
                'key' => 'email',
                'label' => 'Email',
                'type' => FormFieldType::Email->value,
                'required' => true,
            ],
            [
                'key' => 'company_website',
                'label' => 'Company website',
                'type' => FormFieldType::Honeypot->value,
            ],
        ],
    ]);
    bindFormBuilderFrontendSite($form->site);

    livewire(FormComponent::class, ['handle' => 'lead-form'])
        ->set('data.email', 'bot@example.com')
        ->set('data.company_website', 'https://spam.example')
        ->call('submit')
        ->assertHasNoErrors()
        ->assertSet('submitted', true);

    Event::assertNotDispatched(FormSubmitted::class);

    expect(Submission::query()->count())->toBe(0);
});

it('throttles repeated public form submissions for the configured email field key and ip address', function (): void {
    config()->set('capell-form-builder.throttle.max_attempts', 2);
    config()->set('capell-form-builder.throttle.decay_seconds', 60);

    $form = Form::factory()->create([
        'name' => 'Lead form',
        'handle' => 'lead-form',
        'schema' => [
            [
                'key' => 'contact_email',
                'label' => 'Email',
                'type' => FormFieldType::Email->value,
                'required' => true,
            ],
        ],
    ]);
    bindFormBuilderFrontendSite($form->site);

    foreach (range(1, 2) as $attempt) {
        livewire(FormComponent::class, ['handle' => 'lead-form'])
            ->set('data.contact_email', 'ben@example.com')
            ->call('submit')
            ->assertHasNoErrors()
            ->assertSet('submitted', true);
    }

    livewire(FormComponent::class, ['handle' => 'lead-form'])
        ->set('data.contact_email', 'ben@example.com')
        ->call('submit')
        ->assertHasErrors(['data'])
        ->assertSee(__('capell-form-builder::message.too_many_submissions'));

    expect(Submission::query()->count())->toBe(2);
});

it('does not spend the hourly per-address budget on submissions that fail validation, but still caps valid ones', function (): void {
    config()->set('capell-form-builder.throttle.max_attempts_per_email', 3);

    $form = Form::factory()->create([
        'handle' => 'typo-form',
        'schema' => [
            ['key' => 'email', 'label' => 'Email', 'type' => FormFieldType::Email->value, 'required' => true],
            ['key' => 'message', 'label' => 'Message', 'type' => FormFieldType::Textarea->value, 'required' => true],
        ],
    ]);
    bindFormBuilderFrontendSite($form->site);

    // Three attempts that forget the message are corrected, not locked out.
    foreach (range(1, 3) as $attempt) {
        livewire(FormComponent::class, ['handle' => 'typo-form'])
            ->set('data.email', 'visitor@example.com')
            ->call('submit')
            ->assertHasErrors(['data.message'])
            ->assertSet('submitted', false);
    }

    foreach (range(1, 3) as $attempt) {
        livewire(FormComponent::class, ['handle' => 'typo-form'])
            ->set('data.email', 'visitor@example.com')
            ->set('data.message', 'Hello')
            ->call('submit')
            ->assertHasNoErrors()
            ->assertSet('submitted', true);
    }

    // A fourth valid submission to the same address within the hour is still refused.
    livewire(FormComponent::class, ['handle' => 'typo-form'])
        ->set('data.email', 'visitor@example.com')
        ->set('data.message', 'Hello again')
        ->call('submit')
        ->assertHasErrors(['data'])
        ->assertSee(__('capell-form-builder::message.too_many_submissions'));

    expect(Submission::query()->count())->toBe(3);
});

function formComponentSubmissionPayload(Submission $submission): SubmissionPayloadData
{
    $payload = $submission->payload;

    throw_unless($payload instanceof SubmissionPayloadData, RuntimeException::class, 'Expected form submission payload data to be cast.');

    return $payload;
}

function formComponentSubmissionMeta(Submission $submission): SubmissionMetaData
{
    $meta = $submission->meta;

    throw_unless($meta instanceof SubmissionMetaData, RuntimeException::class, 'Expected form submission meta data to be cast.');

    return $meta;
}

/**
 * @return array{original_name: string, mime_type: string, size: int, disk: string, path: string}
 */
function formComponentStoredFileReference(SubmissionPayloadData $payload, string $key): array
{
    $fileReference = $payload->values[$key] ?? null;

    throw_unless(is_array($fileReference), RuntimeException::class, 'Expected stored file reference array.');
    throw_unless(is_string($fileReference['original_name'] ?? null), RuntimeException::class, 'Expected stored file original name.');
    throw_unless(is_string($fileReference['mime_type'] ?? null), RuntimeException::class, 'Expected stored file MIME type.');
    throw_unless(is_int($fileReference['size'] ?? null), RuntimeException::class, 'Expected stored file size.');
    throw_unless(is_string($fileReference['disk'] ?? null), RuntimeException::class, 'Expected stored file disk.');
    throw_unless(is_string($fileReference['path'] ?? null), RuntimeException::class, 'Expected stored file path.');

    return [
        'original_name' => $fileReference['original_name'],
        'mime_type' => $fileReference['mime_type'],
        'size' => $fileReference['size'],
        'disk' => $fileReference['disk'],
        'path' => $fileReference['path'],
    ];
}

it('renders contact form controls with light and dark treatments', function (string $type): void {
    $form = Form::factory()->create([
        'handle' => 'contact-presentation',
        'name' => 'Contact the studio',
        'description' => 'Tell us about your project.',
        'schema' => [
            ['key' => 'enquiry', 'label' => 'Your enquiry', 'type' => $type, 'help_text' => 'Include your timescale.'],
        ],
    ]);
    bindFormBuilderFrontendSite($form->site);
    $html = livewire(FormComponent::class, ['handle' => 'contact-presentation'])->html();
    $dom = new RenderedHtml($html);

    $expectedClasses = [
        'title' => ['text-gray-950', 'dark:text-gray-50'],
        'description' => ['text-gray-600', 'dark:text-gray-300'],
        'label' => ['text-gray-900', 'dark:text-gray-100'],
        'help' => ['text-gray-500', 'dark:text-gray-400'],
        'control' => ['border-gray-300', 'dark:border-white/20', 'dark:bg-white/5', 'dark:text-white', 'dark:placeholder:text-gray-400'],
        'submit' => ['min-h-11', 'bg-gray-950', 'text-white', 'dark:bg-white', 'dark:text-gray-950', 'dark:hover:bg-gray-200'],
    ];
    foreach ($expectedClasses as $part => $classes) {
        $element = $dom->element('//*[contains(concat(" ", normalize-space(@class), " "), " capell-form__' . $part . ' ")]');
        expect(explode(' ', $element->getAttribute('class')))->toContain(...$classes);
    }

    expect($html)->not->toContain('capell-app/form-builder')->not->toContain('data-model')->not->toContain('data-field-path');
})->with(['text', 'textarea', 'select', 'file', 'payment']);

it('renders dark contact step navigation without losing touch targets', function (): void {
    $form = Form::factory()->create([
        'handle' => 'contact-steps',
        'schema' => [
            ['key' => 'company', 'label' => 'Company', 'type' => 'text', 'step_key' => 'Company'],
            ['key' => 'contact', 'label' => 'Contact', 'type' => 'text', 'step_key' => 'Contact'],
        ],
    ]);
    bindFormBuilderFrontendSite($form->site);
    $component = livewire(FormComponent::class, ['handle' => 'contact-steps']);
    $dom = new RenderedHtml($component->html());
    expect(explode(' ', $dom->element('//p[contains(@class, "capell-form__step-count")]')->getAttribute('class')))->toContain('dark:text-gray-400');
    expect(explode(' ', $dom->element('//button[contains(@class, "capell-form__next")]')->getAttribute('class')))->toContain('min-h-11', 'dark:bg-white', 'dark:text-gray-950', 'dark:hover:bg-gray-200');
    $component->call('nextStep')->assertHasNoErrors();
    $dom = new RenderedHtml($component->html());
    expect(explode(' ', $dom->element('//button[contains(@class, "capell-form__previous")]')->getAttribute('class')))->toContain('min-h-11', 'dark:border-white/20', 'dark:bg-transparent', 'dark:text-gray-100', 'dark:hover:bg-white/10');
});

it("lists an earlier step's error in the final summary, takes the visitor back to it and announces errors once", function (): void {
    $form = Form::factory()->create([
        'handle' => 'summary-steps',
        'schema' => [
            ['key' => 'email', 'label' => 'Email', 'type' => FormFieldType::Email->value, 'required' => true, 'step_key' => 'Contact'],
            ['key' => 'budget', 'label' => 'Budget', 'type' => FormFieldType::Number->value, 'required' => true, 'step_key' => 'Project'],
        ],
    ]);
    bindFormBuilderFrontendSite($form->site);

    $component = livewire(FormComponent::class, ['handle' => 'summary-steps', 'instanceId' => 'summary-steps'])
        ->set('data.email', 'ben@example.com')
        ->call('nextStep')
        ->set('data.email', 'not-an-email')
        ->set('data.budget', 100)
        ->call('submit')
        ->assertHasErrors(['data.email'])
        ->assertSet('currentStepKey', 'project')
        ->assertElementExists('button[wire\\:click="goToStep(\'contact\')"]');

    expect(substr_count($component->html(), 'role="alert"'))->toBe(1);

    $component->call('goToStep', 'contact')
        ->assertSet('currentStepKey', 'contact')
        ->assertElementExists('a[href="#capell-form-summary-steps-email"]');
});

it('says a variable payment amount is entered in the smallest currency unit', function (): void {
    $form = Form::factory()->create([
        'handle' => 'variable-payment',
        'schema' => [['key' => 'amount', 'label' => 'Amount', 'type' => FormFieldType::Payment->value, 'required' => true]],
    ]);
    bindFormBuilderFrontendSite($form->site);

    livewire(FormComponent::class, ['handle' => 'variable-payment', 'instanceId' => 'pay'])
        ->assertSee(__('capell-form-builder::form.payment_amount_unit_hint'))
        ->assertElementExists('input[aria-describedby="capell-form-pay-amount-unit"]');
});
