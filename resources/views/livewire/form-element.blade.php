@php
    $awaitingForm = $formReference === '' && $formHandle !== '' && ! $loadAttempted;
@endphp

<div
    @class(['capell-form-element', 'mx-auto px-[6%] xl:container py-8' => $standsAlone])
    @if ($awaitingForm) wire:init="loadForm" @endif
    @if ($awaitingForm && $hideWhenUnavailable) wire:loading.attr="aria-busy" @endif
>
    @if ($awaitingForm)
        <noscript>
            <p>{{ __('capell-form-builder::widget.requires_javascript') }}</p>
        </noscript>
    @endif

    @if ($formReference !== '')
        @livewire('public-form-fields', ['formReference' => $formReference, 'instanceId' => $instanceId, 'withoutName' => $withoutName, 'withoutDescription' => $withoutDescription], key('public-form-' . $instanceId))
    @elseif (! $hideWhenUnavailable)
        {{-- Until the form was asked for, nobody knows that it is missing: do not say so. The link stays. --}}
        <div
            class="capell-form-element__fallback"
            @if (! $awaitingForm) role="status" @endif
        >
            @if ($fallbackMessage !== '' || ! $awaitingForm)
                <p>
                    {{ $fallbackMessage !== '' ? $fallbackMessage : __('capell-form-builder::message.form_unavailable') }}
                </p>
            @endif

            @if ($fallbackUrl !== null)
                <a href="{{ $fallbackUrl }}">
                    {{ $fallbackLabel !== '' ? $fallbackLabel : __('capell-form-builder::message.contact_instead') }}
                </a>
            @endif
        </div>
    @endif
</div>
