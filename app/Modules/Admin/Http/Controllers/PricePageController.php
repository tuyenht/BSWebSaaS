<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Errors\SupportChannels;
use App\Modules\Admin\Support\PricePage;
use App\Modules\Admin\Support\PricePageContent;
use App\Modules\Admin\Theme\AdminBrandColor;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\PublicPriceList;
use App\Modules\Shared\Support\ReleaseStamp;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Foundation\Vite as ViteAssets;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Vite;

/**
 * The public price page on the platform's host: no website, no session, no cookie, the same page for
 * everyone. Switched off, or with no plan to show, both addresses answer 404 with «being updated».
 *
 * The whole page is kept per language under what the catalog said when it was read (PublicPriceList::
 * fingerprint()), every setting printed on it and the release that drew it (ReleaseStamp), so any catalog
 * write, changed setting or new sentence leads to a new page at once; one visitor draws it, the others who
 * come meanwhile wait for theirs. It is kept an hour at most, and never past the start of a price or
 * discount already scheduled: that one shows on time with no job to clear anything.
 */
final class PricePageController
{
    /** The longest a page is kept, in seconds. */
    public const int MAX_AGE = 3600;

    /** How many times the page is drawn again when a catalog write lands while it is drawn. */
    private const int ATTEMPTS = 3;

    /** The longest one visitor's drawing holds the others back, in seconds. */
    private const int DRAW_SECONDS = 15;

    /** The longest a visitor waits for another's drawing, in seconds, before drawing the page too. */
    private const int WAIT_SECONDS = 3;

    public function show(Request $request): Response
    {
        $locale = array_search($request->route()?->getName(), PricePage::ROUTES, true) ?: 'vi';
        app()->setLocale($locale);

        $html = PricePage::enabled() ? $this->page($locale) : '';
        if ($html === '') {
            return response(view('admin::price-page-off', ['brand' => PricePage::brand(), 'brandTokens' => $this->tokens(), 'locale' => $locale,
                'assets' => $this->assets(['resources/css/price-page.css'])])->render(), 404)
                ->header('X-Robots-Tag', 'noindex');
        }

        $response = response($html)->setEtag(hash('xxh128', $html));
        $response->isNotModified($request);

        return $response;
    }

    /** The page in $locale, from the cache when it is there; an empty text when there is no plan to show. */
    private function page(string $locale): string
    {
        $key = $this->key($locale, PublicPriceList::fingerprint());
        $kept = Cache::get($key);
        if (is_string($kept)) {
            return $kept;
        }

        $drawing = Cache::lock(self::drawingKey($locale), self::DRAW_SECONDS);
        try {
            $drawing->block(self::WAIT_SECONDS);
        } catch (LockTimeoutException) {
            return $this->draw($locale, $key);
        }

        try {
            $kept = Cache::get($key); // the visitor waited for may have kept it

            return is_string($kept) ? $kept : $this->draw($locale, $key);
        } finally {
            $drawing->release();
        }
    }

    /** The lock held while the page in $locale is drawn. */
    public static function drawingKey(string $locale): string
    {
        return "price-page-drawing:{$locale}";
    }

    /** Draws the page in $locale and keeps it, under $key or the key of a catalog write that landed meanwhile. */
    private function draw(string $locale, string $key): string
    {
        $html = '';
        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            $started = hrtime(true);
            $list = PublicPriceList::at(Catalog::now(), $locale);
            $html = $list->plans === [] ? '' : view('admin::price-page', [
                ...(new PricePageContent($list))->toArray(),
                'brand' => PricePage::brand(), 'brandTokens' => $this->tokens(), 'locale' => $locale,
                'assets' => $this->assets(['resources/css/price-page.css', 'resources/js/price-page.js']),
            ])->render();

            // a write that landed while the page was drawn may be on half of it: draw it again
            $now = $this->key($locale, PublicPriceList::fingerprint());
            if ($now === $key) {
                $seconds = self::secondsToKeep($list->at, $list->changesAt, (hrtime(true) - $started) / 1e9);
                if ($seconds > 0) {
                    Cache::put($key, $html, $seconds);
                }

                break;
            }
            $key = $now;
        }

        return $html;
    }

    /** Whole seconds a page read at $at may be kept, $spent of them already gone; 0 = not at all. */
    public static function secondsToKeep(CarbonImmutable $at, ?CarbonImmutable $changesAt, float $spent = 0.0): int
    {
        if ($changesAt === null) {
            return self::MAX_AGE;
        }

        return max(0, min(self::MAX_AGE, (int) floor($at->diffInMicroseconds($changesAt) / 1e6 - $spent)));
    }

    private function key(string $locale, string $fingerprint): string
    {
        return "price-page:{$locale}:".hash('sha256', json_encode([
            $fingerprint, PricePage::urls(), PricePage::brand(), PricePage::signupUrl(), SupportChannels::all(),
            config('trial'), Vite::manifestHash(), ReleaseStamp::current(),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * The page's stylesheet and script by path alone: written from the request, their address would carry
     * the scheme and port of whoever asked first into the page everyone is given. A copy of the asset
     * helper, so every other page of this worker keeps its own way.
     *
     * @param  list<string>  $entries
     */
    private function assets(array $entries): Htmlable
    {
        $vite = clone app(ViteAssets::class);
        $vite->createAssetPathsUsing(static fn (string $path): string => is_string(config('app.asset_url')) ? asset($path) : '/'.$path);

        return $vite($entries);
    }

    /** @return array<string, string> */
    private function tokens(): array
    {
        return AdminBrandColor::cssVariables(PricePage::brand()['color']);
    }
}
