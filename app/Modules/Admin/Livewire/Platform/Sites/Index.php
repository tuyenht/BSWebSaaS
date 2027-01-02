<?php

namespace App\Modules\Admin\Livewire\Platform\Sites;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Support\Sites\SiteDirectory;
use App\Modules\Admin\Support\Sites\SitePermissions;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\UserPreferences;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Rbac\Support\RoleLabel;
use App\Modules\Shared\Support\BoundedRead;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteTime;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The platform's website list (design 04 "Website nền tảng", list view). `sites` and what a row shows
 * beside it are platform-wide (D6, no RLS), read with no tenant context (SiteDirectory). Gated by
 * platform.sites.view (super_admin passes via isSuperAdmin), re-checked on every later request
 * (livewire/update skips the route middleware).
 *
 * The status group, search, the type, plan and domain filters and the page cursor live in the URL; the shown
 * columns and the page size are the member's own (users.preferences.lists."platform.sites", each key
 * written on its own).
 */
#[Layout('admin::layouts.platform')]
final class Index extends Component
{
    use ConsoleOnly;

    /** Where this list's choices live in the member's preferences. */
    public const string PREFS = 'platform.sites';

    /** The optional columns, in the screen's order (the same choices say what a phone card shows). */
    public const array COLS = ['kh', 'type', 'date'];

    /** What a member sees before choosing: the type column hidden, as the board starts. */
    public const array DEFAULT_COLS = ['kh', 'date'];

    public const array TABS = ['all', ...SiteDirectory::STATUSES];

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'status', except: 'all')]
    public string $tab = 'all';

    /** @var list<string> site type keys */
    #[Url(as: 'type', except: [])]
    public array $types = [];

    /** @var list<string> plan keys */
    #[Url(as: 'plan', except: [])]
    public array $plans = [];

    /** @var list<string> SiteDirectory::DOMAIN_STATES keys */
    #[Url(as: 'domain', except: [])]
    public array $domains = [];

    /** The list's order (SiteDirectory::SORTS, board «Sắp xếp»); anything else reads as the default. */
    #[Url(except: SiteDirectory::SORT_NEW)]
    public string $sort = SiteDirectory::SORT_NEW;

    #[Url(except: '')]
    public string $after = '';

    #[Url(except: '')]
    public string $before = '';

    public int $per = 20;

    /**
     * The ticked websites: of the page shown only, so they go whenever other rows come (toFirstPage) and once a
     * website was changed. A ulid that is no row of the page is never counted nor acted on.
     *
     * @var list<string>
     */
    #[Locked]
    public array $picked = [];

    /** @var list<string> the optional columns this member shows */
    public array $cols = self::DEFAULT_COLS;

    /**
     * Every later request (each live change, through livewire/update, which skips route middleware) is
     * refused to a member who may not see websites. The first one draws them the no-permission card
     * instead (mount, render), from the same decision: no website is read for them.
     */
    public function hydrate(): void
    {
        abort_unless(app(SitePermissions::class)->canView(auth()->user()), 403);
    }

    public function mount(): void
    {
        if (! app(SitePermissions::class)->canView(auth()->user())) {
            return;
        }
        $view = Cast::arr(Cast::arr(Cast::arr($this->member()->preferences)['lists'] ?? null)[self::PREFS] ?? null);
        $this->per = in_array($view['per'] ?? null, SiteDirectory::PER_PAGE, true) ? Cast::int($view['per']) : 20;
        $this->cols = isset($view['cols']) ? self::known(Cast::arr($view['cols']), self::COLS) : self::DEFAULT_COLS;
        $this->clean();
    }

    public function updated(string $property): void
    {
        $name = Str::before($property, '.');
        $this->clean();
        if (in_array($name, ['search', 'tab', 'types', 'plans', 'domains', 'per', 'sort'], true)) {
            $this->toFirstPage();
        }
        if ($name === 'per') {
            UserPreferences::set($this->member(), ['lists', self::PREFS, 'per'], $this->per);
        }
        if ($name === 'cols') {
            UserPreferences::set($this->member(), ['lists', self::PREFS, 'cols'], $this->cols);
        }
    }

    /** «Sắp xếp»: the list's order; the page goes back to the first. */
    public function setSort(string $key): void
    {
        $this->sort = in_array($key, SiteDirectory::SORTS, true) ? $key : SiteDirectory::SORT_NEW;
        $this->toFirstPage();
    }

    public function older(string $ulid): void
    {
        $this->toFirstPage();
        $this->after = self::ulidOr($ulid);
    }

    public function newer(string $ulid): void
    {
        $this->toFirstPage();
        $this->before = self::ulidOr($ulid);
    }

    /** Bỏ lọc: the search, the filters and the group go; the page size stays. */
    public function clearFilters(): void
    {
        $this->search = '';
        $this->tab = 'all';
        $this->types = [];
        $this->plans = [];
        $this->domains = [];
        $this->toFirstPage();
    }

    public function clearTypes(): void
    {
        $this->types = [];
        $this->toFirstPage();
    }

    public function clearPlans(): void
    {
        $this->plans = [];
        $this->toFirstPage();
    }

    public function clearDomains(): void
    {
        $this->domains = [];
        $this->toFirstPage();
    }

    public function removeType(string $key): void
    {
        $this->types = array_values(array_diff($this->types, [$key]));
        $this->toFirstPage();
    }

    public function removePlan(string $key): void
    {
        $this->plans = array_values(array_diff($this->plans, [$key]));
        $this->toFirstPage();
    }

    public function removeDomain(string $key): void
    {
        $this->domains = array_values(array_diff($this->domains, [$key]));
        $this->toFirstPage();
    }

    public function clearSearch(): void
    {
        $this->search = '';
        $this->toFirstPage();
    }

    /**
     * Ticks these websites, or unticks them when all of them are ticked: one row's box, or the whole page's.
     *
     * @param  array<mixed>  $ulids
     */
    public function togglePick(array $ulids): void
    {
        $ulids = array_values(array_unique(array_filter(array_map(self::ulidOr(...), Cast::strings($ulids)), static fn (string $u): bool => $u !== '')));
        $this->picked = array_diff($ulids, $this->picked) === []
            ? array_values(array_diff($this->picked, $ulids))
            : array_slice(array_values(array_unique([...$this->picked, ...$ulids])), 0, StatusDialog::MAX);
    }

    public function clearPicked(): void
    {
        $this->picked = [];
    }

    /**
     * A dialog changed a website's status, or found it changed (ReopenDialog, StatusDialog): the render reads the
     * list again and the ticks go. A row that left the group shown took the focus with it: it goes to the list.
     */
    #[On(ReopenDialog::CHANGED)]
    public function siteChanged(): void
    {
        $this->picked = [];
        $this->js("if (! document.activeElement || document.activeElement === document.body) document.getElementById('sites-list')?.focus()");
    }

    public function render(): View
    {
        $permissions = app(SitePermissions::class);
        if (! $permissions->canView(auth()->user())) {
            $user = auth()->user();
            $role = $user instanceof User ? app(PlatformAccess::class)->onPlatform(fn (): ?Model => $user->roles()->orderByDesc('level')->first(['roles.name', 'roles.is_system'])) : null;
            $view = view('admin::livewire.noperm', [
                'title' => __('admin.platform_sites'),
                'heading' => __('admin.state.sites_title'),
                'text' => $role !== null ? __('admin.state.sites_text', ['role' => RoleLabel::forName(Cast::string($role->getAttribute('name')), (bool) $role->getAttribute('is_system'))]) : __('admin.state.sites_text_plain'),
                'align' => 'start',
                'back' => false,
            ]);
            $view->title(__('admin.platform_sites'));

            return $view;
        }

        $directory = app(SiteDirectory::class);
        $this->clean();
        $member = $this->member();
        $failed = false;
        $plans = new Collection;
        $types = new Collection;

        try {
            $data = app(BoundedRead::class)->run(function () use ($directory, &$plans, &$types): array {
                $plans = $directory->plans();
                $types = $directory->types();
                $planIds = array_values(array_map(fn (mixed $id): int => Cast::int($id), $plans->whereIn('key', $this->plans)->pluck('id')->all()));
                $typeIds = array_values(array_map(fn (mixed $id): int => Cast::int($id), $types->whereIn('key', $this->types)->pluck('id')->all()));
                $status = $this->tab === 'all' ? '' : $this->tab;

                $page = $directory->page($this->search, $status, $typeIds, $planIds, $this->per, $this->after, $this->before, $this->domains, $this->sort);

                return [
                    'rows' => $page['rows'],
                    'older' => $page['older'],
                    'newer' => $page['newer'],
                    'counts' => $page['groups'],
                    'typeCounts' => $page['types'],
                    'planCounts' => $page['plans'],
                    'domainCounts' => $page['domains'],
                ];
            });
        } catch (QueryException $e) {
            if (! BoundedRead::timedOut($e)) {
                report($e);
            }
            $failed = true;
            $data = ['rows' => new Collection, 'older' => null, 'newer' => null, 'counts' => ['all' => 0] + array_fill_keys(SiteDirectory::STATUSES, 0), 'typeCounts' => [], 'planCounts' => [], 'domainCounts' => []];
        }

        $notes = $permissions->viewOnlyNotes($member);
        $view = view('admin::livewire.platform.sites.index', $data + [
            'failed' => $failed,
            'searching' => SiteDirectory::needle($this->search) !== '',
            'planList' => $plans,
            'typeList' => $types,
            'siteTime' => app(SiteTime::class),
            'canOpenCustomers' => $permissions->canOpenCustomers($member),
            'canImpersonate' => $permissions->canImpersonate($member),
            'roleStrip' => $notes['strip'],
            // «Tạo website»: locked with the reason for a member who may only look (the board's manageWhy)
            // and so are «Tạm ngưng website» and «Mở lại»
            'createLock' => $notes['lock'],
        ]);
        $view->title(__('admin.platform_sites'));

        return $view;
    }

    private function member(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /** Other rows come to be shown: back to the first page, with nothing ticked. */
    private function toFirstPage(): void
    {
        $this->after = $this->before = '';
        $this->picked = [];
    }

    /** Public properties come from the browser: keep only values the screen knows. */
    private function clean(): void
    {
        $this->tab = in_array($this->tab, self::TABS, true) ? $this->tab : 'all';
        $this->search = mb_substr($this->search, 0, SiteDirectory::SEARCH_MAX);
        $this->types = self::keys($this->types);
        $this->plans = self::keys($this->plans);
        $this->domains = self::known($this->domains, SiteDirectory::DOMAIN_STATES);
        $this->per = in_array($this->per, SiteDirectory::PER_PAGE, true) ? $this->per : 20;
        $this->cols = self::known($this->cols, self::COLS);
        $this->sort = in_array($this->sort, SiteDirectory::SORTS, true) ? $this->sort : SiteDirectory::SORT_NEW;
        $this->after = self::ulidOr($this->after);
        $this->before = self::ulidOr($this->before);
    }

    /**
     * @param  array<mixed>  $values
     * @return list<string>
     */
    private static function keys(array $values): array
    {
        return array_slice(array_values(array_unique(array_filter(Cast::strings($values), fn (string $v): bool => $v !== '' && strlen($v) <= 64))), 0, 50);
    }

    /**
     * @param  array<mixed>  $values
     * @param  list<string>  $known
     * @return list<string>
     */
    private static function known(array $values, array $known): array
    {
        return array_values(array_intersect($known, array_filter($values, 'is_string')));
    }

    private static function ulidOr(string $value): string
    {
        return preg_match('/^[0-9A-Za-z]{26}$/', $value) === 1 ? strtoupper($value) : '';
    }
}
