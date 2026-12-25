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
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * How many pages of its own the current website may hold (`site.pages_max`, PlanWrites).
 *
 * What counts: every entry of type page, whatever its status and its Trash included (as EntryCap),
 * except
 *  - LEGAL_FREE legal texts (page_kind `legal`: a privacy policy, terms of use), which a website must
 *    publish; any member may pick that kind, so the ones past that number count like other pages;
 *  - the Home page (the page at «/» in the website's default language) and the contact page (the page the
 *    website's `catalog` / `contact_page` setting names): every website is born with these two, so a new one
 *    on the smallest plan starts with all its own pages left. There is at most one of each. After a change
 *    of default language the Home page counts until it is published in the new one.
 * A page only labelled «Trang chủ» or «Liên hệ» (page_kind) counts like any other, and so does another page
 * holding «/» in a further language. The setting does not move by itself: once the page it names is deleted
 * for good, a contact page made again counts until `site:link-contact-page` names it.
 *
 * Asked through EntryCap by every writer of a new page, in the transaction that writes it, under
 * EntryCap's own lock, and by the writers that turn a legal text into another kind of page (a new page
 * of its own). A website already past the limit keeps its pages, on the website and editable; it only
 * takes no new one. A legal text going offline may still pass it: staysLegal().
 */
final readonly class PageCap
{
    /** How many legal texts a website may hold beside its number of pages: every policy a shop has to publish, with room. */
    public const int LEGAL_FREE = 10;

    public function __construct(private PlanWrites $plan, private TrialRules $trial, private SiteSettings $settings, private SiteLocale $locales) {}

    /**
     * Why one more page of kind $kind may not be written, or null when it fits. Takes EntryCap's lock on
     * a website with a limit, so call it before any other lock the write takes. A write that already holds
     * rows passes $wait false: it never waits (a writer holding the lock may be waiting for those rows),
     * and is told to try again when another page is being made at that moment. $planned: EntryCap::refusal().
     */
    public function refusal(?PageKind $kind = null, bool $wait = true, int $planned = 0): ?string
    {
        return $this->say($this->fits($kind, $wait, planned: $planned));
    }

    /**
     * The plan's number of pages when the website has reached it, else null: what a screen shows before
     * anyone writes, and whether a legal text still fits beside it. Takes no lock, so no write goes by it.
     *
     * @return array{max: int, legal: bool}|null
     */
    public function reached(): ?array
    {
        $max = $this->plan->pagesMax();
        if ($max === null) {
            return null;
        }
        ['legal' => $legal, 'other' => $other] = $this->counts($max, null);

        return max(0, $legal - self::LEGAL_FREE) + $other < $max ? null : ['max' => $max, 'legal' => $legal < self::LEGAL_FREE];
    }

    /** How many more plain pages fit in the plan's number of pages; null when it has none. Takes no lock, so no write goes by it. */
    public function left(): ?int
    {
        $max = $this->plan->pagesMax();
        if ($max === null) {
            return null;
        }
        ['legal' => $legal, 'other' => $other] = $this->counts($max, null);

        return max(0, $max - max(0, $legal - self::LEGAL_FREE) - $other);
    }

    /** What a member reads for fits()'s answer; null when it fits. */
    private function say(?bool $fits): ?string
    {
        return match ($fits) {
            true => null,
            false => Cast::string(__('entries.err_pages_full', ['max' => $this->plan->pagesMax(), 'legal' => self::LEGAL_FREE])),
            null => Cast::string(__('entries.err_pages_busy')),
        };
    }

    /** Why $entry may not become a page of kind $to: refusal() when it is a legal text now and would no longer be one. */
    public function refusalOfKind(Entry $entry, ?PageKind $to): ?string
    {
        return self::leavesLegal($entry, $to) ? $this->say($this->fits($to, wait: false, leaves: $entry)) : null;
    }

    /**
     * refusalOfKind() for a write that goes on whatever the answer (content leaving the website takes its
     * held change with it): whether $entry must stay the legal text it is. Only when the plan's number is
     * reached. While another page is being made the number cannot be read, and the picked kind is kept rather
     * than lost; if the last place is taken at that moment, the website holds a page more than its number for
     * each text that left so, and keeps it like any page it already has.
     */
    public function staysLegal(Entry $entry, ?PageKind $to): bool
    {
        return self::leavesLegal($entry, $to) && $this->fits($to, wait: false, leaves: $entry) === false;
    }

    private static function leavesLegal(Entry $entry, ?PageKind $to): bool
    {
        return $entry->type === 'page' && $entry->page_kind === PageKind::Legal && $to !== PageKind::Legal;
    }

    /**
     * Whether one more page of kind $kind fits; null when that cannot be told now ($wait false, another page
     * being made). $leaves: the legal text the website already holds that would be this page. $planned: pages
     * of no kind counted beside the stored ones.
     */
    private function fits(?PageKind $kind, bool $wait, ?Entry $leaves = null, int $planned = 0): ?bool
    {
        $max = $this->plan->pagesMax();
        if ($max === null) {
            return true;
        }
        if (! $this->trial->lock(TrialRules::ENTRIES, $wait)) {
            return null;
        }
        ['legal' => $legal, 'other' => $other, 'beside' => $beside] = $this->counts($max, $leaves);
        // a legal text beside the number takes no place, one that counts already keeps the place it has, and
        // the Home page or the contact page never took one, whatever its label
        if ($kind === PageKind::Legal ? $legal < self::LEGAL_FREE : $leaves !== null && ($beside || $legal > self::LEGAL_FREE)) {
            return true;
        }

        return $planned + max(0, $legal - self::LEGAL_FREE) + $other < $max;
    }

    /**
     * The website's legal texts and its other pages, without the Home page and the contact page, and whether
     * $leaves is one of those two: one statement. Neither is counted further than the answer needs: one legal
     * text past LEGAL_FREE even when the number is 0, so a text that counts is seen to.
     *
     * @return array{legal: int, other: int, beside: bool}
     */
    private function counts(int $max, ?Entry $leaves): array
    {
        // the setting Catalog's ContactPageSetting names (this module does not know that one)
        $contact = Cast::string($this->settings->value('catalog', 'contact_page')['entry'] ?? '');
        $home = SiteRoute::query()->select('entry_id')->where('locale', $this->locales->default())->where('path', '/')->whereNotNull('entry_id');
        $held = static fn (Closure $kind, int $cap): Builder => Entry::withTrashed()->select('id')->where('type', 'page')
            ->where($kind)->whereNotIn('id', $home->clone())->where('ulid', '<>', $contact)->limit($cap);
        $row = DB::query()
            ->selectSub(DB::query()->selectRaw('count(*)')->fromSub($held(static fn (Builder $page): Builder => $page->where('page_kind', PageKind::Legal->value), self::LEGAL_FREE + max(1, $max)), 'legal'), 'legal')
            ->selectSub(DB::query()->selectRaw('count(*)')->fromSub($held(static fn (Builder $page): Builder => $page->whereNull('page_kind')->orWhere('page_kind', '<>', PageKind::Legal->value), $max), 'other'), 'other')
            ->selectSub($home->clone()->toBase()->select(DB::raw('count(*)'))->where('entry_id', $leaves->id ?? 0), 'home')
            ->first();

        return [
            'legal' => Cast::int($row->legal ?? 0),
            'other' => Cast::int($row->other ?? 0),
            'beside' => $leaves !== null && ($leaves->ulid === $contact || Cast::int($row->home ?? 0) > 0),
        ];
    }
}
