<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Http\Controllers;

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Cms\Support\EntryCover;
use App\Modules\Storefront\Rendering\EntryPreviewPage;
use App\Modules\Storefront\Tracking\Consent\ConsentBanner;
use App\Modules\Tenancy\Context\SiteLocale;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * «Xem trước trên website» of the cookie notice (Cài đặt › Tích hợp): the website's home page in the
 * admin's preview (EntryPreviewPage: never cached or indexed, no referrer, the storefront's CSP, framed
 * by the admin only, forms off, no tag run) with the cookie bar in the words the signed-in member is
 * still editing in that language (ConsentNoticeDraft; the published words without a draft), inert
 * (ConsentBanner::previewNotice): nothing is sent, no cookie written, nothing recorded. It lives under
 * the admin's protected routes (signed in, a member of this site, settings.manage — routes/web.php) and
 * reads only the current site. `?locale=` picks one of the site's languages (the default without it).
 * A language the site lacks, a site with no home page in it, or a home page the member may not preview
 * (EntryPolicy::preview) answers 404.
 */
final readonly class ConsentNoticePreviewController
{
    public function __construct(
        private EntryPreviewPage $pages,
        private SiteLocale $locales,
    ) {}

    public function __invoke(Request $request): Response
    {
        $locale = $request->query('locale', $this->locales->default());
        abort_unless(is_string($locale) && $this->locales->isEnabled($locale), 404);

        // the Home page: the page whose link in this language is the root
        $entry = Entry::query()
            ->where('type', 'page')
            ->whereIn('id', EntryTranslation::query()->select('entry_id')->where('locale', $locale)->whereIn('slug', [PathBuilder::HOME_SLUG, '']))
            ->addSelect([EntryCover::KEY => EntryCover::keySubquery()])
            ->orderBy('id')
            ->first();
        abort_unless($entry !== null && Gate::allows('preview', $entry), 404);
        $translation = $entry->translationFor($locale);
        abort_if($translation === null, 404);

        ConsentBanner::previewNotice($request);

        return $this->pages->respond($request, $entry, $translation, $locale);
    }
}
