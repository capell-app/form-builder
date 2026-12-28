@if ($siteName === null)
<x-mail::message>
{{ $slot }}
</x-mail::message>
@else
@php
    // The layout and its header read the name and the logo of the default site from the configuration. A logo of false
    // makes the header show the name. Both are put back also when a mail fails, or the next one of the same queue worker
    // would speak for this site.
    $installation = ['app.name' => config('app.name'), 'mail.markdown.logo' => config('mail.markdown.logo')];
    config(['app.name' => $siteName, 'mail.markdown.logo' => $siteLogo ?? false]);
    try {
@endphp
<x-mail::layout>
<x-slot:header>
<x-mail::header :url="$siteUrl">
{{ $siteName }}
</x-mail::header>
</x-slot:header>

{{ $slot }}

<x-slot:footer>
<x-mail::footer>
{{ $siteName }}
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
@php
    } finally {
        config($installation);
    }
@endphp
@endif
