<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Http\Controllers;

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Support\EntryViewCounter;
use App\Modules\Cms\Support\HiddenSections;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Storefront\Support\BotAgent;
use App\Modules\Storefront\Support\PageViewCounter;
use App\Modules\Storefront\Support\VisitorLimit;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * One view of a published page or post, sent by the visitor's browser (sf-view.js) once the page
 * has loaded, so a page served from the edge cache counts as well as one drawn here. Feeds the same
 * Valkey buffer the admin's "Lượt xem" comes from (EntryViewCounter → entries:flush-views), and the
 * website's page views per day (PageViewCounter → page-views:flush). Both counters are fail-open.
 *
 * Runs in the host's site context (SetCurrentSite), so the entry is looked up among that site's own
 * rows only. Answers 204 whatever it decides (an unknown or unpublished entry, a crawler), never a
 * cookie or a session; a visitor past the limit (VisitorLimit) gets 429 and is not counted.
 */
final readonly class RecordEntryView
{
    /** Views one visitor may send to one website a minute (VisitorLimit); a person reading pages stays far below it. */
    public const int MAX_ATTEMPTS = 60;

    public function __construct(private EntryViewCounter $views, private PageViewCounter $daily) {}

    /** The current site arrives per call, never through the constructor: it is request-scoped (Octane). */
    public function __invoke(Request $request, CurrentSite $site, string $entry): Response
    {
        if (VisitorLimit::wait($request, 'entry-view:'.$site->id().':', self::MAX_ATTEMPTS) > 0) {
            return response()->noContent(Response::HTTP_TOO_MANY_REQUESTS);
        }

        // Crawlers, link previews and measuring tools: their visits are not views.
        if (BotAgent::is($request->userAgent())) {
            return response()->noContent();
        }

        $row = Entry::query()
            ->select(['id', 'site_id'])
            ->where('ulid', strtoupper($entry))
            ->where('status', 'published')
            // one the website's plan does not show, or of a «Văn bản» section it leaves out, has no page, so no view
            ->tap(static fn (Builder $query) => app(HiddenSections::class)->exceptPosts($query))
            ->whereRaw(...app(LegalDocumentSection::class)->openEntry('entries.id'))
            ->first();

        if ($row !== null) {
            $this->views->record($row->site_id, $row->id);
            $this->daily->record($row->site_id, now()->getTimestamp());
        }

        return response()->noContent();
    }
}
