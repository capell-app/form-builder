<?php

declare(strict_types=1);

namespace Capell\FormBuilder\Tests\Fixtures;

use Capell\FormBuilder\Contracts\FormPaymentCheckoutRail;
use Capell\FormBuilder\Models\Submission;
use Override;

final class FixtureFormCheckoutRail implements FormPaymentCheckoutRail
{
    public bool $enabled = false;

    public int $selectionCalls = 0;

    public int $checkoutCalls = 0;

    public mixed $lastSubmission = null;

    public string $url = 'https://checkout.example.test/session';

    public function __construct(private readonly string $rail) {}

    #[Override]
    public function key(): string
    {
        return $this->rail;
    }

    #[Override]
    public function selects(Submission $submission): bool
    {
        expect($submission->exists)->toBeFalse();
        $this->selectionCalls++;

        return $this->enabled;
    }

    #[Override]
    public function checkoutUrl(Submission $submission): ?string
    {
        expect($submission->exists)->toBeTrue();
        $this->checkoutCalls++;
        $this->lastSubmission = $submission->getKey();

        return $this->enabled ? $this->url : null;
    }
}
