<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire;

use App\Modules\Admin\Livewire\Concerns\RestoresSettingsSection;
use App\Modules\Admin\Livewire\Concerns\ShowsSettingsToast;
use App\Modules\Admin\Livewire\Concerns\TracksSavedState;
use App\Modules\Admin\Livewire\Concerns\TranslatesContactLabels;
use App\Modules\Admin\Support\Settings\FloatingContactInput;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Catalog\Support\ProductIndexLink;
use App\Modules\Media\Models\Mediable;
use App\Modules\Shared\Support\Cast;
use App\Modules\Storefront\Support\ContactClickStats;
use App\Modules\Storefront\Support\ContactIconImages;
use App\Modules\Storefront\Tracking\ContactEvents;
use App\Modules\Tenancy\Context\SiteIdentity;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\BranchMap;
use App\Modules\Theme\Chrome\ContactIcons;
use App\Modules\Theme\Chrome\FloatingContact;
use App\Modules\Theme\Chrome\SitePlaces;
use App\Modules\Theme\Theming\ThemeResolver;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * "Nút liên hệ nổi": the site's floating contact buttons or phone bottom bar, one site setting
 * (site_settings group `storefront`, key `floating_contact`) that the storefront prints on every
 * page (FloatingContact normalizes it there). The page edits a draft and saves it in one step;
 * values are checked when a field is left and again on save, with the same rules the storefront
 * applies, so what is saved is what the site shows. Hover labels are kept per language
 * ({locale: text}); a language left blank shows the channel's own wording in that language.
 * The preview is the website's own widget (theme::partials.floating-contact with sf-floating.css
 * and the site's colours) in a frame; "Hiệu quả" shows the site's taps of the last 30 days.
 * A channel may draw its own icon picture: the browser uploads it to the site's media library
 * (the library's own upload, with its content sniffing), then useIcon() keeps the picture's ulid
 * in the draft once it is an SVG, PNG or WebP of at most 50 KB of this site's library; the preview shows
 * it at once and save() checks every picture again.
 * «Dịch» fills the blank hover labels of the other languages with the AI (TranslatesContactLabels).
 * Writes are settings.manage-gated like every site-wide settings tab.
 */
#[Layout('admin::layouts.app')]
final class FloatingContactSettings extends Component
{
    use RestoresSettingsSection;
    use ShowsSettingsToast;
    use TracksSavedState;
    use TranslatesContactLabels;

    /** Colours offered for the "Mua hàng" button (`brand` = the site's brand colour). */
    public const array BUY_SWATCHES = ['#f7b84b', 'brand', '#16223f', '#0ab39c', '#f06548', '#ffffff'];

    /** The channels "Dùng số …" can fill from the call channel. */
    public const array REUSE = ['zalo', 'sms', 'whatsapp', 'viber'];

    /** New channels of the site's own take the first colour not yet used. */
    private const array CUSTOM_COLORS = ['#7c3aed', '#0ea5e9', '#f59e0b', '#14b8a6', '#ec4899', '#64748b', '#84cc16', '#1e40af'];

    public bool $enabled = false;

    /**
     * The older `theme` word as loaded: kept while it reads as the chosen layout (a round-button site
     * with the phone bar is combo and stays `vertical` for older code), else the layout's own word.
     */
    #[Locked]
    public string $theme = 'vertical';

    public string $position = 'right';

    public int $offsetX = FloatingContact::DEFAULT_OFFSET_X;

    public int $offsetY = FloatingContact::DEFAULT_OFFSET_Y;

    public bool $buyOn = false;

    /** The phone bar draws the call as a raised button in the middle (default on; it needs the call channel on with a number that passes). */
    public bool $barRaiseCall = true;

    /**
     * The board-style phone bar a content pack may switch on (no control for it in the form yet):
     * kept as stored and written back unchanged, so saving the form never drops it.
     *
     * @var array<string, mixed>
     */
    #[Locked]
    public array $phoneBar = [];

    public string $buyColor = FloatingContact::BUY_COLOR;

    /**
     * The layout (combo, vertical, horizontal), the folding of round buttons on a phone and the bar's
     * tone change only through their actions. Click counting has no control yet (it waits for the
     * measurement tools): kept as stored and written back, so saving the form never drops it.
     */
    #[Locked]
    public string $layout = 'combo';

    #[Locked]
    public bool $dial = true;

    #[Locked]
    public string $barTone = 'auto';

    #[Locked]
    public bool $track = true;

    #[Locked]
    public string $loadedTheme = 'vertical';

    /** The layout as loaded (the stored `layout`, else what the older `theme` and phone bar read as). */
    #[Locked]
    public string $loadedLayout = 'combo';

    /**
     * The site's taps of the last 30 days (total and per channel), read once when the page opens.
     *
     * @var array{total: int, channels: array<string, int>}
     */
    #[Locked]
    public array $stats = ['total' => 0, 'channels' => []];

    /**
     * Whether the site has a product list for "Mua hàng" to open in the language being previewed:
     * without one the switch is kept but the button is shown nowhere on those pages (the preview
     * draws what the site draws in that language). Worked out again when the language changes.
     */
    #[Locked]
    public bool $hasShop = false;

    /** @var list<array{key: string, on: bool, value: string, color: string, icon: string, name: string, tips: array<string, string>, img: string}> */
    public array $channels = [];

    /** @var list<string> the measuring tools the website's pages tell of a tap while $track is on, read once when the page opens */
    #[Locked]
    public array $sendsTo = [];

    /** @var list<string> the measuring tools saved on the website that its pages do not tell, read with $sendsTo */
    #[Locked]
    public array $heldTools = [];

    /** The place «Tích hợp» opens at for more about them, read with $sendsTo: the tool, or with none where one is connected; null (the top, where the reason stands) when the plan holds them. */
    #[Locked]
    public ?string $lookAt = null;

    /** The language whose hover labels are being edited. */
    public string $lang = '';

    public bool $presetMenu = false;

    public function boot(): void
    {
        // Defense-in-depth: the livewire/update endpoint bypasses route middleware, so
        // re-check the site-settings permission on every request (mount + every action).
        abort_unless(Gate::allows('settings.manage'), 403);
    }

    public function mount(): void
    {
        $this->lang = app(SiteLocale::class)->default();
        $this->hasShop = $this->shopIn($this->lang);
        $this->load(app(SettingsRepository::class)->get('storefront', 'floating_contact'));
        $this->rememberSaved();
        $taps = app(ContactClickStats::class)->lastDays(30);
        $this->stats = ['total' => $taps['total'], 'channels' => $taps['channels']];
        ['runs' => $this->sendsTo, 'held' => $this->heldTools, 'look' => $look, 'allowed' => $allowed] = app(ContactEvents::class)->tools();
        $this->lookAt = $allowed ? str_replace('_', '-', $look ?? 'tools-analytics') : null;
    }

    public function toggleEnabled(): void
    {
        $this->enabled = ! $this->enabled;
    }

    public function setLayout(string $layout): void
    {
        if (in_array($layout, FloatingContact::LAYOUTS, true)) {
            $this->layout = $layout;
        }
    }

    public function toggleDial(): void
    {
        $this->dial = ! $this->dial;
    }

    public function setBarTone(string $tone): void
    {
        if (in_array($tone, FloatingContact::BAR_TONES, true)) {
            $this->barTone = $tone;
        }
    }

    /** "Dùng số …": fill an empty number channel (Zalo, SMS, WhatsApp, Viber) with the call channel's number. */
    public function reuseNumber(string $key): void
    {
        $i = $this->indexOf($key);
        $number = $this->reusableNumber();
        if ($i !== null && $number !== null && in_array($key, self::REUSE, true) && trim($this->rows()[$i]['value']) === '') {
            $this->channels[$i]['value'] = $number;
            $this->checkChannel($i);
        }
    }

    /** The call channel's number as typed, when it passes; null otherwise. */
    private function reusableNumber(): ?string
    {
        $phone = collect($this->rows())->firstWhere('key', 'phone');
        $value = $phone === null ? '' : trim($phone['value']);

        return $value !== '' && FloatingContact::clean('phone', $value) !== null ? $value : null;
    }

    public function setPosition(string $position): void
    {
        if (in_array($position, FloatingContact::POSITIONS, true)) {
            $this->position = $position;
        }
    }

    public function setLang(string $locale): void
    {
        if (in_array($locale, $this->locales(), true) && $locale !== $this->lang) {
            $this->lang = $locale;
            $this->hasShop = $this->shopIn($locale);
        }
    }

    public function toggleChannel(string $key): void
    {
        $i = $this->indexOf($key);
        if ($i !== null) {
            $this->channels[$i]['on'] = ! $this->rows()[$i]['on'];
            $this->checkChannel($i);
        }
    }

    /** Move a channel one place up (-1) or down (+1). */
    public function move(string $key, int $step): void
    {
        $i = $this->indexOf($key);
        if ($i === null) {
            return;
        }
        $j = $i + ($step < 0 ? -1 : 1);
        if (! isset($this->channels[$j])) {
            return;
        }
        $channels = $this->channels;
        [$channels[$i], $channels[$j]] = [$channels[$j], $channels[$i]];
        $this->channels = $channels;
        $this->resetErrorBag();
    }

    /** Drag and drop (wire:sort): put the channel at $position. */
    public function sortChannel(string $key, int $position): void
    {
        $i = $this->indexOf($key);
        if ($i === null) {
            return;
        }
        $row = array_splice($this->channels, $i, 1);
        array_splice($this->channels, max(0, min($position, count($this->channels))), 0, $row);
        $this->resetErrorBag();
    }

    public function deleteChannel(string $key): void
    {
        $i = $this->indexOf($key);
        if ($i !== null && ! in_array($key, FloatingContact::CORE, true)) {
            array_splice($this->channels, $i, 1);
            // A built-in channel that had no room when the list was loaded comes back now there is.
            $this->addMissingCore();
            $this->resetErrorBag();
        }
    }

    public function togglePresetMenu(): void
    {
        $this->presetMenu = ! $this->presetMenu;
    }

    public function addPreset(string $key): void
    {
        if (! in_array($key, FloatingContact::PRESETS, true) || $this->indexOf($key) !== null || count($this->channels) >= FloatingContact::MAX_CHANNELS) {
            return;
        }
        $this->channels[] = $this->row($key, true);
        $this->presetMenu = false;
    }

    public function addCustom(): void
    {
        if (count($this->channels) >= FloatingContact::MAX_CHANNELS) {
            return;
        }
        $used = array_map(fn (array $c): string => $c['color'] !== '' ? $c['color'] : strtolower(FloatingContact::CHANNELS[$c['key']]['color'] ?? ''), $this->rows());
        $color = current(array_diff(self::CUSTOM_COLORS, $used)) ?: self::CUSTOM_COLORS[count($this->channels) % count(self::CUSTOM_COLORS)];
        $n = 1;
        while ($this->indexOf('c'.$n) !== null) {
            $n++;
        }
        $this->channels[] = ['key' => 'c'.$n, 'on' => true, 'value' => '', 'color' => $color, 'icon' => 'ri-global-line', 'name' => '', 'tips' => [], 'img' => ''];
    }

    /**
     * "Tải biểu tượng riêng": the picture just uploaded to the site's media library becomes the
     * channel's icon, when it is this site's SVG, PNG or WebP of at most 50 KB; otherwise the plain reason.
     */
    #[Authorize('settings.manage')]
    public function useIcon(string $key, string $ulid): void
    {
        $i = $this->indexOf($key);
        if ($i === null) {
            return;
        }
        $problem = Str::isUlid($ulid) ? (app(ContactIconImages::class)->problems([$ulid])[$ulid] ?? null) : 'missing';
        if ($problem !== null) {
            $this->notify(FloatingContactInput::iconMessage($problem), 'error');

            return;
        }
        $this->channels[$i]['img'] = $ulid;
        $this->resetErrorBag("channels.{$i}.img");
        $this->notify(__('admin.fc.ico_used'));
    }

    /** "Dùng mặc định": the channel draws its own glyph again. */
    #[Authorize('settings.manage')]
    public function clearIcon(string $key): void
    {
        $i = $this->indexOf($key);
        if ($i !== null) {
            $this->channels[$i]['img'] = '';
            $this->resetErrorBag("channels.{$i}.img");
        }
    }

    /**
     * The browser refused a file before uploading it (not an SVG, PNG or WebP, larger than 50 KB), the
     * library refused it (its own reason: in its trash, not a type or size it takes, an SVG with more than plain drawing) or the upload
     * failed: the plain message, in the page's own notice. Nothing else changes.
     */
    #[Authorize('settings.manage')]
    public function iconRefused(string $reason): void
    {
        $this->notify(match ($reason) {
            'type', 'unsupported_type' => __('admin.fc.ico_err_type'),
            'size', 'too_large', 'image_too_large' => __('admin.fc.ico_err_size'),
            'in_trash' => __('media.err_in_trash'),
            'svg_refused' => __('media.err_svg_refused'),
            'denied' => __('admin.fc.ico_err_denied'),
            'rejected' => __('admin.fc.ico_err_rejected'),
            default => __('admin.fc.ico_err_upload'),
        }, 'error');
    }

    public function pickIcon(string $key, string $icon): void
    {
        $i = $this->indexOf($key);
        if ($i !== null && FloatingContact::typeOf($key) === 'custom' && in_array($icon, ContactIcons::CUSTOM, true)) {
            $this->channels[$i]['icon'] = $icon;
            $this->resetErrorBag("channels.{$i}.icon");
        }
    }

    /** The raised call button: only while the call channel is on with a number that passes (the switch is off otherwise). */
    public function toggleRaise(): void
    {
        if ($this->raiseUsable()) {
            $this->barRaiseCall = ! $this->barRaiseCall;
        }
    }

    /** Whether a tap is sent on to the site's measuring tools too; it is counted for «Hiệu quả» either way. */
    #[Authorize('settings.manage')]
    public function toggleTrack(): void
    {
        $this->track = ! $this->track;
    }

    public function toggleBuy(): void
    {
        $this->buyOn = ! $this->buyOn;
    }

    public function setBuyColor(string $color): void
    {
        if (in_array($color, self::BUY_SWATCHES, true) || FloatingContact::color($color) !== null) {
            $this->buyColor = $color === 'brand' ? 'brand' : strtolower($color);
        }
    }

    /** A field was left: check that channel's fields now, so the error shows beside it at once. */
    public function updated(string $name): void
    {
        if (preg_match('/\Achannels\.(0|[1-9]\d*)\./', $name, $m) === 1) {
            $this->checkChannel((int) $m[1]);
        }
        $this->dropEditedMarks();
        if ($name === 'lang' && in_array($this->lang, $this->locales(), true)) {
            $this->hasShop = $this->shopIn($this->lang);
        }
        $this->offsetX = FloatingContact::offset($this->offsetX, FloatingContact::MAX_OFFSET_X, FloatingContact::DEFAULT_OFFSET_X);
        $this->offsetY = FloatingContact::offset($this->offsetY, FloatingContact::MAX_OFFSET_Y, FloatingContact::DEFAULT_OFFSET_Y);
    }

    #[Authorize('settings.manage')]
    public function save(): bool
    {
        $this->resetErrorBag();
        $errors = $this->allErrors();
        foreach ($errors as $field => $message) {
            $this->addError($field, $message);
        }
        if ($errors !== []) {
            $bad = count(array_unique(array_map(fn (string $f): string => (string) preg_replace('/\A(channels\.\d+)\..*\z/', '$1', $f), array_keys($errors))));
            $this->notify(__('admin.fc.toast_invalid', ['count' => $bad]), 'error');
            $this->dispatch('fc-first-error');

            return false;
        }

        // The setting and the library's "in use" rows of its icon pictures change together.
        DB::transaction(function (): void {
            $stored = $this->stored();
            app(SettingsRepository::class)->put('storefront', 'floating_contact', $stored);
            $row = SiteSetting::query()->where('group_name', 'storefront')->where('key', 'floating_contact')->value('id');
            FloatingContactInput::syncIconUsage(Cast::int($row), $stored);
        });
        $this->rememberSaved();
        $this->aiLabels = [];
        $this->notify(__('admin.fc.toast_saved'));

        return true;
    }

    /** Back to the saved setting. */
    public function resetChanges(): void
    {
        $this->load(app(SettingsRepository::class)->get('storefront', 'floating_contact'));
        $this->rememberSaved();
        $this->resetErrorBag();
        $this->notify(__('admin.fc.toast_reset'));
    }

    public function render(): View
    {
        $siteLocale = app(SiteLocale::class);
        $locales = $this->locales();
        if (! in_array($this->lang, $locales, true)) {
            $this->lang = $siteLocale->default();
            $this->hasShop = $this->shopIn($this->lang);
        }

        // One cast copy of the rows for the whole render: the view draws from it (never the raw
        // property), and the fingerprint and the preview are built from the same copy.
        $rows = $this->rows();
        $stored = $this->shape($rows);
        // The draft as the site would show it, switched on, in the language being edited; a channel
        // switched on but not filled in yet keeps its place as an unfinished slot (the site never shows it).
        // Each channel's own icon picture, so the preview shows it as soon as it is uploaded (one query, none without one).
        $icons = app(ContactIconImages::class)->for($stored);
        $widget = FloatingContact::widget(['enabled' => true] + $stored, $this->lang, $this->hasShop ? '#' : null, pending: true, images: $icons);

        $view = view('admin::livewire.floating-contact-settings', [
            'rows' => $rows,
            'changes' => $this->unsavedCount($stored),
            'defaultLocale' => $siteLocale->default(),
            'locales' => $locales,
            'publicLocales' => $siteLocale->public(),
            'preview' => $widget,
            'srcdoc' => $widget === null ? null : $this->previewDocument($widget),
            'reuse' => $this->reusableNumber(),
            'icons' => $icons,
            'ai' => $this->aiBar($rows),
            'stamp' => $this->stampText(),
        ]);
        $view->title(__('admin.fc.title'));

        return $view;
    }

    /**
     * The preview frame's page: the website's own partial for the widget, in the language being
     * edited (its words), with sf-floating.css and the site's colours.
     *
     * @param  array<string, mixed>  $widget
     */
    private function previewDocument(array $widget): string
    {
        $was = App::getLocale();
        App::setLocale($this->lang);
        try {
            return view('admin::partials.fc-preview-frame', [
                'floatingContact' => $widget,
                'tokens' => app(ThemeResolver::class)->cssVariables(),
                'lang' => $this->lang,
            ])->render();
        } finally {
            App::setLocale($was);
        }
    }

    /**
     * The draft in the stored shape.
     *
     * @return array<string, mixed>
     */
    public function stored(): array
    {
        return $this->shape($this->rows());
    }

    /**
     * @param  array<int|string, array{key: string, on: bool, value: string, color: string, icon: string, name: string, tips: array<string, string>, img: string}>  $rows
     * @return array<string, mixed>
     */
    private function shape(array $rows): array
    {
        return [
            'enabled' => $this->enabled,
            'theme' => $this->themeToStore(),
            'position' => $this->position,
            'offset_x' => $this->offsetX,
            'offset_y' => $this->offsetY,
            'layout' => $this->layout,
            'dial' => $this->dial,
            'bar_tone' => $this->barTone,
            'track' => $this->track,
            // Only the off state is stored: a setting without the key reads as on.
            ...($this->barRaiseCall ? [] : ['bar_raise_call' => false]),
            'buy' => ['enabled' => $this->buyOn, 'color' => $this->buyColor],
            ...($this->phoneBar === [] ? [] : ['phone_bar' => $this->phoneBar]),
            'channels' => array_map(FloatingContactInput::storedRow(...), $rows),
        ];
    }

    /** The theme exactly as loaded while the layout is the one loaded; else the chosen layout's own word. */
    private function themeToStore(): string
    {
        return $this->layout === $this->loadedLayout ? $this->loadedTheme : FloatingContact::legacyTheme($this->layout);
    }

    /**
     * The channel rows cast to their shape, keyed as sent (so `channels.{i}` still names the row):
     * a tampered request can put any type in a row, or a string for a whole row, and the draft is
     * fingerprinted, previewed and drawn on every render — save() then refuses it with the plain
     * message. Everything that reads a row goes through this copy, never the raw property.
     *
     * @return array<int|string, array{key: string, on: bool, value: string, color: string, icon: string, name: string, tips: array<string, string>, img: string}>
     */
    private function rows(): array
    {
        return array_map(FloatingContactInput::castRow(...), $this->sent());
    }

    /** @return list<string> */
    private function locales(): array
    {
        $enabled = app(SiteLocale::class)->enabled();

        return $enabled !== [] ? $enabled : [app(SiteLocale::class)->default()];
    }

    /** @param  array<string, mixed>|null  $raw */
    private function load(?array $raw): void
    {
        // the AI's labels go with the draft, and so does a run still filling it
        $this->aiLabels = [];
        $this->aiRun = null;
        if ($raw === null) {
            $this->loadDefaults();

            return;
        }

        $this->enabled = ($raw['enabled'] ?? false) === true;
        $this->theme = in_array($raw['theme'] ?? null, FloatingContact::THEMES, true) ? Cast::string($raw['theme']) : 'vertical';
        $this->position = in_array($raw['position'] ?? null, FloatingContact::POSITIONS, true) ? Cast::string($raw['position']) : 'right';
        $this->offsetX = FloatingContact::offset($raw['offset_x'] ?? null, FloatingContact::MAX_OFFSET_X, FloatingContact::DEFAULT_OFFSET_X);
        $this->offsetY = FloatingContact::offset($raw['offset_y'] ?? null, FloatingContact::MAX_OFFSET_Y, FloatingContact::DEFAULT_OFFSET_Y);
        $this->phoneBar = isset($raw['phone_bar']) ? FloatingContactInput::storedPhoneBar($raw['phone_bar'], $this->locales()) : [];
        $this->layout = FloatingContact::layout($raw);
        $this->dial = FloatingContact::dial($raw);
        $this->barTone = FloatingContact::barTone($raw);
        $this->track = FloatingContact::track($raw);
        $this->barRaiseCall = FloatingContact::raiseCall($raw);
        $this->loadedTheme = $this->theme;
        $this->loadedLayout = $this->layout;
        $buy = Cast::arr($raw['buy'] ?? null);
        $this->buyOn = ($buy['enabled'] ?? false) === true;
        $color = Cast::string($buy['color'] ?? null);
        $this->buyColor = in_array($color, self::BUY_SWATCHES, true) || FloatingContact::color($color) !== null ? $color : FloatingContact::BUY_COLOR;

        $this->channels = [];
        $seen = [];
        $locales = $this->locales();
        foreach (array_slice(array_values(Cast::arr($raw['channels'] ?? null)), 0, FloatingContact::MAX_CHANNELS) as $c) {
            $c = Cast::arr($c);
            $key = Cast::string($c['key'] ?? null);
            if (FloatingContact::typeOf($key) === null || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $tips = [];
            // Labels of a language the site no longer has are dropped: they cannot be edited, and
            // keeping them would make every save look tampered with.
            foreach (Cast::arr($c['tips'] ?? null) as $lc => $tip) {
                if (is_string($tip) && in_array((string) $lc, $locales, true)) {
                    $tips[(string) $lc] = $tip;
                }
            }
            $this->channels[] = [
                'key' => $key,
                'on' => ($c['on'] ?? false) === true,
                'value' => Cast::string($c['value'] ?? null),
                'color' => FloatingContact::color($c['color'] ?? null) ?? '',
                // An icon no longer offered becomes the default one, which is what the site draws
                // for it anyway: kept, it would block the save of a row that may be folded away.
                'icon' => in_array($c['icon'] ?? null, ContactIcons::CUSTOM, true) ? Cast::string($c['icon']) : 'ri-global-line',
                'name' => Cast::string($c['name'] ?? null),
                'tips' => $tips,
                'img' => is_string($c['img'] ?? null) && Str::isUlid($c['img']) ? $c['img'] : '',
            ];
        }
        // A picture no longer in the library (removed since) is dropped from the draft: the site already
        // draws the glyph for it, and keeping it would block the next save. One query, none without one.
        $gone = app(ContactIconImages::class)->problems(array_values(array_filter(array_column($this->channels, 'img'))));
        foreach ($this->channels as $n => $row) {
            if ($row['img'] !== '' && isset($gone[$row['img']])) {
                $this->channels[$n]['img'] = '';
            }
        }
        $this->addMissingCore();
    }

    /**
     * The built-in channels are always listed (switched off when missing), so they can be turned on;
     * one that would push the list past the most a site keeps waits until a channel is removed.
     */
    private function addMissingCore(): void
    {
        foreach (FloatingContact::coreToAdd(array_column($this->rows(), 'key')) as $key) {
            $this->channels[] = $this->row($key, false);
        }
    }

    /** Whether the raised call can apply: the call channel is on and its number passes. */
    private function raiseUsable(): bool
    {
        foreach ($this->rows() as $row) {
            if ($row['key'] === 'phone') {
                return $row['on'] && FloatingContact::clean('phone', $row['value']) !== null;
            }
        }

        return false;
    }

    /**
     * The directions link of the site's first branch or factory that has one, read as the footer and the branch
     * map read them (titled items, the allowed map hosts): its own map link, else a route planner to its
     * coordinates or map search text. The head office comes last, for a site whose list has none; '' when it has no
     * street either. A link longer than a channel may hold (FloatingContact::MAX_VALUE) is passed over.
     *
     * @param  array<array-key, mixed>  $brand  SiteIdentity::for() in the default language
     */
    private function firstBranchMapLink(array $brand): string
    {
        $locale = app(SiteLocale::class)->default();
        /** @var list<string> $mapHosts */
        $mapHosts = config('cms.map_hosts', []);
        $footer = app(SettingsRepository::class)->get('storefront', 'footer');
        foreach ([...SitePlaces::of($footer, $brand, 'all', $locale, $locale, $mapHosts), ...SitePlaces::of($footer, $brand, 'hq', $locale, $locale)] as $branch) {
            $candidate = $branch['map_url'] ?? (BranchMap::urls(['map_query' => $branch['map_query'], 'lat' => $branch['lat'], 'lng' => $branch['lng'], 'approximate' => $branch['approximate']], $locale)['dir'] ?? null);
            $link = FloatingContact::clean(FloatingContact::CHANNELS['maps']['type'], $candidate);
            if ($link !== null) {
                return $link;
            }
        }

        return '';
    }

    /**
     * A first visit: off, combo (round buttons on a computer, the bottom bar on a phone), the call, Zalo, Messenger and email channels ready, SMS off; the site's
     * own phone (a mobile, landline or hotline) fills the call channel, Zalo only when it is a
     * mobile, and the site's email the email channel.
     */
    private function loadDefaults(): void
    {
        $brand = app(SiteIdentity::class)->for(app(SiteLocale::class)->default()) ?? [];
        $phone = FloatingContact::clean('phone', Cast::string($brand['phone'] ?? null)) ?? '';
        $zalo = FloatingContact::clean('zalo', Cast::string($brand['phone'] ?? null)) ?? '';
        $email = FloatingContact::clean('email', Cast::string($brand['email'] ?? null)) ?? '';

        $this->enabled = false;
        $this->theme = 'horizontal';
        $this->position = 'right';
        $this->offsetX = FloatingContact::DEFAULT_OFFSET_X;
        $this->offsetY = FloatingContact::DEFAULT_OFFSET_Y;
        $this->buyOn = false;
        $this->barRaiseCall = true;
        $this->buyColor = FloatingContact::BUY_COLOR;
        $this->phoneBar = [];
        $this->layout = 'combo';
        $this->dial = true;
        $this->barTone = 'auto';
        $this->track = true;
        $this->loadedTheme = 'horizontal';
        $this->loadedLayout = 'combo';
        $this->channels = [];
        foreach (FloatingContact::CORE as $key) {
            $row = $this->row($key, in_array($key, FloatingContact::ON_BY_DEFAULT, true));
            $row['value'] = match ($key) {
                'phone' => $phone,
                'zalo' => $zalo,
                'email' => $email,
                'maps' => $this->firstBranchMapLink($brand),
                default => '',
            };
            $this->channels[] = $row;
        }
    }

    /** @return array{key: string, on: bool, value: string, color: string, icon: string, name: string, tips: array<string, string>, img: string} */
    private function row(string $key, bool $on): array
    {
        return ['key' => $key, 'on' => $on, 'value' => '', 'color' => '', 'icon' => '', 'name' => '', 'tips' => [], 'img' => ''];
    }

    private function indexOf(string $key): ?int
    {
        // a row sent back as a non-array has no key of its own: never a target to write into
        foreach ($this->rows() as $i => $c) {
            if ($c['key'] === $key && is_int($i) && is_array($this->channels[$i] ?? null)) {
                return $i;
            }
        }

        return null;
    }

    private function checkChannel(int $i): void
    {
        $this->resetErrorBag(["channels.{$i}.value", "channels.{$i}.icon", "channels.{$i}.name", "channels.{$i}.color", "channels.{$i}.tips", "channels.{$i}.img"]);
        foreach ($this->channelErrors($i) as $field => $message) {
            $this->addError($field, $message);
        }
    }

    /**
     * Every problem of the draft, field → plain message. A channel that is switched on and has a
     * value must pass its type's check; values (on or off), names and labels are capped; anything else (an unknown or
     * repeated channel, a value no control can produce) means the page was tampered with.
     *
     * @return array<string, string>
     */
    private function allErrors(): array
    {
        $errors = [];
        $tampered = ! in_array($this->theme, FloatingContact::THEMES, true)
            || ! in_array($this->layout, FloatingContact::LAYOUTS, true)
            || ! in_array($this->barTone, FloatingContact::BAR_TONES, true)
            || ! in_array($this->position, FloatingContact::POSITIONS, true)
            || FloatingContact::offset($this->offsetX, FloatingContact::MAX_OFFSET_X, -1) === -1
            || FloatingContact::offset($this->offsetY, FloatingContact::MAX_OFFSET_Y, -1) === -1
            || ! (in_array($this->buyColor, self::BUY_SWATCHES, true) || FloatingContact::color($this->buyColor) !== null)
            || count($this->channels) > FloatingContact::MAX_CHANNELS;

        $keys = [];
        $pictures = [];
        foreach ($this->sent() as $i => $c) {
            if (! is_array($c) || ! is_string($c['key'] ?? null) || FloatingContact::typeOf($c['key']) === null || isset($keys[$c['key']])
                || ! is_bool($c['on'] ?? null) || ! is_string($c['value'] ?? null) || ! is_string($c['color'] ?? null)
                || ! is_string($c['icon'] ?? null) || ! is_string($c['name'] ?? null) || ! is_array($c['tips'] ?? null)
                || ! is_string($c['img'] ?? null)) {
                $tampered = true;

                continue;
            }
            $keys[$c['key']] = true;
            $errors += $this->channelErrors($i);
            if ($c['img'] !== '') {
                $pictures[$i] = $c['img'];
            }
        }
        // Each channel's own icon picture, all checked in one query: this site's library, SVG, PNG or WebP, ≤ 50 KB.
        $problems = app(ContactIconImages::class)->problems(array_values(array_filter($pictures, Str::isUlid(...))));
        foreach ($pictures as $i => $ulid) {
            $problem = Str::isUlid($ulid) ? ($problems[$ulid] ?? null) : 'missing';
            if ($problem !== null) {
                $errors["channels.{$i}.img"] = FloatingContactInput::iconMessage($problem);
            }
        }
        // A built-in channel is always in the list, except one the full list had no room for.
        $tampered = $tampered || FloatingContact::coreToAdd(array_keys($keys)) !== [];

        if ($tampered) {
            $errors['channels'] = __('admin.fc.err_tampered');
        }

        return $errors;
    }

    /**
     * The channel rows as the browser sent them: a tampered request can put anything there, so
     * the checks below test every field's type instead of trusting the property's shape.
     *
     * @return array<mixed>
     */
    private function sent(): array
    {
        return $this->channels;
    }

    /** @return array<string, string> */
    private function channelErrors(int $i): array
    {
        $c = $this->sent()[$i] ?? null;
        if (! is_array($c) || ! is_string($c['key'] ?? null) || ! is_string($c['value'] ?? null)) {
            return [];
        }
        $type = FloatingContact::typeOf($c['key']);
        if ($type === null) {
            return [];
        }

        $errors = [];
        $value = trim($c['value']);
        if (mb_strlen($value) > FloatingContact::MAX_VALUE) {
            $errors["channels.{$i}.value"] = __('admin.fc.err_long', ['max' => FloatingContact::MAX_VALUE]);
        } elseif ($value !== '' && ($c['on'] ?? false) === true && FloatingContact::clean($type, $value) === null) {
            $errors["channels.{$i}.value"] = __('admin.fc.err_value', ['how' => __('admin.fc.how.'.$type)]);
        }
        if (is_string($c['color'] ?? null) && $c['color'] !== '' && FloatingContact::color($c['color']) === null) {
            $errors["channels.{$i}.color"] = __('admin.fc.err_color');
        }
        if ($type === 'custom') {
            if (! in_array($c['icon'] ?? null, ContactIcons::CUSTOM, true)) {
                $errors["channels.{$i}.icon"] = __('admin.fc.err_icon');
            }
            if (mb_strlen(trim(Cast::string($c['name'] ?? null))) > FloatingContact::MAX_LABEL) {
                $errors["channels.{$i}.name"] = __('admin.fc.err_long', ['max' => FloatingContact::MAX_LABEL]);
            }
        }
        foreach (is_array($c['tips'] ?? null) ? $c['tips'] : [] as $lc => $tip) {
            if (! in_array($lc, $this->locales(), true) || ! is_string($tip)) {
                $errors["channels.{$i}.tips"] = __('admin.fc.err_tampered');
            } elseif (mb_strlen(trim($tip)) > FloatingContact::MAX_LABEL) {
                $errors["channels.{$i}.tips.{$lc}"] = __('admin.fc.err_long', ['max' => FloatingContact::MAX_LABEL]);
            }
        }

        return $errors;
    }

    private function shopIn(string $locale): bool
    {
        return app(ProductIndexLink::class)->for($locale) !== null;
    }

    /**
     * The setting as it would be saved, for the save bar (each channel row counts on its own).
     *
     * @return array<string, mixed>
     */
    protected function trackedState(): array
    {
        return $this->stored();
    }

    /** @return array<string, list<string>> */
    protected function storedFields(): array
    {
        return [
            'enabled' => ['enabled'],
            'theme' => ['theme', 'loadedTheme'],
            'position' => ['position'],
            'offset_x' => ['offsetX'],
            'offset_y' => ['offsetY'],
            'layout' => ['layout', 'loadedLayout'],
            'dial' => ['dial'],
            'bar_tone' => ['barTone'],
            'track' => ['track'],
            'buy' => ['buyOn', 'buyColor'],
        ];
    }

    protected function loadStored(): void
    {
        $this->load(app(SettingsRepository::class)->get('storefront', 'floating_contact'));
        $this->rememberSaved();
    }

    protected function settingsSection(): string
    {
        return 'floating_contact';
    }

    /**
     * The saved setting back into the page after a reset or its undo, and the library's "in use" rows
     * of the icon pictures made to match: a reset deletes the setting row (its rows would point at
     * nothing), an undo writes a new row (the pictures belong to it again).
     */
    protected function reloadSaved(): void
    {
        $stored = app(SettingsRepository::class)->get('storefront', 'floating_contact');
        $row = SiteSetting::query()->where('group_name', 'storefront')->where('key', 'floating_contact')->value('id');
        if ($row !== null) {
            FloatingContactInput::syncIconUsage(Cast::int($row), $stored);
        } else {
            Mediable::query()->where('mediable_type', 'site_setting')->where('collection', FloatingContactInput::ICON_COLLECTION)
                ->whereNotIn('mediable_id', SiteSetting::query()->select('id'))->delete();
        }
        $this->load($stored);
        $this->rememberSaved();
        $this->resetErrorBag();
    }
}
