@component('capell-form-builder::mail.site-layout', ['siteName' => $siteName, 'siteUrl' => $siteUrl, 'siteLogo' => $siteLogo])
# {{ __('capell-form-builder::message.notification_heading') }}

{{ new \Illuminate\Support\HtmlString(__('capell-form-builder::message.notification_intro', ['form' => $formName])) }}

@foreach ($entries as $entry)
<strong>{{ $entry['label'] }}:</strong> {{ $entry['value'] }}

@endforeach
@component('mail::button', ['url' => $url])
{{ __('capell-form-builder::message.notification_open') }}
@endcomponent
@endcomponent
