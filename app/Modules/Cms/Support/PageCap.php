<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Enums\PageKind;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\SiteSettings;
use App\Modules\Tenancy\Entitlement\PlanWrites;
use App\Modules\Tenancy\Entitlement\TrialRules;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * How many pages of its own the current website may hold (`site.pages_max`, PlanWrites).
 *
 * What counts: every entry of type page, whatever its status and its Trash included (as EntryCap),
 * except
 *  - a legal text (page_kind `legal`: a privacy policy, terms of use), which a website must publish;
 *  - the Home page (the page at «/» in the website's default language) and the contact page (the page the
 *    website's `catalog` / `contact_page` setting names): every website is born with these two, so a new one
 *    on the smallest plan starts with all its own pages left. There is at most one of each.
 * A page only labelled «Trang chủ» or «Liên hệ» (page_kind) counts like any other, and so does another page
 * holding «/» in a further language. The setting does not move by itself: once the page it names is deleted
 * for good, a contact page made again counts until `site:link-contact-page` names it.
 *
 * Asked through EntryCap by every writer of a new page, in the transaction that writes it, under
 * EntryCap's own lock, and by the writers that turn a legal text into another kind of page (a new page
 * of its own). A website already past the limit keeps its pages, on the website and editable; it only
 * takes no new one. One write may go one page past it: staysLegal().
 */
final readonly class PageCap
{
    public function __construct(private PlanWrites $plan, private TrialRules $trial, private SiteSettings $settings, private SiteLocale $locales) {}

    /**
     * Why one more page of kind $kind may not be written, or null when it fits. Takes EntryCap's lock on
     * a website with a limit, so call it before any other lock the write takes. A write that already holds
     * rows passes $wait false: it never waits (a writer holding the lock may be waiting for those rows),
     * and is told to try again when another page is being made at that moment.
     */
    public function refusal(?PageKind $kind = null, bool $wait = true): ?string
    {
        return match ($this->fits($kind, $wait)) {
            true => null,
            false => Cast::string(__('entries.err_pages_full', ['max' => $this->plan->pagesMax()])),
            null => Cast::string(__('entries.err_pages_busy')),
        };
    }

    /** Why $entry may not become a page of kind $to: refusal() when it is a legal text now and would no longer be one. */
    public function refusalOfKind(Entry $entry, ?PageKind $to): ?string
    {
        return self::leavesLegal($entry, $to) ? $this->refusal($to, wait: false) : null;
    }

    /**
     * refusalOfKind() for a write that goes on whatever the answer (content leaving the website takes its
     * held change with it): whether $entry must stay the legal text it is. Only when the plan's number is
     * reached. While another page is being made the number cannot be read, and the picked kind is kept rather
     * than lost; if that page takes the last place, the website holds one page more than its number, and
     * keeps it like any page it already has.
     */
    public function staysLegal(Entry $entry, ?PageKind $to): bool
    {
        return self::leavesLegal($entry, $to) && $this->fits($to, wait: false) === false;
    }

    private static function leavesLegal(Entry $entry, ?PageKind $to): bool
    {
        return $entry->type === 'page' && $entry->page_kind === PageKind::Legal && $to !== PageKind::Legal;
    }

    /** Whether one more page of kind $kind fits; null when that cannot be told now ($wait false, another page being made). */
    private function fits(?PageKind $kind, bool $wait): ?bool
    {
        $max = $kind === PageKind::Legal ? null : $this->plan->pagesMax();
        if ($max === null) {
            return true;
        }

        return $this->trial->lock(TrialRules::ENTRIES, $wait) ? $this->held($max) < $max : null;
    }

    /** The website's pages that count, never counted past $cap. */
    private function held(int $cap): int
    {
        // the setting Catalog's ContactPageSetting names (this module does not know that one)
        $contact = $this->settings->value('catalog', 'contact_page');
        $own = Entry::withTrashed()->select('id')->where('type', 'page')
            ->where(static fn (Builder $page): Builder => $page->whereNull('page_kind')->orWhere('page_kind', '<>', PageKind::Legal->value))
            ->whereNotIn('id', SiteRoute::query()->select('entry_id')->where('locale', $this->locales->default())->where('path', '/')->whereNotNull('entry_id'))
            ->where('ulid', '<>', Cast::string($contact['entry'] ?? ''))
            ->limit($cap);

        return DB::query()->fromSub($own, 'held')->count();
    }
}
