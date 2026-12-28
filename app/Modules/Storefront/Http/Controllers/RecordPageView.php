<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Http\Controllers;

use App\Modules\Storefront\Support\BotAgent;
use App\Modules\Storefront\Support\PageViewCounter;
use App\Modules\Storefront\Support\PostOrigin;
use App\Modules\Storefront\Support\VisitorLimit;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * One view of a public page that is not a page or post of its own (a category, a post or product
 * list, a tag, a product), sent by the visitor's browser (sf-view.js) once the page has loaded. Adds
 * one to the website's page views per day (PageViewCounter → page-views:flush, fail-open) and to
 * nothing else; a page or post has an address of its own (RecordEntryView).
 *
 * The website is the host's (SetCurrentSite). Nothing of the request's body or query is read or
 * stored, so which page was seen is not known. Answers as RecordEntryView does: 204 whatever it
 * decides (a crawler, a post another website sent), 429 for a visitor past the limit the two addresses
 * share, never a cookie or a session. Maintenance is not asked about here either: its page names no
 * address, and a page opened just before it began still counts.
 */
final readonly class RecordPageView
{
    /** Where the browser sends the view; the page names it in <meta name="sf-view">. */
    public const string PATH = '/_view';

    public function __construct(private PageViewCounter $daily, private PostOrigin $origin) {}

    /** The current site arrives per call, never through the constructor: it is request-scoped (Octane). */
    public function __invoke(Request $request, CurrentSite $site): Response
    {
        if (VisitorLimit::wait($request, RecordEntryView::LIMIT_KEY.$site->id().':', RecordEntryView::MAX_ATTEMPTS) > 0) {
            return response()->noContent(Response::HTTP_TOO_MANY_REQUESTS);
        }

        if (! BotAgent::is($request->userAgent()) && ! $this->origin->isAnotherWebsite($request, $site->id())) {
            $this->daily->record($site->id(), now()->getTimestamp());
        }

        return response()->noContent();
    }
}
