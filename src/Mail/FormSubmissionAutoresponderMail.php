<?php

declare(strict_types=1);

namespace Capell\FormBuilder\Mail;

use Capell\Core\Models\Site;
use Capell\FormBuilder\Queue\Middleware\SuppressInactivePostmarkRecipientFailure;
use Capell\FormBuilder\Support\Mail\SiteMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class FormSubmissionAutoresponderMail extends Mailable implements ShouldQueue
{
    use Queueable;
    use SerializesModels;

    /** Not promoted: a mail queued before this was added has no site. */
    public ?Site $site = null;

    public function __construct(
        public string $subjectLine,
        public string $messageBody,
        ?Site $site = null,
    ) {
        $this->site = $site;
        $this->afterCommit();
        $this->through([new SuppressInactivePostmarkRecipientFailure]);
    }

    public function envelope(): Envelope
    {
        return new Envelope(from: SiteMail::from($this->site), subject: $this->subjectLine);
    }

    public function content(): Content
    {
        return new Content(markdown: 'capell-form-builder::mail.submission-autoresponder', with: SiteMail::layout($this->site));
    }
}
