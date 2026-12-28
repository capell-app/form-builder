<?php

declare(strict_types=1);

namespace Capell\FormBuilder\Support;

use Capell\Admin\Support\PageUrlPresenter;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\FormBuilder\Models\Form;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;

/**
 * The pages the signed-in person may put a form on. Placing a form writes the page's layout where visitors see it, so
 * the rules are those of the Layout Builder: the right to change the page's layout, and no change that would have to
 * wait for somebody else's approval.
 */
final class PagesForForm
{
    private const int ROWS_READ = 200;

    /** @return array<int, string> */
    public static function options(Form $form, string $search = ''): array
    {
        $options = [];

        $pages = Page::query()
            ->where('site_id', $form->site_id)
            ->whereNotNull('layout_id')
            ->when($search !== '', static fn ($query) => $query->whereLike('name', '%' . $search . '%'))
            ->with(['layout', 'blueprint', 'site', 'pageUrl'])
            ->orderBy('name')
            ->orderBy('id')
            ->limit(self::ROWS_READ)
            ->get();

        foreach ($pages as $page) {
            if (self::canTakeForm($page)) {
                $options[$page->id] = self::label($page);
            }
        }

        return $options;
    }

    public static function find(Form $form, int $pageId): ?Page
    {
        $page = Page::query()->where('site_id', $form->site_id)->find($pageId);

        return $page instanceof Page && self::canTakeForm($page) ? $page : null;
    }

    public static function label(Page $page): string
    {
        $address = PageUrlPresenter::fullUrl($page->pageUrl);
        $path = is_string($address) ? parse_url($address, PHP_URL_PATH) : null;

        // Two pages may share a name, so the address tells them apart.
        return $address === null ? $page->name : $page->name . ' (' . (is_string($path) ? $path : '/') . ')';
    }

    private static function canTakeForm(Page $page): bool
    {
        $actor = Filament::auth()->user();
        $layout = $page->layout;

        if (! $actor instanceof Authenticatable || ! $layout instanceof Layout || PageReviewGuard::isStagedCopy($page)) {
            return false;
        }

        $gate = Gate::forUser($actor);

        return data_get($layout->admin, 'disable_layout_builder') !== true
            && $gate->allows('editLayout', $page)
            && $gate->allows('editLayout', $layout)
            && ! PageReviewGuard::requiresReview($actor, $page, includingStagedCopies: true)
            // A layout that other pages use is copied first, and a copy is a new layout.
            && ($gate->allows('create', Layout::class) || ! self::isShared($layout, $page));
    }

    private static function isShared(Layout $layout, Page $page): bool
    {
        return $layout->default || Page::query()
            ->where('layout_id', $layout->getKey())
            ->whereKeyNot($page->getKey())
            ->exists();
    }
}
