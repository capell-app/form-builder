<?php

declare(strict_types=1);

namespace Capell\FormBuilder\Support\Mail;

use Capell\Core\Contracts\Media\MediaContract;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Site;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Support\Facades\Schema;

/**
 * What makes a mail speak for the site its form is on. The framework's own layout names the installation, which is right
 * for its default site only.
 */
final class SiteMail
{
    /** The sender with the name of the site, or null for the installation's own sender. */
    public static function from(?Site $site): ?Address
    {
        $address = config('mail.from.address');

        return $site instanceof Site && ! $site->default && is_string($address) && $address !== '' ? new Address($address, $site->name) : null;
    }

    /** The language of the site, or null for the installation's own. A queue worker knows no other. */
    public static function locale(?Site $site): ?string
    {
        $language = $site?->language;

        if (! $language instanceof Language) {
            return null;
        }

        return filled($language->locale) ? (string) $language->locale : (string) $language->code;
    }

    /** @return array{siteName: string|null, siteUrl: mixed, siteLogo: string|null} for the view `mail.site-layout` */
    public static function layout(?Site $site): array
    {
        if (! $site instanceof Site || $site->default) {
            return ['siteName' => null, 'siteUrl' => null, 'siteLogo' => null];
        }

        return ['siteName' => $site->name, 'siteUrl' => $site->defaultDomain->full_url ?? config('app.url'), 'siteLogo' => self::logoUrl($site)];
    }

    /** As in Core's mail header: a site can keep its logo out of mails, and without a media table there is none. */
    private static function logoUrl(Site $site): ?string
    {
        if (! (bool) data_get($site->meta ?? [], 'mail.use_site_logo', true) || ! Schema::hasTable((new Media)->getTable())) {
            return null;
        }

        $logo = $site->logo;

        return $logo instanceof MediaContract ? $logo->getFullUrl() : null;
    }
}
