<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire;

use App\Modules\Admin\Livewire\Concerns\ShowsSettingsToast;
use App\Modules\Admin\Livewire\Concerns\WithMediaLibraryPicker;
use App\Modules\Admin\Support\Locales;
use App\Modules\Admin\Support\Settings\BranchList;
use App\Modules\Admin\Support\Settings\SetSiteChrome;
use App\Modules\Admin\Support\Settings\SettingsChangeRejected;
use App\Modules\Admin\Support\Settings\SiteChromeDraft;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Rbac\Support\RoleLabel;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteIdentity;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Theme\Chrome\StorefrontChrome;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\MessageBag;
use Illuminate\View\View;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * «Đầu trang & chân trang» (board c-dau-trang-chan-trang): the line on top of every page, how the
 * header behaves on a phone, the footer's words and the branches / factories. The form is a draft
 * (SiteChromeDraft reads and writes it); «Lưu» sends SetSiteChrome only what differs from what the
 * page opened with, so an untouched save writes nothing.
 *
 * Rows of the two lists are named by an id of this visit («t0», «b3»), whose order and whose place
 * in the stored list are kept in locked properties: the browser fills in fields, the actions move,
 * add and remove. A branch's picture is held by its library key, never by its row id.
 *
 * A website that never saved its header or footer shows the classic one; the first save of either turns it
 * into the rich one, so that save asks first (confirmFirst).
 *
 * For the platform's super admins alone, until the screen is redesigned for customers: allowed() is
 * asked when the page opens and again before anything a later request sends (hydrate), on top of each
 * action's own settings.manage. Anyone else, a website's owner included, gets the no-permission card
 * and nothing is read.
 */
#[Layout('admin::layouts.app')]
final class SiteChromeSettings extends Component
{
    use ShowsSettingsToast;
    use WithMediaLibraryPicker;

    /** @var array<string, mixed> sticky, text_size, mobile_corner */
    public array $header = [];

    /** @var array<string, mixed> SiteChromeDraft::footer() */
    public array $footer = [];

    /** @var array<string, array<string, mixed>> row id => fields */
    public array $top = [];

    /** @var array<string, array<string, mixed>> row id => fields */
    public array $branches = [];

    /** @var array{top: list<string>, branches: list<string>} the row ids, in the order shown */
    #[Locked]
    public array $order = ['top' => [], 'branches' => []];

    /** @var array<string, int> row id => its place in the stored list; a new row has none */
    #[Locked]
    public array $origin = [];

    /** @var array<string, string> branch row id => the library key of its picture */
    #[Locked]
    public array $images = [];

    /** @var array<string, mixed> header, footer, top, branches, order and images as the page opened */
    #[Locked]
    public array $loaded = [];

    /** @var array{top_bar: string, factories: string} the stored lists' fingerprints when the page opened */
    #[Locked]
    public array $seen = ['top_bar' => '', 'factories' => ''];

    #[Locked]
    public int $nextRow = 0;

    /** The language whose words are being edited. */
    #[Locked]
    public string $locale = '';

    #[Locked]
    public string $imageFor = '';

    #[Locked]
    public bool $failed = false;

    /** The question before a save that changes the look of the header or the footer is open. */
    public bool $askFirst = false;

    /** «HH:MM» of the last save in this visit. */
    #[Locked]
    public string $savedAt = '';

    /** Whether this website's footer lists the main menu's links while its own area has no menu. */
    #[Locked]
    public bool $mainMenuLinks = true;

    public function mount(): void
    {
        if (! $this->allowed()) {
            return;
        }
        $this->load();
    }

    /**
     * Every later request (each action, those of the picture library and the message included, and each
     * field sent) comes through the livewire/update endpoint, which skips mount: refused before any of it runs.
     */
    public function hydrate(): void
    {
        abort_unless($this->allowed(), 403);
    }

    /** Fields arrive without an action: the same right is asked, then the field just left is checked. */
    public function updated(string $name): void
    {
        if (preg_match('/\A(header|footer|top|branches)(\.|\z)/', $name) !== 1) {
            return;
        }
        abort_unless($this->allowed(), 403);
        if ($this->failed) {
            return;
        }
        if (preg_match('/\Atop\.([^.]+)\.kind\z/', $name, $m) === 1 && isset($this->top[$m[1]])) {
            // a phone number is no address and no link
            $this->top[$m[1]]['value'] = '';
            if (($this->top[$m[1]]['kind'] ?? null) === 'link') {
                $this->top[$m[1]]['sync'] = '0';
            }
        }
        $this->clean();
        $this->recheck($name);
    }

    #[Authorize('settings.manage')]
    public function setLocale(string $locale): void
    {
        if (in_array($locale, app(SiteLocale::class)->enabled(), true)) {
            $this->locale = $locale;
        }
    }

    #[Authorize('settings.manage')]
    public function addTop(): void
    {
        if ($this->failed || count($this->order['top']) >= StorefrontChrome::MAX_TOP_BAR_ITEMS) {
            return;
        }
        $id = 't'.$this->nextRow++;
        $this->top[$id] = $this->shape('top', $id);
        $this->order['top'][] = $id;
        $this->dismissToast();
    }

    #[Authorize('settings.manage')]
    public function addBranch(): void
    {
        if ($this->failed || count($this->order['branches']) >= BranchList::MAX_ITEMS) {
            return;
        }
        $id = 'b'.$this->nextRow++;
        $this->branches[$id] = $this->shape('branches', $id);
        $this->order['branches'][] = $id;
        $this->dismissToast();
        $this->dispatch('chrome-branch-added', id: $id);
    }

    /** One place up (-1) or down (+1). */
    #[Authorize('settings.manage')]
    public function move(string $list, string $id, int $step): void
    {
        $i = $this->place($list, $id);
        if ($i === null || ! in_array($step, [-1, 1], true)) {
            return;
        }
        $ids = $this->order[$list];
        $j = $i + $step;
        if (! isset($ids[$j])) {
            return;
        }
        [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
        $this->order[$list] = array_values($ids);
        $this->undo = null;   // the place it would come back to has moved
    }

    #[Authorize('settings.manage')]
    public function remove(string $list, string $id): void
    {
        $i = $this->place($list, $id);
        if ($i === null || ! in_array($list, ['top', 'branches'], true)) {
            return;
        }
        $this->clean();
        $row = $list === 'top' ? $this->top[$id] : $this->branches[$id];
        $label = $list === 'top' ? $this->kindLabel(Cast::string($row['kind'] ?? null)) : $this->branchName($row);
        $this->order[$list] = array_values(array_diff($this->order[$list], [$id]));
        if ($list === 'top') {
            unset($this->top[$id]);
        } else {
            unset($this->branches[$id]);
        }
        foreach ($this->errorKeys() as $key) {
            if (str_starts_with($key, "{$list}.{$id}")) {
                $this->resetErrorBag($key);
            }
        }
        $this->notify(__('admin.chrome.removed', ['name' => $label]));
        $this->undo = ['list' => $list, 'id' => $id, 'at' => $i, 'row' => $row];
    }

    /** «Hoàn tác» on the message of a removed row. */
    #[Authorize('settings.manage')]
    public function undoRemove(): void
    {
        $undo = $this->undo;
        $this->dismissToast();
        $list = Cast::string($undo['list'] ?? null);
        $id = Cast::string($undo['id'] ?? null);
        $max = $list === 'top' ? StorefrontChrome::MAX_TOP_BAR_ITEMS : BranchList::MAX_ITEMS;
        if ($undo === null || ! in_array($list, ['top', 'branches'], true) || $id === '' || in_array($id, $this->order[$list], true) || count($this->order[$list]) >= $max) {
            return;
        }
        $row = SiteChromeDraft::clean($undo['row'] ?? null, $this->shape($list, $id));
        if ($list === 'top') {
            $this->top[$id] = $row;
        } else {
            $this->branches[$id] = $row;
        }
        $ids = $this->order[$list];
        array_splice($ids, max(0, Cast::int($undo['at'] ?? null)), 0, [$id]);
        $this->order[$list] = $ids;
    }

    #[Authorize('settings.manage')]
    public function chooseImage(string $id): void
    {
        if ($this->place('branches', $id) === null) {
            return;
        }
        $this->imageFor = $id;
        $this->openImagePicker('single');
    }

    protected function pickedSingleImage(Media $media): void
    {
        abort_unless($this->allowed(), 403);
        $id = $this->imageFor;
        if ($this->place('branches', $id) === null) {
            return;
        }
        $this->resetErrorBag("branches.{$id}.image_media_id");
        if (! str_starts_with((string) $media->mime, 'image/')) {
            $this->addError("branches.{$id}.image_media_id", __('admin.chrome.err.image_invalid'));

            return;
        }
        $this->images[$id] = (string) $media->storage_key;
    }

    #[Authorize('settings.manage')]
    public function save(): bool
    {
        return $this->attempt(false);
    }

    /** «Lưu và đổi kiểu»: the save the question was asked for, checked again from the start. */
    #[Authorize('settings.manage')]
    public function confirmFirst(): bool
    {
        return $this->attempt(true);
    }

    #[Authorize('settings.manage')]
    public function cancelFirst(): void
    {
        $this->askFirst = false;
    }

    private function attempt(bool $agreed): bool
    {
        $this->askFirst = false;
        if ($this->failed) {
            return false;
        }
        $this->clean();
        $this->resetErrorBag();
        $changes = $this->changes();
        if ($changes['stale']) {
            $this->notify(__('admin.chrome.err.conflict'), 'error');

            return false;
        }
        $problems = $this->problems($changes);
        if ($problems !== []) {
            foreach ($problems as $field => $message) {
                $this->addError($field, $message);
            }
            $this->notify(__('admin.chrome.toast_invalid', ['count' => count($problems)]), 'error');
            $this->dispatch('chrome-first-error');

            return false;
        }
        if (! $agreed && $changes['first'] !== []) {
            $this->askFirst = true;

            return false;
        }

        try {
            app(SetSiteChrome::class)->handle($changes['header'], $changes['footer'], $changes['top'], $changes['branches'], $this->seen);
        } catch (SettingsChangeRejected $e) {
            if (in_array($e->reason, ['conflict', 'busy'], true)) {
                $this->notify(__($e->reason === 'busy' ? 'admin.settings.busy' : 'admin.chrome.err.conflict'), 'error');

                return false;
            }
            $this->addError($this->fieldOf($e->field), $this->message($e));
            $this->notify(__('admin.chrome.toast_invalid', ['count' => 1]), 'error');
            $this->dispatch('chrome-first-error');

            return false;
        }

        $this->load();
        $this->savedAt = app(SiteTime::class)->now()->format('H:i');
        $this->notify(__('admin.chrome.toast_saved'));

        return true;
    }

    /** Back to the values as they are stored now. */
    #[Authorize('settings.manage')]
    public function resetChanges(): void
    {
        $this->load();
        $this->notify(__('admin.fc.toast_reset'));
    }

    #[Authorize('settings.manage')]
    public function retry(): void
    {
        $this->load();
    }

    public function render(): View
    {
        $title = __('admin.chrome.title');
        if (! $this->allowed()) {
            $member = auth()->user();
            $view = view('admin::livewire.site-chrome-settings', [
                'allowed' => false,
                'role' => $member instanceof User ? (RoleLabel::topOf($member) ?? '') : '',
            ]);
            $view->title($title);

            return $view;
        }

        $locales = app(SiteLocale::class);
        $business = null;
        if (! $this->failed) {
            $this->clean();
            try {
                $business = DB::transaction(fn (): ?array => app(SiteIdentity::class)->for($this->locale));
            } catch (QueryException $e) {
                report($e);
            }
        }
        $companyValues = [];
        $companyHas = [];
        foreach ($this->order['top'] as $id) {
            $row = $this->top[$id];
            $bar = StorefrontChrome::withBusiness(['top_bar' => [[
                'kind' => $row['kind'] ?? '', 'text' => SiteChromeDraft::current($row['text'] ?? null, $this->locale, $locales->default()), 'href' => null, 'sync' => true,
            ]]], $business);
            $companyValues[$id] = Cast::string(data_get($bar, 'top_bar.0.text'));
            // with no words of its own, an item shows only when the company has the value
            $companyHas[$id] = StorefrontChrome::withBusiness(['top_bar' => [['kind' => $row['kind'] ?? '', 'text' => '', 'href' => null, 'sync' => true]]], $business)['top_bar'] !== [];
        }

        $view = view('admin::livewire.site-chrome-settings', [
            'allowed' => true,
            'dirty' => $this->failed ? [] : $this->dirtyParts(),
            'locales' => $locales->enabled(),
            'defaultLocale' => $locales->default(),
            'companyValues' => $companyValues,
            'companyHas' => $companyHas,
            'first' => $this->askFirst && ! $this->failed ? $this->changes()['first'] : [],
            'mapHosts' => implode(', ', Cast::strings(config('cms.map_hosts'))),
            'siteName' => Cast::string($business['name'] ?? null),
            'canPick' => Gate::allows('media.view'),
            'canMenus' => Gate::allows('menus.manage'),
            'year' => SetSiteChrome::thisYear(),
        ]);
        $view->title($title);

        return $view;
    }

    /** Read the two settings into the form; a failed read leaves the error card. */
    private function load(): void
    {
        $this->resetErrorBag();
        $this->savedAt = '';
        $this->askFirst = false;
        $this->imageFor = '';
        $locales = app(SiteLocale::class);
        try {
            // a savepoint inside the request's tenancy transaction: a failed read leaves it usable
            [$header, $footer, $pictures, $codes, $default] = DB::transaction(function () use ($locales): array {
                [$header, $footer] = $this->stored();
                $header ??= [];
                // a footer never saved gets the fallback with its first save
                $this->mainMenuLinks = $footer === null || ($footer['columns_fallback'] ?? null) === 'primary';
                $footer ??= [];
                $ids = array_filter(array_map(static fn (mixed $b): mixed => Cast::arr($b)['image_media_id'] ?? null, Cast::arr($footer['factories'] ?? null)), is_int(...));
                $pictures = [];
                foreach ($ids === [] ? [] : Media::withTrashed()->whereIn('id', array_values($ids))->pictures()->get(['id', 'storage_key']) as $media) {
                    $pictures[$media->id] = $media->storage_key;
                }

                return [$header, $footer, $pictures, $locales->enabled(), $locales->default()];
            });
        } catch (QueryException $e) {
            report($e);
            $this->failed = true;

            return;
        }

        $this->failed = false;
        if (! in_array($this->locale, $codes, true)) {
            $this->locale = $default;
        }
        $this->header = SiteChromeDraft::header($header);
        $this->footer = SiteChromeDraft::footer($footer, $codes);
        $this->top = $this->branches = $this->origin = $this->images = [];
        $this->order = ['top' => [], 'branches' => []];

        $items = Cast::arr(Cast::arr($header['top_bar'] ?? null)['items'] ?? null);
        foreach (SiteChromeDraft::topRows($items, $codes, $default) as $i => $row) {
            $id = 't'.$this->nextRow++;
            $this->top[$id] = $row;
            $this->order['top'][] = $id;
            $this->origin[$id] = $i;
        }
        foreach (array_values(Cast::arr($footer['factories'] ?? null)) as $i => $item) {
            if (! is_array($item)) {
                continue;
            }
            $id = 'b'.$this->nextRow++;
            ['row' => $this->branches[$id], 'image' => $image] = SiteChromeDraft::branchRow($item, $codes, $pictures);
            if ($image !== '') {
                $this->images[$id] = $image;
            }
            $this->order['branches'][] = $id;
            $this->origin[$id] = $i;
        }
        $this->seen = ['top_bar' => SetSiteChrome::fingerprint($items), 'factories' => SetSiteChrome::fingerprint($footer['factories'] ?? null)];
        $this->loaded = ['header' => $this->header, 'footer' => $this->footer, 'top' => $this->top, 'branches' => $this->branches, 'order' => $this->order, 'images' => $this->images];
    }

    /** @return array{0: array<string, mixed>|null, 1: array<string, mixed>|null} the header and the footer as stored now, null for one never saved (the classic one shows) */
    private function stored(): array
    {
        $settings = app(SettingsRepository::class);

        return [$settings->get('storefront', 'header'), $settings->get('storefront', 'footer')];
    }

    /** @return list<string> the cards that differ from what the page opened with */
    private function dirtyParts(): array
    {
        $parts = [];
        if (! SiteChromeDraft::same([$this->ordered('top'), $this->order['top']], [$this->loadedRows('top'), $this->loadedOrder('top')])) {
            $parts[] = 'top';
        }
        foreach (['header', 'footer'] as $part) {
            if (! SiteChromeDraft::same($this->{$part}, $this->loaded[$part] ?? null)) {
                $parts[] = $part;
            }
        }
        $images = array_intersect_key($this->images, $this->branches);
        if (! SiteChromeDraft::same([$this->ordered('branches'), $this->order['branches'], $images], [$this->loadedRows('branches'), $this->loadedOrder('branches'), $this->loaded['images'] ?? []])) {
            $parts[] = 'branches';
        }

        return $parts;
    }

    /** @return list<array<string, mixed>> */
    private function ordered(string $list): array
    {
        $rows = $list === 'top' ? $this->top : $this->branches;

        return array_map(static fn (string $id): array => $rows[$id] ?? [], $this->order[$list] ?? []);
    }

    /** @return list<mixed> */
    private function loadedRows(string $list): array
    {
        return array_values(Cast::arr($this->loaded[$list] ?? null));
    }

    private function loadedOrder(string $list): mixed
    {
        return Cast::arr($this->loaded['order'] ?? null)[$list] ?? [];
    }

    /**
     * What the save would write: only what differs; a list is whole, or null when it is as it was.
     * `stale` when a changed list is no longer the stored one the page opened with. `first` names the parts
     * («header», «footer») this save would store for the first time, which turns them from classic to rich.
     *
     * @return array{header: array<string, mixed>, footer: array<string, mixed>, top: list<array<string, mixed>>|null, branches: list<array<string, mixed>>|null, stale: bool, held: array<array-key, mixed>, first: list<string>}
     */
    private function changes(): array
    {
        $dirty = $this->dirtyParts();
        $out = ['header' => [], 'footer' => [], 'top' => null, 'branches' => null, 'stale' => false, 'held' => [], 'first' => []];
        if ($dirty === []) {
            return $out;
        }
        [$header, $footer] = [$rawHeader, $rawFooter] = $this->stored();
        $header ??= [];
        $footer ??= [];
        $default = app(SiteLocale::class)->default();
        $out['header'] = SiteChromeDraft::headerChanges($this->header, self::fields($this->loaded['header'] ?? null));
        $out['footer'] = SiteChromeDraft::footerChanges($this->footer, self::fields($this->loaded['footer'] ?? null));

        if (in_array('top', $dirty, true)) {
            $stored = array_values(Cast::arr(Cast::arr($header['top_bar'] ?? null)['items'] ?? null));
            $out['held'] = $stored;
            if (SetSiteChrome::fingerprint($stored) !== $this->seen['top_bar']) {
                $out['stale'] = true;
            }
            $items = [];
            $shown = [];
            foreach ($this->order['top'] as $id) {
                $items[] = SiteChromeDraft::topItem($this->storedItem($stored, $id), $this->top[$id], $this->loadedRow('top', $id), $default);
                $shown[] = ($this->top[$id]['sync'] ?? null) === '1';
            }
            $out['top'] = SiteChromeDraft::settleSync($items, $shown, $default);
        }

        if (in_array('branches', $dirty, true)) {
            $stored = array_values(Cast::arr($footer['factories'] ?? null));
            if (SetSiteChrome::fingerprint($stored) !== $this->seen['factories']) {
                $out['stale'] = true;
            }
            $was = Cast::arr($this->loaded['images'] ?? null);
            $items = [];
            foreach ($this->order['branches'] as $id) {
                $image = $this->images[$id] ?? '';
                $items[$id] = SiteChromeDraft::branchItem($this->storedItem($stored, $id), $this->branches[$id], $this->loadedRow('branches', $id),
                    $image !== '' && $image !== ($was[$id] ?? '') ? $image : null, $default);
            }
            $taken = array_values(array_filter(array_column($items, 'key'), is_string(...)));
            foreach ($items as $id => $item) {
                if (! isset($this->origin[$id])) {
                    $taken[] = $items[$id]['key'] = SiteChromeDraft::newKey($item['title'] ?? null, $taken, $default);
                }
            }
            $out['branches'] = array_values($items);
        }
        if ($rawHeader === null && ($out['header'] !== [] || $out['top'] !== null)) {
            $out['first'][] = 'header';
        }
        if ($rawFooter === null && ($out['footer'] !== [] || $out['branches'] !== null)) {
            $out['first'][] = 'footer';
        }

        return $out;
    }

    /**
     * @param  list<mixed>  $stored
     * @return array<array-key, mixed>
     */
    private function storedItem(array $stored, string $id): array
    {
        return isset($this->origin[$id]) ? Cast::arr($stored[$this->origin[$id]] ?? null) : [];
    }

    /** @return array<string, mixed>|null */
    private function loadedRow(string $list, string $id): ?array
    {
        $row = Cast::arr($this->loaded[$list] ?? null)[$id] ?? null;

        return is_array($row) ? self::fields($row) : null;
    }

    /** @return array<string, mixed> */
    private static function fields(mixed $value): array
    {
        $out = [];
        foreach (Cast::arr($value) as $key => $item) {
            $out[(string) $key] = $item;
        }

        return $out;
    }

    /**
     * Every field in error, by the write's own rules: input name => message.
     *
     * @param  array{header: array<string, mixed>, footer: array<string, mixed>, top: list<array<string, mixed>>|null, branches: list<array<string, mixed>>|null, stale: bool, held: array<array-key, mixed>, first: list<string>}  $changes
     * @return array<string, string>
     */
    private function problems(array $changes): array
    {
        $out = [];
        $default = app(SiteLocale::class)->default();
        $try = function (callable $check, string $prefix = '', string $id = '') use (&$out): void {
            try {
                $check();
            } catch (SettingsChangeRejected $e) {
                // one item is checked alone, as the list's first: its place is this row's
                $field = $prefix === '' ? $this->fieldOf($e->field) : self::rowField($prefix, $id, substr($e->field, strlen(($prefix === 'top' ? 'top_bar' : 'factories').'.0')));
                $out[$field] ??= $this->message($e);
            }
        };
        if (count($changes['top'] ?? []) > StorefrontChrome::MAX_TOP_BAR_ITEMS) {
            $out['top'] = __('admin.chrome.top_full', ['max' => StorefrontChrome::MAX_TOP_BAR_ITEMS]);
        }
        foreach ($changes['top'] ?? [] as $i => $item) {
            $try(fn () => SetSiteChrome::checkTopBar([$item], $changes['held'], $default), 'top', $this->order['top'][$i]);
            if (! isset($out["top.{$this->order['top'][$i]}.value"]) && isset($out["top.{$this->order['top'][$i]}.text"]) && ($item['text'] ?? null) === null) {
                // the words are missing: say at once whether the number, address or link is too
                $try(fn () => SetSiteChrome::checkTopBar([['text' => '-'] + $item], [], $default), 'top', $this->order['top'][$i]);
            }
        }
        foreach ($changes['footer'] as $path => $value) {
            $try(fn () => SetSiteChrome::checkFooter([$path => $value]));
        }
        if (count($changes['branches'] ?? []) > BranchList::MAX_ITEMS) {
            $out['branches'] = __('admin.chrome.br_full', ['max' => BranchList::MAX_ITEMS]);
        }
        foreach ($changes['branches'] ?? [] as $i => $item) {
            // field by field, so one save names every field to fix; the title is asked for once
            $title = ['title' => $item['title'] ?? null];
            $try(fn () => BranchList::checked([$title], $default), 'branches', $this->order['branches'][$i]);
            foreach ($item as $field => $value) {
                $part = in_array($field, ['lat', 'lng'], true) ? array_intersect_key($item, ['lat' => 1, 'lng' => 1]) : [$field => $value];
                if ($field !== 'title') {
                    $try(fn () => BranchList::checked([['title' => '-'] + $part]), 'branches', $this->order['branches'][$i]);
                }
            }
        }

        return $out;
    }

    /** @return list<string> the fields that show an error */
    private function errorKeys(): array
    {
        $bag = $this->getErrorBag();

        return $bag instanceof MessageBag ? array_map(strval(...), array_keys($bag->getMessages())) : [];
    }

    /** After a field is left: its own error shows, and errors that are fixed go away. */
    private function recheck(string $name): void
    {
        $changes = $this->changes();
        $problems = $this->problems($changes);
        $field = preg_replace('/\A((?:top|branches)\.[^.]+\.text|(?:top|branches)\.[^.]+\.[^.]+|footer\.[^.]+).*\z/', '$1', $name) ?? $name;
        $shown = $this->errorKeys();
        $this->resetErrorBag();
        foreach ($problems as $key => $message) {
            if ($key === $field || in_array($key, $shown, true)) {
                $this->addError($key, $message);
            }
        }
    }

    /** The input a refusal is about: the write names places in the list and stored paths, the form row ids and its own fields. */
    private function fieldOf(string $field): string
    {
        if (preg_match('/\A(top_bar|factories)\.(\d+)(.*)\z/', $field, $m) === 1) {
            $list = $m[1] === 'top_bar' ? 'top' : 'branches';

            return self::rowField($list, $this->order[$list][(int) $m[2]] ?? '', $m[3]);
        }

        return match ($field) {
            'top_bar' => 'top',
            'factories' => 'branches',
            'footer.legal.license_issuer' => 'footer.issuer',
            'footer.copyright.holder' => 'footer.holder',
            'footer.credit.label' => 'footer.credit',
            'footer.copyright.start_year' => 'footer.year',
            'footer.credit.url' => 'footer.credit_url',
            default => $field,
        };
    }

    /** $rest is «.field», '' for the row itself; a link's address and a phone number share one input. */
    private static function rowField(string $list, string $id, string $rest): string
    {
        return "{$list}.{$id}".($list === 'top' && $rest === '.url' ? '.value' : $rest);
    }

    private function message(SettingsChangeRejected $e): string
    {
        $top = str_starts_with($e->field, 'top_bar');
        $hosts = implode(', ', Cast::strings(config('cms.map_hosts')));
        $reason = match (true) {
            $e->reason === 'map_url_invalid' && $hosts !== '' => 'map_url_hosts',
            $e->reason === 'coordinates_invalid' => str_ends_with($e->field, '.lat') ? 'lat_missing' : 'lng_missing',
            in_array($e->reason, ['choice_invalid', 'text_required', 'text_invalid', 'default_required', 'phone_invalid', 'email_invalid', 'link_invalid', 'year_invalid', 'url_invalid',
                'title_required', 'area_invalid', 'map_url_invalid', 'map_query_invalid', 'lat_invalid', 'lng_invalid', 'image_invalid'], true) => $e->reason,
            default => 'other',
        };

        return __('admin.chrome.err.'.$reason, [
            'max' => match (true) {
                $reason === 'map_query_invalid' => BranchList::MAX_MAP_QUERY,
                $top => StorefrontChrome::MAX_TOP_BAR_TEXT,
                default => StorefrontChrome::MAX_FOOTER_TEXT,
            },
            'year' => SetSiteChrome::thisYear(),
            'hosts' => $hosts,
            'lang' => Locales::label(app(SiteLocale::class)->default()),
        ]);
    }

    private function place(string $list, string $id): ?int
    {
        if ($this->failed || ! in_array($list, ['top', 'branches'], true)) {
            return null;
        }
        $i = array_search($id, $this->order[$list], true);

        return is_int($i) ? $i : null;
    }

    /**
     * A row's fields: as it was read, or a new row's.
     *
     * @return array<string, mixed>
     */
    private function shape(string $list, string $id): array
    {
        $loaded = $this->loadedRow($list, $id);
        if ($loaded !== null) {
            return $loaded;
        }
        $locales = app(SiteLocale::class);
        if ($list === 'branches') {
            return SiteChromeDraft::branchRow([], $locales->enabled(), [])['row'];
        }

        // the board's new item: the phone number of the company information, on every screen
        return SiteChromeDraft::topRows([['kind' => 'phone', 'sync' => true]], $locales->enabled(), $locales->default())[0];
    }

    /** The form comes from the browser: only its own rows, fields and choices stay. */
    private function clean(): void
    {
        $header = SiteChromeDraft::clean($this->header, ['sticky' => true, 'text_size' => false, 'mobile_corner' => '']);
        if (! in_array($header['mobile_corner'], SiteChromeDraft::CORNERS, true)) {
            $header['mobile_corner'] = Cast::arr($this->loaded['header'] ?? null)['mobile_corner'] ?? 'call';
        }
        $this->header = $header;
        $this->footer = SiteChromeDraft::clean($this->footer, self::fields($this->loaded['footer'] ?? null));

        $top = [];
        foreach ($this->order['top'] as $id) {
            $shape = $this->shape('top', $id);
            $row = SiteChromeDraft::clean($this->top[$id] ?? null, $shape);
            foreach (['kind' => SiteChromeDraft::KINDS, 'show' => array_keys(SiteChromeDraft::SHOWS), 'sync' => ['0', '1']] as $field => $choices) {
                $row[$field] = in_array($row[$field], $choices, true) ? $row[$field] : $shape[$field];
            }
            if ($row['sync'] === '1' && $row['kind'] !== 'link') {
                // «Thông tin chung»: its own words and number are not on the screen, so what was typed there
                // is let go; the stored ones stay while the kind does
                $same = $row['kind'] === $shape['kind'];
                $row['text'] = $same ? $shape['text'] : array_map(static fn (): string => '', Cast::arr($shape['text']));
                $row['value'] = $same ? $shape['value'] : '';
            }
            $top[$id] = $row;
        }
        $this->top = $top;

        $branches = [];
        foreach ($this->order['branches'] as $id) {
            $branches[$id] = SiteChromeDraft::clean($this->branches[$id] ?? null, $this->shape('branches', $id));
        }
        $this->branches = $branches;
    }

    private function kindLabel(string $kind): string
    {
        return in_array($kind, SiteChromeDraft::KINDS, true) ? __('admin.chrome.kind.'.$kind) : __('admin.chrome.kind.other');
    }

    /** @param  array<string, mixed>  $row */
    private function branchName(array $row): string
    {
        $name = SiteChromeDraft::current($row['title'] ?? null, $this->locale, app(SiteLocale::class)->default());

        return $name !== '' ? $name : __('admin.chrome.br_unnamed');
    }

    private function allowed(): bool
    {
        $user = auth()->user();

        return $user instanceof User && Gate::allows('settings.manage') && app(PlatformAccess::class)->isSuperAdmin($user);
    }
}
