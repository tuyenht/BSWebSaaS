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
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Models\ContentSection;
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
 *  - Every search, «Xem thêm» included, counts toward the member's per-minute limit (as the drop-down's).
 */
#[Layout('admin::layouts.app')]
final class SearchResults extends Component
{
    /** Searches a member may run a minute on one site: typing, «Xem thêm», a language (as the drop-down's). */
    public const int PER_MINUTE = QuickSearchController::PER_MINUTE;

    /** A group key as AdminSearch names them: the screens, a content section, the products, members, settings. */
    private const string GROUP_KEY = '/^(screens|products|members|settings|type:[A-Za-z0-9_-]{1,100})$/';

    #[Url(as: 'q', except: '')]
    public string $q = '';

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
        $this->validate(['q' => ['string', 'max:'.SearchQuery::MAX_LENGTH]]);
        $this->search();
    }

    /** A «Loại» chip: one group alone ('' = every group). Its next rows are added at once. */
    public function pickType(string $key): void
    {
        $user = $this->member();
        Validator::make(['key' => $key], ['key' => ['present', 'string', 'max:110', 'regex:/^$|'.trim(self::GROUP_KEY, '/').'/']])->validate();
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
        Validator::make(['key' => $key], ['key' => ['required', 'string', 'max:110', 'regex:'.self::GROUP_KEY]])->validate();
        $at = $this->find($key);
        if ($at === null || $this->groups[$at]['next'] === null) {
            return;
        }
        $this->more($user, $at);
    }

    public function render(): View
    {
        $words = trim(SearchQuery::squeeze($this->q));
        $searched = SearchQuery::from($this->q)->searchable();
        $shown = $this->type === '' ? $this->groups : array_values(array_filter($this->groups, fn (array $g): bool => $g['key'] === $this->type));
        $total = (int) array_sum(array_column($this->groups, 'count'));
        $plus = in_array(true, array_column($this->groups, 'plus'), true);
        $matched = (int) array_sum(array_column($shown, 'count'));
        $matchedPlus = in_array(true, array_column($shown, 'plus'), true);
        $filtered = $this->type !== '' || $this->lang !== '';

        $view = view('admin::livewire.search-results', [
            'words' => $words,
            'searched' => $searched,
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
            'id' => 'ksg-'.(string) preg_replace('/[^a-z0-9]/i', '-', $g['key']),
            'label' => $g['label'],
            'icon' => $g['icon'],
            'count' => trans_choice('admin.search_page.count', $g['count'], ['count' => self::number($g['count'], $g['plus'])]),
            'more' => $g['next'] === null ? null : ($left > 0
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
        $this->groups = [];
        $query = $this->query();
        if (! $query->searchable()) {
            return;
        }
        $this->spend($user);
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
        $this->unfold($user);
    }

    /** The group chosen alone shows more than its first rows: its next rows, once. */
    private function unfold(User $user): void
    {
        $at = $this->type === '' ? null : $this->find($this->type);
        if ($at !== null && $this->groups[$at]['next'] !== null && count($this->groups[$at]['hits']) <= AdminSearch::PAGE_ROWS) {
            $this->more($user, $at);
        }
    }

    private function more(User $user, int $at): void
    {
        $this->spend($user);
        $group = app(AdminSearch::class)->more($this->query(), $user, $this->groups[$at]['key'], $this->groups[$at]['next']);
        if ($group === null) {
            $this->groups[$at]['next'] = null;   // no longer the member's to see: nothing more is read

            return;
        }
        foreach ($group->hits as $hit) {
            $this->groups[$at]['hits'][] = self::hit($hit);
        }
        $this->groups[$at]['next'] = $group->next;
    }

    private function query(): SearchQuery
    {
        return SearchQuery::from($this->q, $this->lang === '' ? null : $this->lang);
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

    /** One search of the member's per-minute allowance on this site; past it the page answers 429 (the page's «Thử lại»). */
    private function spend(User $user): void
    {
        $site = app(CurrentSite::class);
        $key = 'admin-search-page:'.$user->id.':'.($site->hasId() ? $site->id() : 0);
        abort_if(RateLimiter::tooManyAttempts($key, self::PER_MINUTE), 429);
        RateLimiter::hit($key, 60);
    }

    /** The signed-in member of this website (or a platform super_admin), as every admin screen asks. */
    private function member(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User && ($user->roles->isNotEmpty() || app(PlatformAccess::class)->isSuperAdmin($user)), 403);

        return $user;
    }
}
