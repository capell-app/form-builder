<?php

declare(strict_types=1);

use Capell\Core\Contracts\Capabilities\FormCatalogue;
use Capell\Core\Data\Capabilities\FormReferenceData;
use Capell\Core\Models\Site;
use Capell\FormBuilder\Models\Form;

it('lists the active forms of the site that was asked about', function (): void {
    $site = Site::factory()->createOne();
    $other = Site::factory()->createOne();
    $quote = Form::factory()->createOne(['site_id' => $site->getKey(), 'name' => 'Quote', 'handle' => 'quote', 'is_active' => true, 'schema' => [
        ['key' => 'email', 'label' => 'Your email', 'type' => 'email'],
    ]]);
    Form::factory()->createOne(['site_id' => $site->getKey(), 'name' => 'Call me', 'handle' => 'call-me', 'is_active' => true]);
    Form::factory()->createOne(['site_id' => $site->getKey(), 'name' => 'Old', 'handle' => 'old', 'is_active' => false]);
    Form::factory()->createOne(['site_id' => $other->getKey(), 'name' => 'Theirs', 'handle' => 'theirs', 'is_active' => true]);

    $forms = resolve(FormCatalogue::class)->forms($site->id);

    expect(array_map(static fn (FormReferenceData $form): string => $form->key, $forms))->toBe(['call-me', 'quote'])
        ->and($forms[1]->id)->toBe($quote->getKey())
        ->and($forms[1]->name)->toBe('Quote')
        ->and($forms[1]->siteId)->toBe($site->id)
        ->and($forms[1]->fields)->toBe(['email' => 'Your email'])
        ->and(resolve(FormCatalogue::class)->forms())->toBe([]);
});

it('finds a form by its id only while it is active', function (): void {
    $form = Form::factory()->createOne(['site_id' => Site::factory()->createOne()->getKey(), 'handle' => 'quote', 'is_active' => true]);
    $id = (int) $form->getKey();

    expect(resolve(FormCatalogue::class)->find($id)?->key)->toBe('quote')
        ->and(resolve(FormCatalogue::class)->find($id + 1000))->toBeNull();

    $form->update(['is_active' => false]);

    expect(resolve(FormCatalogue::class)->find($id))->toBeNull();
});
