<?php

declare(strict_types=1);

use Capell\FormBuilder\Data\SubmissionPayloadData;
use Capell\FormBuilder\Filament\Resources\Submissions\Pages\ListSubmissions;
use Capell\FormBuilder\Mail\FormSubmissionNotificationMail;
use Capell\FormBuilder\Models\Submission;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

it('shows an enquiry as readable answers with a button that opens it', function (): void {
    $this->actingAsAdmin();
    Submission::factory()->create();
    $submission = Submission::factory()->create(['payload' => new SubmissionPayloadData(values: [
        'your_name' => 'Rosa *Marsh*',
        'message' => "Is the harbour open on Sunday?\n\n    We are 4 people <b>and</b> a dog. [x](https://evil.test)",
    ])]);

    $mail = new FormSubmissionNotificationMail($submission);
    $html = $mail->render();

    expect($html)->toMatch('~<strong[^>]*>Your Name:</strong> Rosa \*Marsh\*~')
        ->toMatch('~Sunday\?<br\s*/?>\s*We are 4 people &lt;b&gt;and&lt;/b&gt; a dog~')
        ->not->toContain('**')
        ->not->toContain('<pre')
        ->not->toContain('<code')
        ->not->toContain('href="https://evil.test"');
    $mail->assertSeeInText('Your Name: Rosa *Marsh*');

    preg_match('~href="([^"]*tableAction[^"]*)"~', $html, $link);
    parse_str((string) parse_url(html_entity_decode($link[1] ?? ''), PHP_URL_QUERY), $query);

    Livewire::withQueryParams($query)->test(ListSubmissions::class)
        ->call('mountDefaultActions')
        ->assertSet('mountedActions.0.name', 'view_payload')
        ->assertMountedActionModalSee('Is the harbour open on Sunday?');
});

it('sends an enquiry whose name and message use letters beyond plain English', function (): void {
    // Bug caught: the line-break rule cut "Å" and the Russian "х" in half, and the email was refused.
    $submission = Submission::factory()->create(['payload' => new SubmissionPayloadData(values: [
        'your_name' => 'Åsa Öberg',
        'message' => "Мы хотим приехать — у вас всё хорошо?\r\n\r\nЖдём ваш ответ, спасибо за успех\nх",
    ])]);

    $mail = new FormSubmissionNotificationMail($submission);

    expect($mail->render())->toContain('Åsa Öberg')
        ->toMatch('~Мы хотим приехать — у вас всё хорошо\?<br\s*/?>\s*Ждём ваш ответ, спасибо за успех<br\s*/?>\s*х~u');
    $mail->assertSeeInText('Your Name: Åsa Öberg');
    $mail->assertSeeInText('Мы хотим приехать — у вас всё хорошо?');
});

it('prints the name of the form as it was typed', function (string $name): void {
    $submission = Submission::factory()->create();
    $submission->form->update(['name' => $name]);

    $mail = new FormSubmissionNotificationMail($submission->refresh());

    // One pass of decoding is what a mail program does; a second would hide the codes from this test.
    expect(html_entity_decode($mail->render(), ENT_QUOTES | ENT_HTML5))->toContain('A new submission was received for ' . $name . '.');
    $mail->assertSeeInText('A new submission was received for ' . $name . '.');
})->with(['Contact (UK)', "Rosa & Sons' drop-in", '*Large* [orders](https://evil.test)', '<b>Bookings</b>']);

it('links the team to an address of this installation', function (): void {
    $submission = Submission::factory()->create();
    config()->set('app.url', 'https://tidewater.test');
    URL::setRequest(Request::create('https://elsewhere.example/'));

    expect(new FormSubmissionNotificationMail($submission)->content()->with['url'])->toStartWith('https://tidewater.test/');
});
