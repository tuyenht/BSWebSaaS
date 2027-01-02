<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Support\Builder\BuilderFrameError;
use App\Modules\Admin\Support\Settings\SiteChromeAccess;
use App\Modules\Shared\Support\BuilderPreview;
use App\Modules\Shared\Support\Cast;
use App\Modules\Storefront\Rendering\ChromePreviewPage;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Theme\Chrome\Rows\ChromeDraft;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The preview frame of «Đầu trang & chân trang» (admin.settings.chrome.preview): the website's header and
 * footer drawn from the UNSAVED draft the screen posts as a form into a frame. Writes nothing.
 *
 * In order: who may open the screen (SiteChromeAccess) and no one else → 403; a request over
 * MAX_REQUEST_BYTES or a draft over ChromeDraft::MAX_BYTES → 413 before anything is decoded; a nonce that is not
 * 32 lower-case hex digits, a language the website does not have on, or a draft that is none → 422. What is unknown or misplaced
 * inside a draft is left out, as the website's own pages would, and what it points at is looked up on this website alone
 * (global scope + RLS), so the id of another website's block, form, picture or page prints nothing.
 * Every refusal is the page builder frame's small page (BuilderFrameError), those of the middleware too
 * (AdminErrorPages). At most PER_MINUTE a minute per member, a support session counted apart from its
 * member (LIMITER, AdminServiceProvider).
 */
final readonly class ChromePreviewController
{
    public const string ROUTE = 'admin.settings.chrome.preview';

    public const string LIMITER = 'chrome-preview';

    public const int PER_MINUTE = 40;

    /** The largest request accepted (bytes): a draft of the largest size sent as multipart/form-data fits under it. */
    public const int MAX_REQUEST_BYTES = ChromeDraft::MAX_BYTES + 16_384;

    public function __construct(
        private SiteChromeAccess $access,
        private SiteLocale $locales,
        private ChromePreviewPage $pages,
    ) {}

    public function __invoke(Request $request): Response
    {
        if (! $this->access->allowed()) {
            return BuilderFrameError::response(403, $request);
        }

        $raw = $request->input('draft');
        if (Cast::int($request->headers->get('Content-Length')) > self::MAX_REQUEST_BYTES || (is_string($raw) && strlen($raw) > ChromeDraft::MAX_BYTES)) {
            return BuilderFrameError::response(413, $request);
        }
        $nonce = BuilderPreview::nonceOf($request->input('nonce'));
        $locale = $request->input('locale', $this->locales->default());
        $draft = $nonce !== null && is_string($raw) ? ChromeDraft::fromJson($raw, $this->locales->default()) : null;
        if ($nonce === null || $draft === null || ! is_string($locale) || ! $this->locales->isEnabled($locale)) {
            return BuilderFrameError::response(422, $request);
        }

        return $this->pages->respond($request, $draft, $locale, $request->boolean('cover'), $nonce);
    }

    /** Whether $request is one for this route, matched by its address (a refusal may come before routing: a body over PHP's limit). */
    public static function handles(Request $request): bool
    {
        return $request->isMethod('POST') && $request->is(Cast::string(config('admin.prefix', 'admin')).'/settings/header-footer/preview');
    }
}
