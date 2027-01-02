<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Rendering;

use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PreviewMode;
use App\Modules\Storefront\Support\PageChrome;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Theme\Chrome\Rows\ChromeDraft;
use App\Modules\Theme\Rendering\PageRenderer;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The website's header and footer as a draft has them, drawn by the printers of every public page with the
 * website's own colours, logo, menus and blocks. The caller has checked who may see it. In preview mode
 * (PreviewMode: forms switched off, no view counted) and with the headers of every preview
 * (EntryPreviewPage::headers). Nothing is written: the draft is given to PageChrome, never to the settings.
 */
final readonly class ChromePreviewPage
{
    /** The picture a page opens with, for a header row that lies over it: a plain shade, no file of anybody's. */
    private const string COVER = '<section class="sf-ch-cover"><img src="data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 width=%271600%27 height=%27480%27%3E%3Crect width=%27100%25%27 height=%27100%25%27 fill=%27%236b7590%27/%3E%3C/svg%3E" alt="" width="1600" height="480" style="display:block;width:100%;height:320px;object-fit:cover"></section>';

    public function __construct(
        private PageRenderer $renderer,
        private PathBuilder $paths,
        private PageChrome $pageChrome,
        private SiteLocale $locales,
    ) {}

    /** @param  string  $nonce  already checked: it is printed */
    public function respond(Request $request, ChromeDraft $draft, string $locale, bool $cover, string $nonce): Response
    {
        app()->setLocale($locale);
        PreviewMode::enable($request);

        $chrome = $this->pageChrome->for($locale, $this->locales->default(), $this->paths->publicUrl('/', $locale), [], draft: $draft);
        $html = $this->renderer->renderChromePreview(Cast::string(Cast::arr($chrome['brand'] ?? null)['name'] ?? null), [
            ...$chrome,
            ...($cover ? ['leadBlock' => 'hero', 'firstBlock' => self::COVER] : []),
            'robots' => 'noindex',
            'preview' => true,
            'chromeNonce' => $nonce,
        ]);

        return response($html)->withHeaders(EntryPreviewPage::headers());
    }
}
