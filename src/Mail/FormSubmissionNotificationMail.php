<?php

declare(strict_types=1);

namespace Capell\FormBuilder\Mail;

use Capell\Admin\Support\AdminPanelEntrypoint;
use Capell\Admin\Support\Auth\AccountLinkAddress;
use Capell\FormBuilder\Actions\BuildSubmissionPayloadEntriesAction;
use Capell\FormBuilder\Filament\Resources\Submissions\SubmissionResource;
use Capell\FormBuilder\Models\Submission;
use Capell\FormBuilder\Queue\Middleware\SuppressInactivePostmarkRecipientFailure;
use Capell\FormBuilder\Support\EmailText;
use Capell\FormBuilder\Support\Mail\SiteMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class FormSubmissionNotificationMail extends Mailable implements ShouldQueue
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public Submission $submission,
        public ?string $replyToAddress = null,
    ) {
        $this->locale(SiteMail::locale($submission->site));
        $this->afterCommit();
        $this->through([new SuppressInactivePostmarkRecipientFailure]);
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            from: SiteMail::from($this->submission->site),
            replyTo: $this->replyToAddress !== null ? [new Address($this->replyToAddress)] : [],
            subject: (string) __('capell-form-builder::message.notification_subject', [
                'form' => $this->submission->form->name ?? __('capell-form-builder::generic.form'),
            ]),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'capell-form-builder::mail.submission-notification',
            with: [
                ...SiteMail::layout($this->submission->site),
                'formName' => EmailText::literal($this->submission->form->name ?? (string) __('capell-form-builder::generic.form')),
                'entries' => BuildSubmissionPayloadEntriesAction::run($this->submission)
                    ->map(static fn (array $entry): array => [
                        'label' => EmailText::literal($entry['label']),
                        'value' => EmailText::literal($entry['value']),
                    ])
                    ->all(),
                'url' => resolve(AccountLinkAddress::class)->trusted(SubmissionResource::getUrl('index', [
                    'tableAction' => 'view_payload',
                    'tableActionRecord' => $this->submission->getKey(),
                ], panel: AdminPanelEntrypoint::panel())),
            ],
        );
    }
}
