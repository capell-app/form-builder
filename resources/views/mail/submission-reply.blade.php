@component('capell-form-builder::mail.site-layout', ['siteName' => $siteName, 'siteUrl' => $siteUrl, 'siteLogo' => $siteLogo])
    {!! nl2br(e($messageBody)) !!}
@endcomponent
