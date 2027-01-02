<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Settings;

use App\Modules\Admin\Livewire\Concerns\ShowsSettingsToast;
use App\Modules\Admin\Livewire\Concerns\WithMediaLibraryPicker;
use App\Modules\Admin\Support\LangBar;
use App\Modules\Admin\Support\Locales;
use App\Modules\Admin\Support\Settings\BranchList;
use App\Modules\Admin\Support\Settings\PlaceDraft;
use App\Modules\Admin\Support\Settings\SetPlaces;
use App\Modules\Admin\Support\Settings\SetSiteChrome;
use App\Modules\Admin\Support\Settings\SettingsChangeRejected;
use App\Modules\Admin\Support\Settings\SiteChromeDraft;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Media\Models\Media;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteIdentity;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Theme\Chrome\SitePlaces;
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
 * «Địa điểm & chi nhánh» (board c-dau-trang-chan-trang), a screen of its own under «Thông tin chung»: the
 * website's offices, shops, warehouses and factories other than the head office, which the footer, the map
 * blocks and the contact page read. The form is a draft (PlaceDraft reads and writes it); «Lưu» sends the whole
 * list to SetPlaces, and only when it differs from what the page opened with.
 *
 * A row is named by an id of this visit («b3»), whose order and whose key in the stored list are kept in
 * locked properties: the browser fills in fields, the actions move, add and remove. A picture is held by its
 * library key, never by its row id. One row at a time is open, and only its fields are drawn. The page carries
 * the words of the open row and of the changed ones alone; every other row is read from the stored list when it
 * is drawn, so what goes back and forth stays as small with two hundred places as with two. Changed rows do add up,
 * and a request over the server's limit would be refused, «Lưu» too: past MAX_DRAFT no further row opens before a save,
 * but for one the save is refused for.
 */
#[Layout('admin::layouts.app')]
final class Places extends Component
{
    use ShowsSettingsToast;
    use WithMediaLibraryPicker;

    /** From this many places on, a box above the list finds one. */
    public const int SEARCH_ABOVE = 8;

    /** Characters of changed rows a visit may hold unsaved: well within one request (livewire.payload.max_size, 1 MB), with room for the last row opened. */
    public const int MAX_DRAFT = 600_000;

    /** @var array<string, array<string, mixed>> row id => PlaceDraft::row(), of the open row and the changed ones */
    public array $places = [];

    /** @var list<string> the row ids, in the order shown */
    #[Locked]
    public array $order = [];

    /** @var array<string, string> row id => its key in the stored list; a new row has none */
    #[Locked]
    public array $origin = [];

    /** @var array<string, string> row id => the library key of its picture, of the rows in $places */
    #[Locked]
    public array $images = [];

    /** @var array<string, mixed> the order as the page opened; the rows in $places and their pictures as they were read */
    #[Locked]
    public array $loaded = [];

    /** The stored list's fingerprint when the page opened. */
    #[Locked]
    public string $seen = '';

    #[Locked]
    public int $nextRow = 0;

    /** The row whose fields are shown. */
    #[Locked]
    public string $open = '';

    /** The row whose coordinates were asked for by hand. */
    #[Locked]
    public string $byHand = '';

    /** The language whose words are being edited. */
    #[Locked]
    public string $locale = '';

    #[Locked]
    public string $imageFor = '';

    #[Locked]
    public bool $failed = false;

    /** @var array<string, array<array-key, mixed>>|null the stored places by key, read once per request */
    private ?array $byKey = null;

    /** «HH:MM» of the last save in this visit. */
    #[Locked]
    public string $savedAt = '';

    public function boot(): void
    {
        // The livewire/update endpoint bypasses route middleware: the route's own check again, before
        // anything a later request sends, the fields included.
        abort_unless(Gate::allows('settings.manage'), 403);
    }

    public function mount(): void
    {
        $this->load();
    }

    /** The field just left is checked. */
    public function updated(string $name): void
    {
        if ($this->failed || preg_match('/\Aplaces(\.|\z)/', $name) !== 1) {
            return;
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

    /** The pencil of a row: its fields open, or close when they are. */
    #[Authorize('settings.manage')]
    public function toggle(string $id): void
    {
        if ($this->place($id) !== null) {
            $this->openRow($this->open === $id ? '' : $id);
        }
    }

    #[Authorize('settings.manage')]
    public function close(): void
    {
        $this->open = '';
    }

    #[Authorize('settings.manage')]
    public function add(): void
    {
        if ($this->failed || count($this->order) >= BranchList::MAX_ITEMS) {
            return;
        }
        if ($this->draftIsFull()) {
            return;
        }
        $id = 'b'.$this->nextRow++;
        $this->places[$id] = $this->shape($id);
        $this->order[] = $id;
        $this->open = $id;
        $this->byHand = '';
        $this->dismissToast();
        $this->dispatch('places-added', ids: ["pl-{$id}-title"]);
    }

    /** One place up (-1) or down (+1). */
    #[Authorize('settings.manage')]
    public function move(string $id, int $step): void
    {
        $i = $this->place($id);
        if ($i === null || ! in_array($step, [-1, 1], true) || ! isset($this->order[$i + $step])) {
            return;
        }
        $ids = $this->order;
        [$ids[$i], $ids[$i + $step]] = [$ids[$i + $step], $ids[$i]];
        $this->order = array_values($ids);
        $this->undo = null;   // the place it would come back to has moved
        // the row moved on the page, which takes the focus away; at an end its button is off: the other one
        $this->dispatch('places-focus', ids: $step < 0 ? ["pl-{$id}-up", "pl-{$id}-down"] : ["pl-{$id}-down", "pl-{$id}-up"]);
    }

    #[Authorize('settings.manage')]
    public function remove(string $id): void
    {
        $i = $this->place($id);
        if ($i === null) {
            return;
        }
        $this->clean();
        $row = $this->places[$id] ?? null;
        $name = $this->nameOf($this->rowOf($id) ?? []);
        $this->order = array_values(array_diff($this->order, [$id]));
        unset($this->places[$id]);
        if ($this->open === $id) {
            $this->open = '';
        }
        $this->resetErrorBag('places');
        foreach ($this->errorKeys() as $key) {
            if (str_starts_with($key, "places.{$id}.") || $key === "places.{$id}") {
                $this->resetErrorBag($key);
            }
        }
        $this->notify(__('admin.places.removed', ['name' => $name]));
        $this->undo = ['id' => $id, 'at' => $i, 'row' => $row];
        $next = $this->order[$i] ?? $this->order[$i - 1] ?? null;
        $this->dispatch('places-focus', ids: $next === null ? ['pl-add'] : ["pl-{$next}-edit", 'pl-add']);
    }

    /** «Hoàn tác» on the message of a removed row. */
    #[Authorize('settings.manage')]
    public function undoRemove(): void
    {
        $undo = $this->undo;
        $this->dismissToast();
        $id = Cast::string($undo['id'] ?? null);
        if ($undo === null || $id === '' || in_array($id, $this->order, true) || count($this->order) >= BranchList::MAX_ITEMS) {
            return;
        }
        if (is_array($undo['row'] ?? null)) {   // one nobody had opened is still as it is stored
            $this->places[$id] = SiteChromeDraft::clean($undo['row'], $this->shape($id));
        }
        $ids = $this->order;
        array_splice($ids, max(0, Cast::int($undo['at'] ?? null)), 0, [$id]);
        $this->order = $ids;
        // like an added one: its row is a new one on the page, and its name may no longer be what was searched
        $this->dispatch('places-added', ids: ["pl-{$id}-edit"]);
    }

    /** «Nhập toạ độ bằng tay»: latitude and longitude of the open row. */
    #[Authorize('settings.manage')]
    public function typeCoordinates(string $id): void
    {
        if ($this->place($id) !== null) {
            $this->byHand = $id;
            $this->dispatch('places-focus', ids: ["pl-{$id}-lat"]);
        }
    }

    #[Authorize('settings.manage')]
    public function chooseImage(string $id): void
    {
        if ($this->place($id) === null) {
            return;
        }
        $this->imageFor = $id;
        $this->openImagePicker('single');
    }

    protected function pickedSingleImage(Media $media): void
    {
        $id = $this->imageFor;
        if ($this->place($id) === null || ! $this->bringRow($id)) {   // another row may have been opened while the library was
            return;
        }
        $this->resetErrorBag("places.{$id}.image_media_id");
        if (! str_starts_with((string) $media->mime, 'image/')) {
            $this->addError("places.{$id}.image_media_id", __('admin.places.err.image_invalid'));

            return;
        }
        $this->images[$id] = (string) $media->storage_key;
    }

    /** «Xem lỗi đầu tiên» while no field in error is on the page: its row opens. */
    #[Authorize('settings.manage')]
    public function showError(): void
    {
        foreach ($this->order as $id) {
            foreach ($this->errorKeys() as $key) {
                if (str_starts_with($key, "places.{$id}.")) {
                    $this->openRow($id, toMend: true);
                    $this->showLanguageOf($key);
                    $this->dispatch('places-first-error', asked: true);

                    return;
                }
            }
        }
    }

    #[Authorize('settings.manage')]
    public function save(): bool
    {
        if ($this->failed) {
            return false;
        }
        $this->clean();
        $this->resetErrorBag();
        if ($this->changeCount() === 0) {
            return true;
        }
        $items = $this->items();
        if ($items === null) {
            $this->notify(__('admin.places.err.conflict'), 'error');

            return false;
        }
        $problems = $this->accepted($items) ? [] : $this->problems($items);
        if ($problems !== []) {
            return $this->refuse($problems);
        }

        try {
            app(SetPlaces::class)->handle(array_values($items), $this->seen);
        } catch (SettingsChangeRejected $e) {
            if (in_array($e->reason, ['conflict', 'busy'], true)) {
                $this->notify(__($e->reason === 'busy' ? 'admin.settings.busy' : 'admin.places.err.conflict'), 'error');

                return false;
            }

            return $this->refuse([$this->fieldOf($e->field) => $this->message($e)]);
        }

        $open = (int) array_search($this->open, $this->order, true);
        $keep = $this->open !== '';
        $this->load();
        $this->openRow($keep ? ($this->order[$open] ?? '') : '');
        $this->savedAt = app(SiteTime::class)->now()->format('H:i');
        $this->notify(__('admin.places.toast_saved'));

        return true;
    }

    /** Back to the places as they are stored now. */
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
        $locales = app(SiteLocale::class);
        $business = [];
        if (! $this->failed) {
            $this->clean();
            $business = app(SiteIdentity::class)->for($this->locale) ?? [];
        }
        // a place may say the head office's address in the main language alone
        $offices = [$this->locale => $business];
        if (! $this->failed && $this->locale !== $locales->default()) {
            $offices[$locales->default()] = app(SiteIdentity::class)->for($locales->default()) ?? [];
        }
        $phone = Cast::string($business['hotline'] ?? null) ?: Cast::string($business['phone'] ?? null);
        $address = Cast::string($business['address'] ?? null);
        // a name without an address names nothing
        $named = $address !== '' ? Cast::string($business['address_label'] ?? null) : '';

        $view = view('admin::livewire.settings.places', [
            'changes' => $this->failed ? 0 : $this->changeCount(),
            'langBar' => $this->failed ? [] : $this->langBar(),
            'defaultLocale' => $locales->default(),
            'mapHosts' => implode(', ', Cast::strings(config('cms.map_hosts'))),
            'sitePhone' => $phone,
            'headOffice' => ['title' => $named ?: Cast::string(__('storefront.head_office', [], $this->locale)), 'address' => $address, 'phone' => $phone],
            'canPick' => Gate::allows('media.view'),
            'wrongLocales' => $this->wrongLocales(...),
            'rowOf' => $this->rowOf(...),
            'sameAsOffice' => static fn (array $row): bool => array_any($offices, static fn (array $office, string $locale): bool => SitePlaces::isHeadOffice(
                SiteChromeDraft::current($row['address'] ?? null, $locale, $locales->default()), SiteChromeDraft::current($row['locality'] ?? null, $locale, $locales->default()), $office,
            )),
            // the classic footer lists no place: nothing here may say that it does
            'inFooter' => ! $this->failed && StorefrontChrome::hasFooter(app(SettingsRepository::class)->get('storefront', 'footer')),
        ]);
        $view->title(__('admin.places.title'));

        return $view;
    }

    /** Read the stored list into the form; a failed read leaves the error card. */
    private function load(): void
    {
        $this->resetErrorBag();
        $this->savedAt = $this->open = $this->byHand = $this->imageFor = '';
        $locales = app(SiteLocale::class);
        $this->byKey = null;
        try {
            // a savepoint inside the request's tenancy transaction: a failed read leaves it usable
            [$stored, $codes, $default] = DB::transaction(fn (): array => [$this->stored(), $locales->enabled(), $locales->default()]);
        } catch (QueryException $e) {
            report($e);
            $this->failed = true;

            return;
        }

        $this->failed = false;
        if (! in_array($this->locale, $codes, true)) {
            $this->locale = $default;
        }
        $this->places = $this->order = $this->origin = $this->images = [];
        foreach (array_keys($this->byKey()) as $key) {
            $id = 'b'.$this->nextRow++;
            $this->order[] = $id;
            $this->origin[$id] = $key;
        }
        $this->seen = SetSiteChrome::fingerprint($stored);
        $this->loaded = ['places' => [], 'order' => $this->order, 'images' => []];
    }

    /** One row open, or none (''); its words come to the page, to be changed. */
    private function openRow(string $id, bool $toMend = false): void
    {
        $this->byHand = '';
        if ($id === '' || $this->bringRow($id, $toMend)) {
            $this->open = $id;
        }
    }

    /**
     * The words of a row come to the page, to be changed; false when they cannot, and a message says why. A row
     * that keeps the save from going through ($toMend) always comes: «save first» would be no way out of it.
     */
    private function bringRow(string $id, bool $toMend = false): bool
    {
        if (! isset($this->places[$id])) {
            if (! $toMend && $this->draftIsFull()) {
                return false;
            }
            $row = $this->rowOf($id);
            if ($row === null) {   // somebody took it off the list meanwhile
                $this->notify(__('admin.places.err.conflict'), 'error');

                return false;
            }
            $loaded = $this->loaded;
            $this->places[$id] = $row;
            $loaded['places'] = [$id => $row] + Cast::arr($loaded['places']);
            $picture = $this->byKey()[$this->origin[$id] ?? '']['image_media_id'] ?? null;
            $media = is_int($picture) ? Media::withTrashed()->whereKey($picture)->pictures()->first(['id', 'storage_key']) : null;
            if ($media !== null) {
                $this->images[$id] = $media->storage_key;
                $loaded['images'] = [$id => $media->storage_key] + Cast::arr($loaded['images']);
            }
            $this->loaded = $loaded;
        }

        return true;
    }

    private function draftIsFull(): bool
    {
        $this->clean();
        if (strlen((string) json_encode([$this->places, $this->loaded])) <= self::MAX_DRAFT) {
            return false;
        }
        $this->notify(__('admin.places.err.save_first'), 'error');

        return true;
    }

    /**
     * A row as the page shows it: with the changes of this visit, else as it is stored. Null for one that is no
     * longer in the stored list.
     *
     * @return array<string, mixed>|null
     */
    private function rowOf(string $id): ?array
    {
        $row = $this->places[$id] ?? null;

        return is_array($row) ? $row : $this->loadedRow($id);
    }

    /** @return array<string, array<array-key, mixed>> the stored places by key, each key a place's own (StorefrontChrome::keyed) */
    private function byKey(): array
    {
        if ($this->byKey === null) {
            $this->byKey = [];
            foreach (StorefrontChrome::keyed($this->stored()) as $item) {
                if (is_array($item)) {
                    $this->byKey[Cast::string($item['key'] ?? null)] = $item;
                }
            }
        }

        return $this->byKey;
    }

    /** @return list<mixed> the list as stored now */
    private function stored(): array
    {
        return array_values(Cast::arr(app(SettingsRepository::class)->get('storefront', 'footer')['factories'] ?? null));
    }

    /** How many places differ from what the page opened with; a new order alone counts as one. */
    private function changeCount(): int
    {
        $was = Cast::strings($this->loaded['order'] ?? null);
        $count = count(array_diff($was, $this->order));
        foreach (array_intersect($this->order, array_keys($this->places)) as $id) {
            $count += $this->untouched($id) ? 0 : 1;
        }

        return $count > 0 || $was === $this->order ? $count : 1;
    }

    /** Whether a row in $places still says what it said when it was read. */
    private function untouched(string $id): bool
    {
        return isset($this->origin[$id]) && SiteChromeDraft::same($this->places[$id] ?? null, $this->loadedRow($id))
            && ($this->images[$id] ?? '') === (Cast::arr($this->loaded['images'] ?? null)[$id] ?? '');
    }

    /**
     * The list a save would store, by row id; null when the stored one is no longer the one the page opened with, or
     * a row of it cannot be found there any more.
     *
     * @return array<string, array<string, mixed>>|null
     */
    private function items(): ?array
    {
        if (SetSiteChrome::fingerprint($this->stored()) !== $this->seen) {
            return null;
        }
        $stored = $this->byKey();
        $default = app(SiteLocale::class)->default();
        $was = Cast::arr($this->loaded['images'] ?? null);
        $items = [];
        foreach ($this->order as $id) {
            $image = $this->images[$id] ?? '';
            $item = isset($this->origin[$id]) ? $stored[$this->origin[$id]] ?? null : [];
            if ($item === null) {
                return null;   // a page open since before a release that reads the keys another way
            }
            /** @var array<string, mixed> $item */
            $items[$id] = isset($this->places[$id])
                ? PlaceDraft::item($item, $this->places[$id], $this->loadedRow($id), $image !== '' && $image !== ($was[$id] ?? '') ? $image : null, $default)
                : $item;
        }
        // also the keys of the places taken off since the last save: what pointed at one of them must not show a new one
        $taken = array_values(array_unique([...array_map(strval(...), array_keys($stored)), ...array_filter(array_column($items, 'key'), is_string(...))]));
        foreach ($items as $id => $item) {
            if (! isset($this->origin[$id])) {
                $taken[] = $items[$id]['key'] = PlaceDraft::newKey($item['title'] ?? null, $taken, $default);
            }
        }

        return $items;
    }

    /** @param  array<string, array<string, mixed>>  $items */
    private function accepted(array $items): bool
    {
        try {
            BranchList::checked(array_values($items), app(SiteLocale::class)->default());
        } catch (SettingsChangeRejected) {
            return false;
        }

        return true;
    }

    /**
     * Every field in error, by the write's own rules: input name => message.
     *
     * @param  array<string, array<string, mixed>>  $items
     * @return array<string, string>
     */
    private function problems(array $items): array
    {
        $default = app(SiteLocale::class)->default();
        $out = [];
        $try = function (string $id, array $item, ?string $default = null) use (&$out): void {
            try {
                BranchList::checked([$item], $default);
            } catch (SettingsChangeRejected $e) {
                // one item is checked alone, as the list's first: its place is this row's
                $out["places.{$id}".substr($e->field, strlen('factories.0'))] ??= $this->message($e);
            }
        };
        if (count($items) > BranchList::MAX_ITEMS) {
            $out['places'] = __('admin.places.full', ['max' => BranchList::MAX_ITEMS]);
        }
        foreach ($items as $id => $item) {
            // field by field, so one save names every field to fix; the title is asked for once
            $try($id, ['title' => $item['title'] ?? null], $default);
            foreach ($item as $field => $value) {
                if ($field !== 'title') {
                    $try($id, ['title' => '-'] + (in_array($field, ['lat', 'lng'], true) ? array_intersect_key($item, ['lat' => 1, 'lng' => 1]) : [$field => $value]));
                }
            }
        }

        return $out;
    }

    /**
     * A refused save: the errors, and the first row that has one opened in the language it is about.
     *
     * @param  non-empty-array<string, string>  $problems
     */
    private function refuse(array $problems): false
    {
        foreach ($problems as $field => $message) {
            $this->addError($field, $message);
        }
        $first = array_key_first($problems);
        $id = explode('.', $first)[1] ?? '';
        if ($this->place($id) !== null) {
            $this->openRow($id, toMend: true);
            $this->showLanguageOf($first);
        }
        $this->notify(__('admin.places.toast_invalid', ['count' => count($problems)]), 'error');
        $this->dispatch('places-first-error', asked: true);

        return false;
    }

    /** A field in error is shown in the language its words are wrong in, not in one where they look right. */
    private function showLanguageOf(string $key): void
    {
        [, $id, $field] = [...explode('.', $key), '', ''];
        $wrong = $this->wrongLocales($id, $field);
        if ($wrong !== [] && ! in_array($this->locale, $wrong, true)) {
            $this->locale = $wrong[0];
        }
    }

    /**
     * The languages in which a text of a place is wrong, as its message says it: each one it is too long in,
     * else the main one for a name that is missing. None for a field that has no languages.
     *
     * @return list<string>
     */
    private function wrongLocales(string $id, string $field): array
    {
        if (! in_array($field, PlaceDraft::TEXTS, true)) {
            return [];
        }
        $texts = array_map(static fn (mixed $text): string => trim(Cast::string($text)), Cast::arr(($this->rowOf($id) ?? [])[$field] ?? null));
        $locales = app(SiteLocale::class);
        $long = array_values(array_filter($locales->enabled(), static fn (string $code): bool => mb_strlen($texts[$code] ?? '') > StorefrontChrome::MAX_FOOTER_TEXT));

        return $long === [] && $field === 'title' && ($texts[$locales->default()] ?? '') === '' ? [$locales->default()] : $long;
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
        $field = preg_replace('/\A(places\.[^.]+\.[^.]+).*\z/', '$1', $name) ?? $name;
        $shown = $this->errorKeys();
        // the rows on the page and those that show an error; the others are as they are stored
        $ids = $this->places + array_flip(array_map(static fn (string $key): string => explode('.', $key)[1] ?? '', $shown));
        $problems = $this->problems(array_intersect_key($this->items() ?? [], $ids));
        $this->resetErrorBag();
        foreach ($problems as $key => $message) {
            if ($key === $field || in_array($key, $shown, true)) {
                $this->addError($key, $message);
            }
        }
    }

    /** The input a refusal is about: the write names places in the list, the form row ids. */
    private function fieldOf(string $field): string
    {
        return preg_match('/\Afactories\.(\d+)(.*)\z/', $field, $m) === 1 ? 'places.'.($this->order[(int) $m[1]] ?? '').$m[2] : 'places';
    }

    private function message(SettingsChangeRejected $e): string
    {
        $hosts = implode(', ', Cast::strings(config('cms.map_hosts')));
        $reason = match (true) {
            $e->reason === 'map_url_invalid' && $hosts !== '' => 'map_url_hosts',
            $e->reason === 'coordinates_invalid' => str_ends_with($e->field, '.lat') ? 'lat_missing' : 'lng_missing',
            in_array($e->reason, ['title_required', 'default_required', 'text_invalid', 'phone_invalid', 'area_invalid', 'map_url_invalid',
                'map_query_invalid', 'lat_invalid', 'lng_invalid', 'image_invalid'], true) => $e->reason,
            default => 'other',
        };

        return __('admin.places.err.'.$reason, [
            'max' => $reason === 'map_query_invalid' ? BranchList::MAX_MAP_QUERY : StorefrontChrome::MAX_FOOTER_TEXT,
            'hosts' => $hosts,
            'lang' => Locales::label(app(SiteLocale::class)->default()),
        ]);
    }

    private function place(string $id): ?int
    {
        $i = $this->failed ? false : array_search($id, $this->order, true);

        return is_int($i) ? $i : null;
    }

    /** @return array<string, mixed>|null */
    private function loadedRow(string $id): ?array
    {
        $row = Cast::arr($this->loaded['places'] ?? null)[$id] ?? null;
        if (! is_array($row)) {
            $item = isset($this->origin[$id]) ? $this->byKey()[$this->origin[$id]] ?? null : null;

            return $item === null ? null : PlaceDraft::row($item, app(SiteLocale::class)->enabled(), [])['row'];
        }

        /** @var array<string, mixed> $row */
        return $row;
    }

    /**
     * A row's fields: as it was read, or a new row's.
     *
     * @return array<string, mixed>
     */
    private function shape(string $id): array
    {
        return $this->loadedRow($id) ?? PlaceDraft::row([], app(SiteLocale::class)->enabled(), [])['row'];
    }

    /**
     * The form comes from the browser: only the rows it was given and their fields stay. A row that is closed again
     * and says what it said goes back to being read from the stored list.
     */
    private function clean(): void
    {
        $given = Cast::arr($this->loaded['places'] ?? null);
        $places = [];
        foreach ($this->order as $id) {
            if (isset($given[$id]) || ! isset($this->origin[$id])) {
                $places[$id] = SiteChromeDraft::clean($this->places[$id] ?? null, $this->shape($id));
            }
        }
        $this->places = $places;
        $images = Cast::arr($this->loaded['images'] ?? null);
        foreach (array_keys($places) as $id) {
            if ($id !== $this->open && $this->untouched($id)) {
                unset($this->places[$id], $this->images[$id], $given[$id], $images[$id]);
            }
        }
        $this->loaded['places'] = $given;
        $this->loaded['images'] = $images;
    }

    /** @param  array<string, mixed>  $row */
    private function nameOf(array $row): string
    {
        $name = SiteChromeDraft::current($row['title'] ?? null, $this->locale, app(SiteLocale::class)->default());

        return $name !== '' ? $name : __('admin.places.unnamed');
    }

    /**
     * The shared language bar: how many of the words the places have in any language each language has.
     * Empty while there is no place, or one language.
     *
     * @return list<array{code: string, label: string, kind: string, done: int, total: int, href: string, current: bool, source: bool, public: bool, live: bool}>
     */
    private function langBar(): array
    {
        $locales = app(SiteLocale::class);
        $codes = $locales->enabled();
        if ($this->order === [] || count($codes) < 2) {
            return [];
        }
        $done = array_fill_keys($codes, 0);
        $total = 0;
        foreach ($this->order as $id) {
            $row = $this->rowOf($id) ?? [];
            foreach (PlaceDraft::TEXTS as $field) {
                $texts = array_filter(array_map(static fn (mixed $text): string => trim(Cast::string($text)), Cast::arr($row[$field] ?? null)), static fn (string $text): bool => $text !== '');
                $total += $texts === [] ? 0 : 1;
                foreach (array_keys($texts) as $code) {
                    $done[$code] = ($done[$code] ?? 0) + 1;
                }
            }
        }

        return LangBar::items(array_map(static fn (int $n): array => ['done' => $n, 'mark' => null, 'live' => false], $done),
            $codes, $locales->default(), $locales->public(), $this->locale, $total, static fn (): string => '#');
    }
}
