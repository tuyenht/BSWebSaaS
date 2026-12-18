<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire;

use App\Modules\Admin\Http\Controllers\QuickSearchController;
use App\Modules\Admin\Navigation\AdminNav;
use App\Modules\Admin\Support\Search\AdminSearch;
use App\Modules\Admin\Support\Search\MemberSource;
use App\Modules\Admin\Support\Search\ProductSource;
use App\Modules\Admin\Support\Search\ScreenSource;
use App\Modules\Admin\Support\Search\SearchGroup;
use App\Modules\Admin\Support\Search\SearchHighlight;
use App\Modules\Admin\Support\Search\SearchHit;
use App\Modules\Admin\Support\Search\SearchQuery;
use App\Modules\Admin\Support\Search\SettingsSource;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Models\ContentSection;
use Closure;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Number;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * «Kết quả tìm kiếm» — the website admin's full search results (design board c-ket-qua-tim-kiem), the
 * page the top bar's «Kết quả nhanh» opens with Enter or «Nhấn Enter để xem tất cả kết quả».
 *
 *  - What is found is AdminSearch's, the same search as the drop-down's, so the page shows nothing the
 *    drop-down would not: each group only when the member holds its right and the site its module.
 *  - `?q=` the words, `?type=` one group («Loại»), `?lang=` one language («Ngôn ngữ», on a site with two
 *    or more; content and products only). The words are typed in the page's own field.
 *  - Each group shows its first rows and its count (stopping at AdminSearch::CAP: «100+»); «Xem thêm»
 *    adds the next rows after the last one shown (a keyset cursor, never an OFFSET). Choosing one group
 *    adds its next rows at once, as the board shows a group alone in full.
 *  - The rows found are kept with the page (locked) and drawn again from there: «Xem thêm» reads only
 *    the next rows, a filter of the groups reads nothing. New words or a language search again.
 *  - Every action that reads the search (typing, a language, «Xem thêm», a group chosen) costs one hit of
 *    the member's per-minute allowance (a request with several calls pays for each); it is the drop-down's own (QuickSearchController::LIMITER, the same
 *    counter), so the page and the drop-down share one limit of PER_MINUTE a minute per member, over every website.
 *    Past it nothing is searched: the board's «Tìm hơi nhanh — đợi một chút» shows the real limit and the
 *    seconds the limiter still asks for (counting down; at 0 the page searches again), the words stay in the
 *    field and the filters, the total line and the rows are hidden (the rows are dropped with their cursors).
 */
#[Layout('admin::layouts.app')]
final class SearchResults extends Component
{
    /** Searches a member may run a minute, over every website: typing, «Xem thêm», a language (as the drop-down's). */
    public const int PER_MINUTE = QuickSearchController::PER_MINUTE;

    /**
     * A group key as AdminSearch names them: the screens, a content section (its key is free text, so any
     * printable characters), the products, members, settings. Only ever compared with the groups found and
     * written escaped (@js, e()); the id of its section in the page is a hash.
     */
    private const string GROUP_KEY = '/^(screens|products|members|settings|type:[^\p{C}]{1,100})$/u';

    #[Url(as: 'q', except: '')]
    public string $q = '';

    /** The last search asked for was refused by the per-minute limit: the page shows «Tìm hơi nhanh». */
    #[Locked]
    public bool $limited = false;

    /**
     * The first row a «Xem thêm» added, when that was the group's last page: [group key, index] (it takes the focus).
     *
     * @var array{0: string, 1: int}|null
     */
    private ?array $added = null;

    /** The group chosen in «Loại» ('' = «Tất cả»). */
    #[Url(as: 'type', except: '')]
    #[Locked]
    public string $type = '';

    /** The language chosen in «Ngôn ngữ» ('' = «Mọi ngôn ngữ»). */
    #[Url(as: 'lang', except: '')]
    #[Locked]
    public string $lang = '';

    /**
     * The groups found for $q and $lang, with the rows read so far.
     *
     * @var list<array{key: string, label: string, icon: string, row: string, count: int, plus: bool, next: string|null, content: bool, hits: list<array{title: string, url: string, meta: string, status: string|null}>}>
     */
    #[Locked]
    public array $groups = [];

    public function mount(): void
    {
        $this->member();
        // what the address brings is judged as the field would take it: cut to its length, an unknown group or language left out
        $this->q = mb_substr($this->q, 0, SearchQuery::MAX_LENGTH);
        if (preg_match(self::GROUP_KEY, $this->type) !== 1) {
            $this->type = '';
        }
        if (! in_array($this->lang, $this->languages(), true)) {
            $this->lang = '';
        }
        $this->search();
    }

    /** New words in the field: search again (the group and the language stay chosen). */
    public function updatedQ(): void
    {
        $this->member();
        // cut as the address is in mount(): the rows shown always belong to the words in the field
        $this->q = mb_substr($this->q, 0, SearchQuery::MAX_LENGTH);
        $this->search();
    }

    /** A «Loại» chip: one group alone ('' = every group). Its next rows are added at once. */
    public function pickType(string $key): void
    {
        $user = $this->member();
        if ($key !== '') {
            $this->validKey($key);
        }
        $this->type = $this->find($key) === null ? '' : $key;
        $this->unfold($user);
    }

    /** A «Ngôn ngữ» chip: content and products in that language only ('' = every language); searches again. */
    public function pickLang(string $code): void
    {
        $this->member();
        Validator::make(['code' => $code], ['code' => ['present', 'string', Rule::in(['', ...$this->languages()])]])->validate();
        if ($code === $this->lang) {
            return;
        }
        $this->lang = $code;
        $this->search();
    }

    /** The countdown of «Tìm hơi nhanh» reached 0: search the words again. */
    public function searchAgain(): void
    {
        $this->member();
        $this->search();
    }

    /** «Bỏ lọc»: every group and every language again. */
    public function clearFilters(): void
    {
        $this->member();
        $this->type = '';
        if ($this->lang !== '') {
            $this->lang = '';
            $this->search();
        }
    }

    /** «Xem thêm» under a group: its next rows after the last one shown. */
    public function showMore(string $key): void
    {
        $user = $this->member();
        $this->validKey($key);
        $at = $this->find($key);
        if ($at === null || $this->groups[$at]['next'] === null) {
            return;
        }
        $before = $this->shownAt($at);
        $this->more($user, $at);
        if (isset($this->groups[$at]) && ! $this->hasMore($at) && $this->shownAt($at) > $before) {
            // the button that was pressed goes away: the focus moves to the first row added
            $this->added = [$key, $before];
            $this->dispatch('ks-focus-new');
        }
    }

    public function render(): View
    {
        $words = trim(SearchQuery::squeeze($this->q));
        $searched = SearchQuery::from($this->q)->searchable();
        $limited = $searched && $this->limited;
        $shown = $this->type === '' ? $this->groups : array_values(array_filter($this->groups, fn (array $g): bool => $g['key'] === $this->type));
        $total = (int) array_sum(array_column($this->groups, 'count'));
        $plus = in_array(true, array_column($this->groups, 'plus'), true);
        $matched = (int) array_sum(array_column($shown, 'count'));
        $matchedPlus = in_array(true, array_column($shown, 'plus'), true);
        $filtered = $this->type !== '' || $this->lang !== '';

        $view = view('admin::livewire.search-results', [
            'words' => $words,
            'searched' => $searched,
            'limited' => $limited,
            // the seconds the limiter still asks for, read when the page is drawn (never a sample figure); it counts down
            // whole seconds, so one more is shown: the card never says 0 while the limit still holds
            'wait' => $limited ? RateLimiter::availableIn(QuickSearchController::limiterKey(Cast::int(Auth::id()))) + 1 : 0,
            'filtered' => $filtered,
            'languages' => $this->languages(),
            'typeChips' => [
                ['key' => '', 'label' => Cast::string(__('admin.search_page.all')), 'n' => self::number($total, $plus)],
                ...array_map(static fn (array $g): array => ['key' => $g['key'], 'label' => $g['label'], 'n' => self::number($g['count'], $g['plus'])], $this->groups),
            ],
            'sum' => $filtered
                ? __('admin.search_page.sum_filtered', ['shown' => self::number($matched, $matchedPlus), 'count' => self::number($total, $plus), 'q' => $words])
                : trans_choice('admin.search_page.sum', $total, ['count' => self::number($total, $plus), 'q' => $words]),
            'shown' => array_map(fn (array $g): array => $this->drawn($g, $words), $shown),
        ]);
        $view->title(Cast::string(__('admin.search_page.title')));

        return $view;
    }

    /**
     * A group as the page draws it: its count line, its rows with the typed words marked, «Xem thêm».
     *
     * @param  array{key: string, label: string, icon: string, row: string, count: int, plus: bool, next: string|null, content: bool, hits: list<array{title: string, url: string, meta: string, status: string|null}>}  $g
     * @return array<string, mixed>
     */
    private function drawn(array $g, string $words): array
    {
        $left = $g['count'] - count($g['hits']);
        $lower = mb_strtolower($g['label']);

        return [
            'key' => $g['key'],
            // readable part + a hash of the whole key: two keys never share an id (or a wire:key)
            'id' => 'ksg-'.trim((string) preg_replace('/[^a-z0-9]+/i', '-', $g['key']), '-').'-'.substr(sha1($g['key']), 0, 8),
            'focusAt' => $this->added !== null && $this->added[0] === $g['key'] ? $this->added[1] : null,
            'label' => $g['label'],
            'icon' => $g['icon'],
            'count' => trans_choice('admin.search_page.count', $g['count'], ['count' => self::number($g['count'], $g['plus'])]),
            'more' => $g['next'] === null || count($g['hits']) >= AdminSearch::CAP ? null : ($left > 0
                ? trans_choice('admin.search_page.more', $left, ['count' => self::number($left, $g['plus']), 'group' => $lower])
                : __('admin.search_page.more_plain', ['group' => $lower])),
            'rows' => array_map(static fn (array $hit): array => [
                'parts' => SearchHighlight::parts($hit['title'], $words),
                'title' => $hit['title'],
                'url' => $hit['url'],
                'meta' => $hit['meta'],
                'icon' => $g['row'],
                'status' => $g['content'] && $hit['status'] !== null && Lang::has('entries.status_'.$hit['status']) ? $hit['status'] : null,
            ], $g['hits']),
        ];
    }

    /** Search $q in $lang again from the first rows of every group. */
    private function search(): void
    {
        $user = $this->member();
        $query = $this->query();
        if (! $query->searchable()) {
            $this->groups = [];
            $this->limited = false;

            return;
        }
        if (! $this->spend($user)) {
            return;   // past the limit: nothing is searched
        }
        $this->groups = [];
        $found = app(AdminSearch::class)->overview($query, $user);
        $icons = $this->sectionIcons($found);
        foreach ($found as $group) {
            if ($group->hits !== []) {   // a «Loại» chip and a group only for what was found (as the board)
                $this->groups[] = self::kept($group, $icons);
            }
        }
        if ($this->type !== '' && $this->find($this->type) === null) {
            $this->type = '';   // the group chosen has nothing for these words: every group again
        }
        $this->unfold($user, true);
    }

    /** The group chosen alone shows more than its first rows: its next rows, once ($paid: the call's hit is already spent). */
    private function unfold(User $user, bool $paid = false): void
    {
        $at = $this->type === '' ? null : $this->find($this->type);
        if ($at !== null && $this->groups[$at]['next'] !== null && count($this->groups[$at]['hits']) <= AdminSearch::PAGE_ROWS) {
            $this->more($user, $at, $paid);
        }
    }

    private function more(User $user, int $at, bool $paid = false): void
    {
        if (! $paid && ! $this->spend($user)) {
            return;   // spend() dropped the rows: no cursor outlives the allowance
        }
        $group = app(AdminSearch::class)->more($this->query(), $user, $this->groups[$at]['key'], $this->groups[$at]['next']);
        if ($group === null) {
            $this->groups[$at]['next'] = null;   // no longer the member's to see: nothing more is read

            return;
        }
        foreach ($group->hits as $hit) {
            $this->groups[$at]['hits'][] = self::hit($hit);
        }
        // no more than the search counts (CAP): the rows kept with the page stay bounded
        $this->groups[$at]['next'] = count($this->groups[$at]['hits']) >= AdminSearch::CAP ? null : $group->next;
    }

    private function query(): SearchQuery
    {
        return SearchQuery::from($this->q, $this->lang === '' ? null : $this->lang);
    }

    /** How many rows group number $at shows now (read afresh after the group grew). */
    private function shownAt(int $at): int
    {
        return count($this->groups[$at]['hits']);
    }

    /** Whether group number $at still has rows to read after the ones shown. */
    private function hasMore(int $at): bool
    {
        return $this->groups[$at]['next'] !== null;
    }

    /** The place of group $key among the groups found, or null. */
    private function find(string $key): ?int
    {
        foreach ($this->groups as $at => $group) {
            if ($group['key'] === $key) {
                return $at;
            }
        }

        return null;
    }

    /**
     * The site's languages a «Ngôn ngữ» chip may choose: none on a site with one language (no chips there).
     *
     * @return list<string>
     */
    private function languages(): array
    {
        $enabled = app(SiteLocale::class)->enabled();

        return count($enabled) >= 2 ? $enabled : [];
    }

    /**
     * Each content group's glyph (its section's, as the menu draws it), read in one statement.
     *
     * @param  list<SearchGroup>  $groups
     * @return array<string, string>
     */
    private function sectionIcons(array $groups): array
    {
        $keys = [];
        foreach ($groups as $group) {
            if (str_starts_with($group->key, 'type:')) {
                $keys[] = substr($group->key, 5);
            }
        }
        if ($keys === []) {
            return [];
        }
        $icons = [];
        foreach (ContentSection::query()->whereIn('key', $keys)->get(['id', 'key', 'icon']) as $section) {
            $icons['type:'.$section->key] = AdminNav::sectionIcon($section);
        }

        return $icons;
    }

    /**
     * @param  array<string, string>  $icons
     * @return array{key: string, label: string, icon: string, row: string, count: int, plus: bool, next: string|null, content: bool, hits: list<array{title: string, url: string, meta: string, status: string|null}>}
     */
    private static function kept(SearchGroup $group, array $icons): array
    {
        [$icon, $row] = match ($group->key) {
            ScreenSource::KEY => ['ri-layout-4', 'ri-layout-4'],
            ProductSource::KEY => ['ri-shopping-bag-3', 'ri-shopping-bag-3'],
            MemberSource::KEY => ['ri-team', 'ri-user'],
            SettingsSource::KEY => ['ri-settings-3', 'ri-settings-3'],
            default => [$icons[$group->key] ?? 'ri-file-text', $icons[$group->key] ?? 'ri-file-text'],
        };

        return [
            'key' => $group->key,
            // the board names the screens' group «Màn»; the drop-down's rows keep «Màn hình»
            'label' => $group->key === ScreenSource::KEY ? Cast::string(__('admin.search_page.screens')) : $group->label,
            'icon' => $icon,
            'row' => $row,
            'count' => $group->count ?? count($group->hits),
            'plus' => $group->capped || $group->lower,
            'next' => $group->next,
            'content' => str_starts_with($group->key, 'type:'),
            'hits' => array_map(self::hit(...), $group->hits),
        ];
    }

    /**
     * @return array{title: string, url: string, meta: string, status: string|null}
     */
    private static function hit(SearchHit $hit): array
    {
        return ['title' => $hit->title, 'url' => $hit->url, 'meta' => (string) $hit->meta, 'status' => $hit->status];
    }

    /** A count as the page reads it: «100+» when the search stopped counting there, or counted only the newest items. */
    private static function number(int $n, bool $plus): string
    {
        return Number::format($n, locale: app()->getLocale()).($plus ? '+' : '');
    }

    /**
     * One hit of the member's allowance for each search that is about to run (a call's overview with its group's next rows, or «Xem thêm»'s next
     * rows): the drop-down's own counter (QuickSearchController::limiterKey), so both share PER_MINUTE a minute,
     * and a request that carries several calls pays for each. The hit is atomic (it returns the count); past the
     * limit it is refused, the page shows «Tìm hơi nhanh» ($limited), and the rows and cursors found before are
     * dropped, so no later «Xem thêm» can read from a cursor that belongs to other words.
     */
    private function spend(User $user): bool
    {
        $hits = RateLimiter::hit(QuickSearchController::limiterKey(Cast::int($user->id)), 60);
        $allowed = $hits <= QuickSearchController::PER_MINUTE;
        $this->limited = ! $allowed;
        if (! $allowed) {
            $this->groups = [];
        }

        return $allowed;
    }

    /** A group key from the browser: the screens, products, members, settings or a content section's (else the field `key` is refused). */
    private function validKey(string $key): void
    {
        Validator::make(['key' => $key], ['key' => ['required', 'string', 'max:110', static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || preg_match(self::GROUP_KEY, $value) !== 1) {
                $fail('invalid');
            }
        }]])->validate();
    }

    /** The signed-in member of this website (or a platform super_admin), as every admin screen asks. */
    private function member(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User && ($user->roles->isNotEmpty() || app(PlatformAccess::class)->isSuperAdmin($user)), 403);

        return $user;
    }
}
