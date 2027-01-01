<?php

declare(strict_types=1);

use Capell\Core\Contracts\Security\ResolvesHostAddresses;
use Capell\Core\Events\Capabilities\FormSubmissionReceived;
use Capell\FormBuilder\Actions\BuildSubmissionPayloadEntriesAction;
use Capell\FormBuilder\Actions\BuildSubmissionsCsvAction;
use Capell\FormBuilder\Actions\CreateSubmissionAction;
use Capell\FormBuilder\Actions\RedactSubmissionWebhookErrorMessageAction;
use Capell\FormBuilder\Actions\SendSubmissionNotificationAction;
use Capell\FormBuilder\Data\SubmissionMetaData;
use Capell\FormBuilder\Enums\SubmissionStatus;
use Capell\FormBuilder\Events\FormSubmitted;
use Capell\FormBuilder\Jobs\DispatchSubmissionWebhookJob;
use Capell\FormBuilder\Mail\FormSubmissionNotificationMail;
use Capell\FormBuilder\Models\Form;
use Capell\FormBuilder\Models\Submission;
use Capell\FormBuilder\Tests\Fixtures\StaticHostAddressResolver;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    app()->instance(ResolvesHostAddresses::class, new StaticHostAddressResolver([
        'hooks.example.test' => ['93.184.216.34'],
    ]));
});

it('rejects an invalid stored calculation before saving or dispatching a submission', function (): void {
    Event::fake([FormSubmitted::class]);
    $form = Form::factory()->create([
        'schema' => [[
            'key' => 'total',
            'label' => 'Total',
            'type' => 'calculation',
            'calculation_expression' => '2 *',
        ]],
    ]);
    Queue::fake();

    expect(fn (): Submission => CreateSubmissionAction::run($form, [], new SubmissionMetaData))
        ->toThrow(ValidationException::class);

    expect(Submission::query()->count())->toBe(0);
    Event::assertNotDispatched(FormSubmitted::class);
    Queue::assertNothingPushed();
});

it('validates and stores a submission', function (): void {
    Event::fake([FormSubmitted::class]);

    $form = Form::factory()->create([
        'schema' => [
            [
                'key' => 'email',
                'label' => 'Email',
                'type' => 'email',
                'required' => true,
                'validation_rules' => ['email'],
            ],
        ],
    ]);

    $submission = CreateSubmissionAction::run(
        form: $form,
        input: ['email' => 'ben@example.com'],
        meta: new SubmissionMetaData(ipAddress: '127.0.0.1', userAgent: 'Pest'),
    );

    expect($submission->exists)->toBeTrue()
        ->and($submission->form->is($form))->toBeTrue()
        ->and($submission->site_id)->toBe($form->site_id)
        ->and($submission->payload->values)->toBe(['email' => 'ben@example.com'])
        ->and($submission->status)->toBe(SubmissionStatus::New);

    Event::assertDispatched(
        FormSubmitted::class,
        fn (FormSubmitted $event): bool => $event->submission?->is($submission)
            && $event->payload === ['email' => 'ben@example.com']
            && $event->submissionData->stored
            && $event->submissionData->submissionId === $submission->getKey()
            && $event->submissionData->payload->values === ['email' => 'ben@example.com']
            && $event->submissionData->metadata->ipAddress === '127.0.0.1',
    );
});

it('does not store honeypot values in payload', function (): void {
    $form = Form::factory()->create([
        'schema' => [
            ['key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true, 'validation_rules' => ['email']],
            ['key' => 'company_website', 'label' => 'Company website', 'type' => 'honeypot', 'required' => false],
        ],
    ]);

    $submission = CreateSubmissionAction::run(
        form: $form,
        input: ['email' => 'ben@example.com', 'company_website' => null],
        meta: new SubmissionMetaData,
    );

    expect($submission->payload->values)->toBe(['email' => 'ben@example.com']);
});

it('stores triggered honeypot submissions as spam without dispatching submission events', function (): void {
    Event::fake([FormSubmitted::class]);

    $form = Form::factory()->create([
        'schema' => [
            ['key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true, 'validation_rules' => ['email']],
            ['key' => 'company_website', 'label' => 'Company website', 'type' => 'honeypot', 'required' => false],
        ],
    ]);

    $submission = CreateSubmissionAction::run(
        form: $form,
        input: ['email' => 'bot@example.com', 'company_website' => 'https://spam.example'],
        meta: new SubmissionMetaData(ipAddress: '127.0.0.1', userAgent: 'Bot'),
    );

    expect($submission->status)->toBe(SubmissionStatus::Spam)
        ->and($submission->payload->values)->toBe([])
        ->and($submission->meta->spamScore)->toBe(100)
        ->and($submission->meta->spamReasons)->toContain('honeypot');

    Event::assertNotDispatched(FormSubmitted::class);
});

it('stores scored spam submissions without dispatching submission events', function (): void {
    Event::fake([FormSubmitted::class]);
    config()->set('capell-form-builder.spam_scoring.max_links', 0);
    config()->set('capell-form-builder.spam_scoring.blocked_keywords', ['rank-fast']);

    $form = Form::factory()->create([
        'schema' => [
            ['key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true, 'validation_rules' => ['email']],
            ['key' => 'message', 'label' => 'Message', 'type' => 'textarea', 'required' => true],
        ],
    ]);

    $submission = CreateSubmissionAction::run(
        form: $form,
        input: [
            'email' => 'person@example.com',
            'message' => 'rank-fast https://one.example https://two.example https://three.example https://four.example',
        ],
        meta: new SubmissionMetaData(userAgent: 'Pest'),
    );

    expect($submission->status)->toBe(SubmissionStatus::Spam)
        ->and($submission->payload->values)->toBe([
            'email' => 'person@example.com',
            'message' => 'rank-fast https://one.example https://two.example https://three.example https://four.example',
        ])
        ->and($submission->meta->spamScore)->toBeGreaterThanOrEqual(75)
        ->and($submission->meta->spamReasons)->toContain('too_many_links');

    Event::assertNotDispatched(FormSubmitted::class);
});

it('throws a validation exception for invalid data', function (): void {
    $form = Form::factory()->create([
        'schema' => [
            ['key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true, 'validation_rules' => ['email']],
        ],
    ]);

    CreateSubmissionAction::run(
        form: $form,
        input: ['email' => 'not-an-email'],
        meta: new SubmissionMetaData,
    );
})->throws(ValidationException::class);

it('stores valid submissions when notification queueing fails', function (): void {
    Event::fake([FormSubmitted::class]);
    Mail::shouldReceive('to')
        ->once()
        ->andThrow(new RuntimeException('SMTP unavailable'));

    $form = Form::factory()->create([
        'settings' => [
            'store_submissions' => true,
            'notification_email' => 'hello@capell.app',
        ],
        'schema' => [
            ['key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true, 'validation_rules' => ['email']],
        ],
    ]);

    $submission = CreateSubmissionAction::run(
        form: $form,
        input: ['email' => 'ben@example.com'],
        meta: new SubmissionMetaData,
    );

    expect($submission->exists)->toBeTrue()
        ->and(Submission::query()->whereKey($submission->getKey())->exists())->toBeTrue();
});

it('keeps the mail and the webhook of a saved enquiry when another package fails on it', function (): void {
    Mail::fake();
    Queue::fake();
    Exceptions::fake();
    Event::listen(FormSubmissionReceived::class, static function (): never {
        throw new RuntimeException('Another package is broken');
    });
    $form = Form::factory()->create([
        'settings' => ['store_submissions' => true, 'notification_email' => 'hello@capell.app'],
        'schema' => [['key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true]],
    ]);

    $submission = CreateSubmissionAction::run(form: $form, input: ['email' => 'ben@example.com'], meta: new SubmissionMetaData);

    expect($submission->exists)->toBeTrue();
    Mail::assertQueued(FormSubmissionNotificationMail::class);
    Queue::assertPushed(DispatchSubmissionWebhookJob::class);
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'Another package is broken');
});

it('accepts an enquiry whose webhook is refused while it is being sent', function (): void {
    config(['queue.default' => 'sync']);
    Mail::fake();
    Exceptions::fake();
    Http::fake(['https://hooks.example.test/form' => Http::response([], 500)]);
    $form = Form::factory()->create([
        'settings' => ['store_submissions' => true, 'webhook_url' => 'https://hooks.example.test/form'],
        'schema' => [['key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true]],
    ]);

    $submission = CreateSubmissionAction::run(form: $form, input: ['email' => 'ben@example.com'], meta: new SubmissionMetaData);

    expect($submission->exists)->toBeTrue();
});

it('does not send notifications for spam submissions when called directly', function (): void {
    Mail::fake();

    $form = Form::factory()->create([
        'settings' => [
            'store_submissions' => true,
            'notification_email' => 'hello@capell.app',
        ],
        'schema' => [
            ['key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true, 'validation_rules' => ['email']],
        ],
    ]);

    $submission = Submission::factory()->for($form)->create([
        'payload' => ['values' => ['email' => 'attacker@example.com']],
        'status' => SubmissionStatus::Spam,
    ]);

    SendSubmissionNotificationAction::run($submission);

    Mail::assertNotQueued(FormSubmissionNotificationMail::class);
});

it('accepts a choice with a comma or a quotation mark in it', function (string $choice): void {
    Mail::fake();
    Queue::fake();
    $form = Form::factory()->create([
        'schema' => [['key' => 'place', 'label' => 'Place', 'type' => 'select', 'required' => true, 'options' => [$choice => $choice, 'other' => 'Other']]],
    ]);

    $submission = CreateSubmissionAction::run(form: $form, input: ['place' => $choice], meta: new SubmissionMetaData);

    expect($submission->payload->values)->toBe(['place' => $choice]);
})->with(['Reading, UK', 'The "old" hall']);

it('does not validate or store fields hidden by conditional logic', function (): void {
    $form = Form::factory()->create([
        'schema' => [
            [
                'key' => 'interest',
                'label' => 'Interest',
                'type' => 'select',
                'required' => true,
                'options' => [
                    'sales' => 'Sales',
                    'support' => 'Support',
                ],
            ],
            [
                'key' => 'support_message',
                'label' => 'Support message',
                'type' => 'textarea',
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

    $submission = CreateSubmissionAction::run(
        form: $form,
        input: [
            'interest' => 'sales',
            'support_message' => 'This should be ignored.',
        ],
        meta: new SubmissionMetaData,
    );

    expect($submission->payload->values)->toBe([
        'interest' => 'sales',
    ]);
});

it('exports stored submissions to csv', function (): void {
    $form = Form::factory()->create([
        'name' => 'Contact',
        'handle' => 'contact',
        'schema' => [
            ['key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true],
            ['key' => 'message', 'label' => 'Message', 'type' => 'textarea', 'required' => true],
        ],
    ]);

    Submission::factory()->for($form)->create([
        'payload' => ['values' => ['email' => 'ben@example.com', 'message' => 'Hello']],
    ]);

    $csv = BuildSubmissionsCsvAction::run($form);

    expect($csv)->toContain('submission_id,form_id,form_name,site_id,status,submitted_at,email,message')
        ->and($csv)->toContain('ben@example.com,Hello');
});

it('dispatches configured submission webhooks after successful stored submissions', function (): void {
    Queue::fake();

    /** @var array<string, mixed>|null $requestOptions */
    $requestOptions = null;

    Http::fake(function (Request $request, array $options) use (&$requestOptions): PromiseInterface {
        $requestOptions = $options;

        return Http::response(['ok' => true]);
    });

    $form = Form::factory()->create([
        'settings' => [
            'store_submissions' => true,
            'webhook_url' => 'https://hooks.example.test/form',
        ],
        'schema' => [
            ['key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true, 'validation_rules' => ['email']],
        ],
    ]);

    $submission = CreateSubmissionAction::run(
        form: $form,
        input: ['email' => 'ben@example.com'],
        meta: new SubmissionMetaData(url: 'https://example.test/contact'),
    );

    Http::assertNothingSent();
    $submissionId = $submission->getKey();
    throw_unless(is_int($submissionId), RuntimeException::class, 'Submission must have an integer key.');

    Queue::assertPushed(
        DispatchSubmissionWebhookJob::class,
        fn (DispatchSubmissionWebhookJob $job): bool => $job->submissionId === $submissionId,
    );

    new DispatchSubmissionWebhookJob($submissionId)->handle();

    Http::assertSent(fn ($request): bool => $request->url() === 'https://hooks.example.test/form'
        && $request['event'] === 'form.submitted'
        && $request->hasHeader('Host', 'hooks.example.test')
        && $request['form']['handle'] === $form->handle
        && $request['submission']['payload']['email'] === 'ben@example.com');

    expect(data_get($requestOptions, 'allow_redirects'))->toBeFalse()
        ->and(data_get($requestOptions, 'curl.' . CURLOPT_RESOLVE))->toBe(['hooks.example.test:443:93.184.216.34']);
});

it('blocks configured submission webhooks to private hosts', function (): void {
    Queue::fake();

    Http::fake();

    $form = Form::factory()->create([
        'settings' => [
            'store_submissions' => true,
            'webhook_url' => 'https://127.0.0.1/form',
        ],
        'schema' => [
            ['key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true, 'validation_rules' => ['email']],
        ],
    ]);

    $submission = CreateSubmissionAction::run(
        form: $form,
        input: ['email' => 'ben@example.com'],
        meta: new SubmissionMetaData(url: 'https://example.test/contact'),
    );

    expect($submission->exists)->toBeTrue();

    Http::assertNothingSent();
});

it('blocks plaintext configured submission webhooks by default', function (): void {
    Queue::fake();

    Http::fake();

    $form = Form::factory()->create([
        'settings' => [
            'store_submissions' => true,
            'webhook_url' => 'http://hooks.example.test/form',
        ],
        'schema' => [
            ['key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true, 'validation_rules' => ['email']],
        ],
    ]);

    CreateSubmissionAction::run(
        form: $form,
        input: ['email' => 'ben@example.com'],
        meta: new SubmissionMetaData(url: 'https://example.test/contact'),
    );

    Http::assertNothingSent();
});

it('keeps stored submissions when configured webhooks fail', function (): void {
    Queue::fake();

    Http::fake([
        'https://hooks.example.test/form' => Http::response([], 500),
    ]);

    $form = Form::factory()->create([
        'settings' => [
            'store_submissions' => true,
            'webhook_url' => 'https://hooks.example.test/form',
        ],
        'schema' => [
            ['key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true, 'validation_rules' => ['email']],
        ],
    ]);

    $submission = CreateSubmissionAction::run(
        form: $form,
        input: ['email' => 'ben@example.com'],
        meta: new SubmissionMetaData,
    );

    expect($submission->exists)->toBeTrue()
        ->and(Submission::query()->whereKey($submission->getKey())->exists())->toBeTrue();
});

it('redacts secret-like values from submission webhook error messages', function (): void {
    $message = RedactSubmissionWebhookErrorMessageAction::run(
        'Authorization: Bearer bearer-token-secret api_key=form-webhook-secret token=query-token-secret',
        'https://hooks.example.test/form?api_key=form-webhook-secret&token=query-token-secret',
    );

    expect($message)->toContain('Authorization: Bearer [redacted]')
        ->and($message)->toContain('api_key=[redacted]')
        ->and($message)->toContain('token=[redacted]')
        ->and($message)->not->toContain('bearer-token-secret')
        ->and($message)->not->toContain('form-webhook-secret')
        ->and($message)->not->toContain('query-token-secret');
});

it('removes an uploaded file again when the submission row fails to save', function (): void {
    $disk = config('capell-form-builder.uploads.disk');
    Storage::fake(is_string($disk) ? $disk : 'local');
    Submission::saving(static function (): never {
        throw new RuntimeException('Database unavailable');
    });
    $form = Form::factory()->create([
        'schema' => [
            ['key' => 'brief', 'label' => 'Brief', 'type' => 'file', 'required' => true, 'accepted_file_types' => ['pdf']],
        ],
    ]);

    expect(fn (): Submission => CreateSubmissionAction::run(
        form: $form,
        input: ['brief' => UploadedFile::fake()->create('brief.pdf', 12, 'application/pdf')],
        meta: new SubmissionMetaData,
    ))->toThrow(RuntimeException::class, 'Database unavailable');

    expect(Storage::disk(is_string($disk) ? $disk : 'local')->allFiles())->toBe([]);
});

it('says of an entry that looked like spam that its file was not kept', function (): void {
    config()->set('capell-form-builder.spam_scoring.blocked_keywords', ['rank-fast']);
    config()->set('capell-form-builder.spam_scoring.spam_threshold', 1);
    Storage::fake('local');
    $form = Form::factory()->create([
        'schema' => [
            ['key' => 'message', 'label' => 'Message', 'type' => 'textarea', 'required' => true],
            ['key' => 'brief', 'label' => 'Brief', 'type' => 'file', 'required' => false],
        ],
        'settings' => ['store_submissions' => true],
    ]);

    $submission = CreateSubmissionAction::run(
        form: $form,
        input: ['message' => 'rank-fast', 'brief' => UploadedFile::fake()->create('brief.pdf', 12, 'application/pdf')],
        meta: new SubmissionMetaData,
    );

    expect($submission->status)->toBe(SubmissionStatus::Spam)
        ->and(BuildSubmissionPayloadEntriesAction::run($submission)->firstWhere('key', 'brief')['value'] ?? null)
        ->toBe(__('capell-form-builder::table.file_not_kept', ['name' => 'brief.pdf']));
});
