<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\FormBuilder\Mail\FormSubmissionAutoresponderMail;
use Capell\FormBuilder\Mail\FormSubmissionNotificationMail;
use Capell\FormBuilder\Mail\SubmissionReplyMail;
use Capell\FormBuilder\Models\Submission;
use Capell\FormBuilder\Support\Mail\SiteMail;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;

uses(CreatesAdminUser::class);

it('writes the mails of a form in the name and at the address of its site', function (): void {
    $this->actingAsAdmin();
    $submission = Submission::factory()->createOne();
    $site = Site::query()->whereKey($submission->site_id)->sole();
    $german = Language::factory()->german()->createOne();
    $site->forceFill(['name' => 'Uferhalle', 'default' => false, 'language_id' => $german->getKey()])->save();
    SiteDomain::factory()->createOne([
        'site_id' => $site->getKey(), 'language_id' => $german->getKey(), 'domain' => 'uferhalle.test', 'scheme' => 'https', 'path' => null, 'default' => true,
    ]);
    config([
        'app.name' => 'Tidewater Hall',
        'app.url' => 'https://tidewater.test',
        'mail.default' => 'array',
        'mail.from' => ['address' => 'post@tidewater.test', 'name' => 'Tidewater Hall'],
        'mail.markdown.logo' => 'https://tidewater.test/logo.png',
        'queue.default' => 'sync',
    ]);
    /** @var ArrayObject<int, Email> $sent */
    $sent = new ArrayObject;
    Event::listen(MessageSent::class, static function (MessageSent $event) use ($sent): void {
        $sent->append($event->message);
    });
    $submission->unsetRelation('site');

    Mail::to('gerd@example.test')->send(new FormSubmissionAutoresponderMail('Danke', 'Wir melden uns.', $site));
    Mail::to('gerd@example.test')->send(new SubmissionReplyMail($submission, 'Ihre Frage', 'Ja, sonntags auch.'));
    Mail::to('team@example.test')->send(new FormSubmissionNotificationMail($submission));

    expect($sent)->toHaveCount(3)
        ->and((string) $sent[0]?->getHtmlBody())->toContain('Wir melden uns.')
        ->and((string) $sent[1]?->getHtmlBody())->toContain('Ja, sonntags auch.');

    foreach ($sent as $mail) {
        expect($mail->getFrom()[0]->getName())->toBe('Uferhalle')
            ->and($mail->getFrom()[0]->getAddress())->toBe('post@tidewater.test')
            ->and((string) $mail->getTextBody())->toContain('Uferhalle: https://uferhalle.test')
            ->and((string) $mail->getHtmlBody())->toContain('Uferhalle')
            ->and($mail->getHtmlBody() . $mail->getTextBody())->not->toContain('Tidewater');
    }

    expect(config('app.name'))->toBe('Tidewater Hall')
        ->and(config('mail.markdown.logo'))->toBe('https://tidewater.test/logo.png');
});

it('leaves the mails of a form on the default site as they were', function (): void {
    config([
        'app.name' => 'Tidewater Hall',
        'app.url' => 'https://tidewater.test',
        'mail.default' => 'array',
        'mail.from' => ['address' => 'post@tidewater.test', 'name' => 'Tidewater Hall'],
        'mail.markdown.logo' => 'https://tidewater.test/logo.png',
        'queue.default' => 'sync',
    ]);
    /** @var ArrayObject<int, Email> $sent */
    $sent = new ArrayObject;
    Event::listen(MessageSent::class, static function (MessageSent $event) use ($sent): void {
        $sent->append($event->message);
    });
    Mail::to('gerd@example.test')->send(new FormSubmissionAutoresponderMail('Thanks', 'We will be in touch.', Site::factory()->createOne(['default' => true])));

    expect($sent[0]?->getFrom()[0]->getName())->toBe('Tidewater Hall')
        ->and((string) $sent[0]?->getHtmlBody())->toContain('Tidewater Hall')->toContain('We will be in touch.');
});

it('writes the notice to the team in the language of the site', function (): void {
    config(['app.locale' => 'en', 'mail.default' => 'array', 'mail.from' => ['address' => 'post@tidewater.test', 'name' => 'Tidewater Hall']]);
    app()->setLocale('en');
    $this->actingAsAdmin();
    $submission = Submission::factory()->createOne();
    Site::query()->whereKey($submission->site_id)->sole()
        ->forceFill(['language_id' => Language::factory()->german()->createOne()->getKey()])->save();
    /** @var ArrayObject<int, Email> $sent */
    $sent = new ArrayObject;
    Event::listen(MessageSent::class, static function (MessageSent $event) use ($sent): void {
        $sent->append($event->message);
    });
    $submission->unsetRelation('site');

    Mail::to('team@example.test')->send(new FormSubmissionNotificationMail($submission));

    expect((string) $sent[0]?->getHtmlBody())->toContain(__('capell-form-builder::message.notification_open', locale: 'de'))
        ->not->toContain(__('capell-form-builder::message.notification_open', locale: 'en'));
});

it('sends an automatic answer that was queued before mails knew their site', function (): void {
    config(['app.name' => 'Tidewater Hall', 'mail.markdown.logo' => null]);
    $waiting = new FormSubmissionAutoresponderMail('Thanks', 'We will be in touch.', Site::factory()->createOne())->__serialize();
    expect($waiting)->toHaveKey('site');
    unset($waiting['site']);

    $queued = new ReflectionClass(FormSubmissionAutoresponderMail::class)->newInstanceWithoutConstructor();
    $queued->__unserialize($waiting);

    expect($queued->render())->toContain('Tidewater Hall')->toContain('We will be in touch.');
});

it('keeps the lines of a reply as they were typed', function (): void {
    $reply = new SubmissionReplyMail(Submission::factory()->createOne(), 'Your question', "Kind regards,\nAnna <Tidewater>\n01234 567890");

    expect(preg_match('#Kind regards,\s*<br ?/?>\s*Anna &lt;Tidewater&gt;\s*<br ?/?>\s*01234 567890#', $reply->render()))->toBe(1);
});

it('leaves the name of the installation in place for the next mail when a mail cannot be written', function (): void {
    config([
        'app.name' => 'Tidewater Hall',
        'app.url' => 'https://tidewater.test',
        'mail.default' => 'array',
        'mail.from' => ['address' => 'post@tidewater.test', 'name' => 'Tidewater Hall'],
        'mail.markdown.logo' => 'https://tidewater.test/logo.png',
        'queue.default' => 'sync',
    ]);
    $broken = new class
    {
        public function __toString(): string
        {
            throw new RuntimeException('This line cannot be written.');
        }
    };
    $layout = SiteMail::layout(Site::factory()->createOne(['name' => 'Uferhalle', 'default' => false]));
    $write = fn (): string => (string) resolve(Markdown::class)->render('capell-form-builder::mail.submission-autoresponder', ['messageBody' => 'Hallo', 'siteUrl' => $broken] + $layout);

    expect($write)->toThrow('This line cannot be written.')
        ->and(config('app.name'))->toBe('Tidewater Hall')
        ->and(config('mail.markdown.logo'))->toBe('https://tidewater.test/logo.png');
});
