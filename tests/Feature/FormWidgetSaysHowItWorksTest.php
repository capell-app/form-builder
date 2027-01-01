<?php

declare(strict_types=1);

use Capell\FormBuilder\Bridges\LayoutBuilder\FormBuilderLayoutBuilderBridge;
use Capell\FormBuilder\Enums\LivewireComponentEnum;
use Capell\LayoutBuilder\Enums\WidgetSourceEnum;
use Capell\LayoutBuilder\Support\Widgets\WidgetPickerCopyRegistry;

it('says that somebody chooses the form', function (): void {
    // Bug caught: the widget is added and nothing says that a form has to be chosen.
    // The bridge runs only on a site that has the Layout Builder.
    FormBuilderLayoutBuilderBridge::register(app());
    $copy = resolve(WidgetPickerCopyRegistry::class);

    expect($copy->forComponent(LivewireComponentEnum::LayoutWidget->value)['source'] ?? null)->toBe(WidgetSourceEnum::Chosen);
});
