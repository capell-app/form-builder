<?php

declare(strict_types=1);

use Capell\Core\Models\Site;
use Capell\FormBuilder\Manifest\FormBuilderPermissionsContribution;
use Capell\FormBuilder\Models\Submission;
use Capell\Tests\Support\Concerns\GivesPackageDefaultRoles;
use Illuminate\Support\Facades\Gate;

uses(GivesPackageDefaultRoles::class);

beforeEach(function (): void {
    $this->keepRolesPerSite();
    $this->syncPackageDefaults('capell-app/form-builder', new FormBuilderPermissionsContribution);
});

afterEach(function (): void {
    $this->keepRolesPerSite(false);
});

const ENQUIRY_ABILITIES = ['view', 'reply', 'update', 'delete'];

it('lets an Editor and an Administrator read and answer the enquiries of their own site, and not delete them', function (string $role, array $allowed): void {
    [$own, $other] = Site::factory()->count(2)->create()->all();
    $person = $this->memberWithRoles([$role => $own]);
    $enquiry = Submission::factory()->site($own)->createOne();
    $elsewhere = Submission::factory()->site($other)->createOne();

    expect($this->abilitiesOn($person, $own, $enquiry, ENQUIRY_ABILITIES))->toBe($allowed)
        ->and($this->abilitiesOn($person, $own, $elsewhere, ENQUIRY_ABILITIES))->toBe([])
        ->and($this->abilitiesOn($person, $other, $elsewhere, ENQUIRY_ABILITIES))->toBe([])
        ->and(Gate::forUser($person)->allows('export', Submission::class))->toBeFalse();
})->with([
    'author' => ['author', []],
    'editor' => ['editor', ['view', 'reply', 'update']],
    'administrator' => ['administrator', ['view', 'reply', 'update']],
]);

it('keeps an Editor of one site who is an Author on another out of the other site\'s enquiries', function (): void {
    [$edits, $writes] = Site::factory()->count(2)->create()->all();
    $person = $this->memberWithRoles(['editor' => $edits, 'author' => $writes]);
    $enquiry = Submission::factory()->site($writes)->createOne();

    expect($this->abilitiesOn($person, $edits, $enquiry, ENQUIRY_ABILITIES))->toBe([])
        ->and($this->abilitiesOn($person, $writes, $enquiry, ENQUIRY_ABILITIES))->toBe([]);
});
