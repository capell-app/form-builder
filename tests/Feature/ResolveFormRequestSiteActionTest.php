<?php

declare(strict_types=1);

use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\FormBuilder\Actions\ResolveFormRequestSiteAction;
use Capell\FormBuilder\Livewire\FormComponent;
use Capell\FormBuilder\Support\FormRequestContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Mechanisms\HandleComponents\ComponentContext;

/** A form request the visitor's page issued from the given host, as Livewire's verified snapshot carries it. */
function formRequestOnHost(string $host): void
{
    app()->instance('request', Request::create('https://' . $host . '/contact', 'POST'));

    FormRequestContext::captureVerifiedSnapshot(['memo' => [
        'origin' => 'https://' . $host,
        'path' => 'contact',
        'basePath' => '',
    ]]);
}

it('finds the site a form request was issued from', function (): void {
    $domain = SiteDomain::factory()->createOne(['domain' => 'forms.example', 'scheme' => 'https', 'path' => null]);
    formRequestOnHost('forms.example');

    $site = ResolveFormRequestSiteAction::run();
    throw_unless($site instanceof Site, RuntimeException::class, 'Expected the issuing site.');

    expect($site->getKey())->toBe($domain->site_id);
});

it('refuses the form, and reports it, when the issuing site cannot be loaded', function (): void {
    Exceptions::fake();
    $domain = SiteDomain::factory()->createOne(['domain' => 'forms.example', 'scheme' => 'https', 'path' => null]);
    // A site with no translation for its domain's language cannot be loaded by Core's resolver.
    $domain->site->translations()->delete();
    formRequestOnHost('forms.example');

    expect(ResolveFormRequestSiteAction::run())->toBeNull();

    Exceptions::assertReported(fn (Exception $exception): bool => str_contains($exception->getMessage(), 'No translation found for site'));
});

it('refuses the form without reporting it when no site answers the issuing host', function (): void {
    Exceptions::fake();
    SiteDomain::factory()->createOne(['domain' => 'forms.example', 'scheme' => 'https', 'path' => null]);
    formRequestOnHost('unknown.example');

    expect(ResolveFormRequestSiteAction::run())->toBeNull();

    Exceptions::assertNothingReported();
});

it('keeps the issuing origin Livewire wrote when the form has no verified request context', function (): void {
    // A form dehydrated during a Livewire update that carried no verified form context.
    app()->instance('request', Request::create('https://forms.example/livewire/update', 'POST'));
    request()->attributes->set(FormRequestContext::class, null);
    $component = new FormComponent;
    $context = new ComponentContext($component);
    // Livewire's persistent middleware has already signed the request's own origin into the memo.
    $context->addMemo('origin', 'https://forms.example');

    FormRequestContext::dehydrate($component, $context);

    // An empty origin makes Livewire refuse the visitor's next update with 404.
    expect($context->memo['origin'])->toBe('https://forms.example');
});
