<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire;

use App\Modules\Admin\Livewire\Concerns\RestoresSettingsSection;
use App\Modules\Admin\Livewire\Concerns\ShowsSettingsToast;
use App\Modules\Admin\Livewire\Concerns\WithMediaLibraryPicker;
use App\Modules\Admin\Support\Settings\SetBrandColor;
use App\Modules\Admin\Support\Settings\SetBrandImages;
use App\Modules\Admin\Support\Settings\SetDensityMotion;
use App\Modules\Admin\Support\Settings\SetNoticeBar;
use App\Modules\Admin\Support\Settings\SetPhoneMenuStyle;
use App\Modules\Admin\Support\Settings\SettingsChangeRejected;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Services\MediaUrlResolver;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlainText;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteDirectory;
use App\Modules\Tenancy\Context\SiteIdentity;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\StorefrontChrome;
use App\Modules\Theme\Theming\ReadableColor;
use App\Modules\Theme\Theming\ThemeResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * "Giao diện website". First a preview of the website (computer and phone) in the draft brand
 * colour, a picture only; its colours and the ten steps come from ThemeResolver, the storefront's own
 * code. The card "Màu & phông chữ" sets the brand colour ("Màu thương hiệu": a colour picker or a
 * typed code, checked when the field is left; saved through SetBrandColor only when it was changed) and
 * the font pair ("Cặp phông chữ": Inter, Be Vietnam Pro + Inter, Lora + Inter; the preview's name and
 * titles follow the draft), saved through SetDensityMotion like the seeds below.
 *
 * The card "Bố cục & chuyển động" sets the density ("Mật độ": Thoáng, Vừa, Gọn; the preview's spacing
 * follows the draft), the corners ("Kiểu bo góc": Vuông, Bo nhẹ, Bo tròn; the preview's corners follow
 * the draft) and switches the storefront's motion ("Hiệu ứng chuyển động"): three seeds of
 * `theme.tokens`, saved through SetDensityMotion, each only when it was changed. A stored value outside
 * the choices shows as the default and stays as stored until that field is changed.
 *
 * The next card holds the website's logo, its logo on a dark background and its favicon, each one
 * picture from the shared Image library (WithMediaLibraryPicker, which re-checks media.view and only
 * hands over this site's live pictures). A pick is a media key in the draft, counted and discarded
 * like any field, and saved in one step through SetBrandImages, which looks every key up again in
 * the site's media scope: another site's picture, one in the trash or a file that is not a picture
 * is refused under its slot and nothing is written. "Gỡ ảnh" empties a slot (the picture stays in
 * the library).
 *
 * The card "Hiển thị" switches the notice bar at the top of the website on or off ("Hiện thanh thông báo đầu
 * trang", off until chosen) and, while it is on, holds its one line of text per enabled language (the shared
 * language bar switches in place): the `storefront.notice` setting, saved through SetNoticeBar in the same
 * transaction, only the switch and the languages that were changed. Switching it off keeps the texts.
 *
 * A further card, "Đầu trang & menu điện thoại", switches the site search on or off ("Có tìm kiếm": the
 * header's magnifier, the search page and the 404 page's box) and sets the phone menu's tone (Theo đầu
 * trang, Sáng, Tối) and accent colour (Trung tính, Màu thương hiệu): three keys of the `storefront.header`
 * setting, kept in the same draft and saved in the same transaction as the images (SetPhoneMenuStyle).
 * A site without a header setting has no such header to set, so the card is not shown for it.
 *
 * The row above the fields says when the section was last saved and by whom (SettingsStamp, the
 * site profile row) and offers "Khôi phục mặc định": the three images are emptied
 * and the notice bar is switched off, its texts kept (ResetSettingsSection, section `appearance`), with
 * "Hoàn tác" in the message. The share image
 * stays in "Google & mạng xã hội", which this page links to.
 *
 * Every request is settings.manage-gated (boot) and so is every action.
 */
#[Layout('admin::layouts.app')]
final class WebsiteAppearanceSettings extends Component
{
    use RestoresSettingsSection;
    use ShowsSettingsToast;
    use WithMediaLibraryPicker {
        openImagePicker as private openLibrary;
        togglePickerItem as private toggleLibraryItem;
    }

    /** The slots of this page, in the page's order (SiteProfile::IMAGE_COLUMNS keys). */
    public const array SLOTS = ['logo', 'logo_dark', 'favicon'];

    /** The density of a site that has chosen none. */
    private const string DEFAULT_DENSITY = 'normal';

    /** The code shown in the empty code box. */
    public const string EXAMPLE_COLOR = '#1a7f5a';

    /** The phone menu's tone and accent when the header setting does not say. */
    private const string DEFAULT_TONE = 'light';

    private const string DEFAULT_ACCENT = 'neutral';

    /** The card's keys as loaded when the header setting does not say: search on, light tone, neutral accent. */
    private const array DEFAULT_MENU = ['tone' => self::DEFAULT_TONE, 'accent' => self::DEFAULT_ACCENT, 'search' => true];

    /** @var array{logo: string, logo_dark: string, favicon: string} the draft: slot → media key ('' = none) */
    public array $images = ['logo' => '', 'logo_dark' => '', 'favicon' => ''];

    /** The phone menu's tone in the draft: auto, light or dark. */
    public string $tone = self::DEFAULT_TONE;

    /** The phone menu's accent in the draft: neutral or brand. */
    public string $accent = self::DEFAULT_ACCENT;

    /** "Có tìm kiếm" in the draft: the site search is on. */
    public bool $search = true;

    /** @var array{tone: string, accent: string, search: bool} the header card's keys as loaded or last saved */
    #[Locked]
    public array $savedMenu = self::DEFAULT_MENU;

    /** The site has a header setting, so a phone menu to colour (the card is shown only then). */
    #[Locked]
    public bool $hasMenu = false;

    /**
     * The brand colour's text box in the draft. Untyped on purpose: whatever the browser sends is
     * checked, never cast.
     */
    public mixed $brand = '';

    /** The brand colour as loaded or last saved (the default when the site has stored none). */
    #[Locked]
    public string $savedBrand = ThemeResolver::DEFAULT_PRIMARY;

    /** The last good `#rrggbb` of the draft: what the picker, the preview and the swatch show. */
    #[Locked]
    public string $shownBrand = ThemeResolver::DEFAULT_PRIMARY;

    /** The font pair in the draft: inter, bvp or lora. Untyped like the brand colour. */
    public mixed $fonts = ThemeResolver::DEFAULT_FONTS;

    /** The font pair as loaded or last saved. */
    #[Locked]
    public string $savedFonts = ThemeResolver::DEFAULT_FONTS;

    /** The density in the draft. Untyped like the brand colour: what the browser sends is checked. */
    public mixed $density = self::DEFAULT_DENSITY;

    /** "Hiệu ứng chuyển động" in the draft: the storefront's motion is on. Untyped, as above. */
    public mixed $motion = true;

    /** The corners in the draft: square, soft or round. Untyped, as above. */
    public mixed $corners = ThemeResolver::DEFAULT_CORNERS;

    /** The corners as loaded or last saved. */
    #[Locked]
    public string $savedCorners = ThemeResolver::DEFAULT_CORNERS;

    /** The density as loaded or last saved. */
    #[Locked]
    public string $savedDensity = self::DEFAULT_DENSITY;

    /** The motion switch as loaded or last saved. */
    #[Locked]
    public bool $savedMotion = true;

    /** "Hiện thanh thông báo đầu trang" in the draft. Untyped, as above. */
    public mixed $noticeOn = false;

    /** The notice bar's text in the draft, language code → text. Untyped, as above. */
    public mixed $notice = [];

    /** @var array{on: bool, texts: array<string, string>} the notice bar as loaded or last saved */
    #[Locked]
    public array $savedNotice = ['on' => false, 'texts' => []];

    /** The language whose notice text is being edited (set on the server only). */
    #[Locked]
    public string $noticeLang = '';

    /** The slot the Image library was opened for (set on the server only). */
    #[Locked]
    public string $pickerFor = '';

    /** @var array{logo: string, logo_dark: string, favicon: string} the draft as loaded or last saved */
    #[Locked]
    public array $saved = ['logo' => '', 'logo_dark' => '', 'favicon' => ''];

    /**
     * Slots whose stored image no longer resolves (the picture went to the trash): they show empty,
     * and the next save clears the stored reference.
     *
     * @var list<string>
     */
    #[Locked]
    public array $stale = [];

    public function boot(): void
    {
        // Defense-in-depth: the livewire/update endpoint bypasses route middleware, so
        // re-check the site-settings permission on every request (mount + every action).
        abort_unless(Gate::allows('settings.manage'), 403);
    }

    public function mount(): void
    {
        $this->noticeLang = app(SiteLocale::class)->default();
        $this->apply($this->load());
    }

    /** "Đổi ảnh" / the empty box: the library opens on pictures only, for that slot. */
    #[Authorize('settings.manage')]
    public function pickFor(string $slot): void
    {
        if (! in_array($slot, self::SLOTS, true)) {
            return;
        }
        $this->pickerFor = $slot;
        $this->undo = null;   // a later "Hoàn tác" would overwrite this pick
        $this->openImagePicker();
    }

    /** The library opens on pictures only: a slot takes nothing else. */
    public function openImagePicker(string $mode = 'gallery'): void
    {
        $this->openLibrary('gallery');
        $this->pickerType = 'image';
    }

    /** A slot holds one image: choosing another in the library replaces the one chosen before. */
    public function togglePickerItem(int $mediaId): void
    {
        $this->toggleLibraryItem($mediaId);
        if (! $this->pickerTrash && count($this->pickerSelected) > 1) {
            $this->pickerSelected = [$mediaId];
        }
    }

    /** "Có tìm kiếm": the switch flips in the draft; nothing is saved until "Lưu thay đổi". */
    #[Authorize('settings.manage')]
    public function toggleSearch(): void
    {
        if ($this->hasMenu) {
            $this->search = ! $this->search;
            $this->undo = null;
        }
    }

    /** "Hiện thanh thông báo đầu trang": the switch flips in the draft; nothing is saved until "Lưu thay đổi". */
    #[Authorize('settings.manage')]
    public function toggleNotice(): void
    {
        $this->resetErrorBag('noticeOn');
        $this->noticeOn = $this->noticeOn !== true;
        $this->undo = null;
    }

    /** The language bar of the card "Hiển thị": another language's text, the draft kept. */
    #[Authorize('settings.manage')]
    public function setNoticeLang(string $locale): void
    {
        if (in_array($locale, $this->locales(), true)) {
            $this->noticeLang = $locale;
        }
    }

    /** A notice text was left: check it now, so the error shows at once. */
    public function updatedNotice(): void
    {
        $this->undo = null;
        $this->resetErrorBag(['notice', ...array_map(static fn (string $locale): string => 'notice.'.$locale, $this->locales())]);
        foreach ($this->noticeErrors() as $field => $message) {
            if ($field !== 'noticeOn') {
                $this->addError($field, $message);
            }
        }
    }

    /** "Hiệu ứng chuyển động": the switch flips in the draft; nothing is saved until "Lưu thay đổi". */
    #[Authorize('settings.manage')]
    public function toggleMotion(): void
    {
        $this->resetErrorBag('motion');
        $this->motion = $this->motion !== true;
        $this->undo = null;
    }

    /** A choice made after "Khôi phục mặc định" takes the offer away: "Hoàn tác" reloads the draft. The field's old error goes too. */
    public function updatedDensity(): void
    {
        $this->resetErrorBag('density');
        $this->undo = null;
    }

    public function updatedFonts(): void
    {
        $this->resetErrorBag('fonts');
        $this->undo = null;
    }

    public function updatedCorners(): void
    {
        $this->resetErrorBag('corners');
        $this->undo = null;
    }

    public function updatedTone(): void
    {
        $this->resetErrorBag('tone');
        $this->undo = null;
    }

    public function updatedAccent(): void
    {
        $this->resetErrorBag('accent');
        $this->undo = null;
    }

    /** The brand colour's field was left, or the picker chose: a good code is tidied and shown. */
    public function updatedBrand(): void
    {
        $this->resetErrorBag('brand');
        $this->undo = null;
        if ($this->brand === $this->savedBrand) {
            $this->shownBrand = self::shownFor($this->savedBrand);

            return;
        }
        $color = self::typedColor($this->brand);
        if ($color === null) {
            $this->addError('brand', __('admin.look.err_color'));

            return;
        }
        $this->brand = $color;
        $this->shownBrand = $color;
    }

    /** "Gỡ ảnh": the slot is emptied in the draft; the picture stays in the library. */
    #[Authorize('settings.manage')]
    public function removeImage(string $slot): void
    {
        if (! in_array($slot, self::SLOTS, true)) {
            return;
        }
        $this->images[$slot] = '';
        $this->undo = null;
        $this->resetErrorBag('images.'.$slot);
    }

    #[Authorize('settings.manage')]
    public function save(): bool
    {
        $this->resetErrorBag();
        $draft = $this->draft();
        if ($draft === null) {
            $this->addError('images', __('admin.gs.err_tampered'));
            $this->notify(__('admin.gs.toast_invalid', ['count' => 1]), 'error');
            $this->dispatch('look-first-error');

            return false;
        }

        if ($this->hasMenu && ! $this->menuDraftValid()) {
            $this->addError(in_array($this->tone, StorefrontChrome::DRAWER_TONES, true) ? 'accent' : 'tone', __('admin.look.err_choice'));
            $this->notify(__('admin.gs.toast_invalid', ['count' => 1]), 'error');
            $this->dispatch('look-first-error');

            return false;
        }

        if (! self::isFonts($this->fonts)) {
            $this->addError('fonts', __('admin.look.err_choice'));
            $this->notify(__('admin.gs.toast_invalid', ['count' => 1]), 'error');
            $this->dispatch('look-first-error');

            return false;
        }

        $densityChosen = is_string($this->density) && array_key_exists($this->density, ThemeResolver::DENSITY);
        $cornersChosen = self::isCorners($this->corners);
        if (! $densityChosen || ! $cornersChosen || ! is_bool($this->motion)) {
            $this->addError(match (false) {
                $densityChosen => 'density',
                $cornersChosen => 'corners',
                default => 'motion',
            }, __('admin.look.err_choice'));
            $this->notify(__('admin.gs.toast_invalid', ['count' => 1]), 'error');
            $this->dispatch('look-first-error');

            return false;
        }
        $density = $this->density !== $this->savedDensity ? $this->density : null;
        $motion = $this->motion !== $this->savedMotion ? $this->motion : null;
        $corners = $this->corners !== $this->savedCorners ? $this->corners : null;
        $fonts = $this->fonts !== $this->savedFonts ? $this->fonts : null;

        $color = null;
        if ($this->brandChanged()) {
            $color = self::typedColor($this->brand);
            if ($color === null) {
                $this->addError('brand', __('admin.look.err_color'));
                $this->notify(__('admin.gs.toast_invalid', ['count' => 1]), 'error');
                $this->dispatch('look-first-error');

                return false;
            }
        }

        $noticeErrors = $this->noticeErrors();
        if ($noticeErrors !== []) {
            foreach ($noticeErrors as $field => $message) {
                $this->addError($field, $message);
            }
            // the card opens on the first language in error
            foreach ($this->locales() as $locale) {
                if (isset($noticeErrors['notice.'.$locale])) {
                    $this->noticeLang = $locale;
                    break;
                }
            }
            $this->notify(__('admin.gs.toast_invalid', ['count' => count($noticeErrors)]), 'error');
            $this->dispatch('look-first-error');

            return false;
        }
        $noticeDraft = $this->noticeDraft();
        $noticeOn = $noticeDraft['on'] !== $this->savedNotice['on'] ? $noticeDraft['on'] : null;
        $noticeTexts = $this->changedNoticeTexts($noticeDraft['texts']);

        $picks = [];
        foreach ($draft as $slot => $key) {
            if ($key !== $this->saved[$slot] || ($key === '' && in_array($slot, $this->stale, true))) {
                $picks[$slot] = $key;
            }
        }
        // Choosing a picture is reading the Image library: a draft naming one needs its permission.
        $choosing = array_filter($picks, static fn (string $key): bool => $key !== '');
        abort_if($choosing !== [] && ! Gate::allows('media.view'), 403);

        try {
            // One step: a key the library refuses (another site's, in the trash, not a picture) writes
            // no slot at all.
            // The colour, the font pair, the density, the corners, the motion switch, the notice bar and the phone menu's keys go in the same transaction: either everything is saved or nothing.
            DB::transaction(function () use ($picks, $color, $density, $motion, $corners, $fonts, $noticeOn, $noticeTexts): void {
                app(SetBrandImages::class)->handle($picks);
                if ($color !== null) {
                    app(SetBrandColor::class)->handle($color);
                }
                if ($density !== null || $motion !== null || $corners !== null || $fonts !== null) {
                    app(SetDensityMotion::class)->handle($density, $motion, $corners, $fonts);
                }
                if ($noticeOn !== null || $noticeTexts !== []) {
                    app(SetNoticeBar::class)->handle($noticeOn, $noticeTexts);
                }
                $tone = $this->tone !== $this->savedMenu['tone'] ? $this->tone : null;
                $accent = $this->accent !== $this->savedMenu['accent'] ? $this->accent : null;
                $search = $this->search !== $this->savedMenu['search'] ? $this->search : null;
                // The header setting gone since the screen opened: save nothing rather than say "saved".
                if ($this->hasMenu && ($tone !== null || $accent !== null || $search !== null) && ! app(SetPhoneMenuStyle::class)->handle($tone, $accent, $search)) {
                    throw new SettingsChangeRejected('menu_gone', 'tone');
                }
            });
        } catch (SettingsChangeRejected $e) {
            if ($e->reason === 'busy') {
                $this->notify(__('admin.settings.busy'), 'error');

                return false;
            }
            if ($e->reason === 'menu_gone') {
                $this->notify(__('admin.look.err_menu_gone'), 'error');

                return false;
            }
            if ($e->reason === 'choice_invalid') {
                $this->addError($e->field, __('admin.look.err_choice'));
                $this->notify(__('admin.gs.toast_invalid', ['count' => 1]), 'error');
                $this->dispatch('look-first-error');

                return false;
            }
            if ($e->reason !== 'image_invalid' || ! in_array($e->field, self::SLOTS, true)) {
                throw $e;
            }
            $this->addError('images.'.$e->field, __('admin.seoset.err_share_image'));
            $this->notify(__('admin.gs.toast_invalid', ['count' => 1]), 'error');
            $this->dispatch('look-first-error');

            return false;
        }

        $this->apply($this->load());
        $this->notify(__('admin.look.toast_saved'));

        return true;
    }

    /** "Bỏ thay đổi": back to the saved images. */
    #[Authorize('settings.manage')]
    public function resetChanges(): void
    {
        $this->apply($this->load());
        $this->resetErrorBag();
        $this->notify(__('admin.gs.toast_reset'));
    }

    public function render(): View
    {
        $draft = $this->draft() ?? $this->saved;
        // A member without the Image library sees only what is saved: a key typed into the draft is not looked up.
        $library = Gate::allows('media.view');
        $keys = array_values(array_filter($draft, fn (string $key, string $slot): bool => $key !== ''
            && ($library || $key === $this->saved[$slot]), ARRAY_FILTER_USE_BOTH));
        // The pictures the draft names, in one query: only live pictures of this site resolve.
        $media = $keys === [] ? collect() : Media::query()->whereIn('storage_key', $keys)->pictures()
            ->orderBy('id')->get(['id', 'storage_key', 'slug', 'original_filename', 'width', 'height'])->keyBy('storage_key');
        $urls = app(MediaUrlResolver::class);

        $slots = [];
        foreach (self::SLOTS as $slot) {
            $key = $draft[$slot];
            $picked = $key !== '' ? $media->get($key) : null;
            $slots[$slot] = match (true) {
                $picked instanceof Media => [
                    'thumb' => $urls->url($picked->storage_key, 320),
                    'name' => $picked->original_filename ?? $picked->slug ?? basename($picked->storage_key),
                    'meta' => $picked->width !== null && $picked->height !== null
                        ? Cast::string(__('admin.seoset.share_size', ['w' => $picked->width, 'h' => $picked->height]))
                        : Cast::string(__('admin.seoset.share_from_library')),
                ],
                default => null,
            };
        }

        $locales = $this->locales();
        if (! in_array($this->noticeLang, $locales, true)) {
            $this->noticeLang = app(SiteLocale::class)->default();
        }

        $view = view('admin::livewire.website-appearance-settings', [
            'locales' => $locales,
            'noticeTexts' => $this->noticeDraft()['texts'],
            'pictures' => $slots,
            'changes' => $this->changeCount(),
            'canPick' => Gate::allows('media.view'),
            'preview' => $this->preview(),
            // What the preview shows of the draft's density, corners and motion switch.
            'shownDensity' => is_string($this->density) && array_key_exists($this->density, ThemeResolver::DENSITY) ? $this->density : $this->savedDensity,
            'shownFonts' => self::isFonts($this->fonts) ? $this->fonts : $this->savedFonts,
            'shownCorners' => self::isCorners($this->corners) ? $this->corners : $this->savedCorners,
            'shownMotion' => is_bool($this->motion) ? $this->motion : $this->savedMotion,
            'stamp' => $this->stampText(),
        ]);
        $view->title(__('admin.website_look'));

        return $view;
    }

    /**
     * The library's pick goes into the slot it was opened for, as its media key. A file that is not
     * a picture is refused with a message under the slot.
     */
    protected function addGalleryImage(int $mediaId): void
    {
        $this->showImagePicker = false;
        $slot = $this->pickerFor;
        if (! in_array($slot, self::SLOTS, true)) {
            return;
        }
        $this->resetErrorBag('images.'.$slot);
        $media = Media::query()->whereKey($mediaId)->first(['id', 'storage_key', 'mime']);
        if ($media === null) {
            return;
        }
        if (! str_starts_with($media->mime, 'image/')) {
            $this->addError('images.'.$slot, __('admin.look.err_type'));

            return;
        }
        $this->images[$slot] = $media->storage_key;
    }

    /**
     * The saved images by their media keys (only a live picture of the site counts).
     *
     * @return array{images: array{logo: string, logo_dark: string, favicon: string}, stale: list<string>, menu: array{tone: string, accent: string, search: bool}|null, brand: string, density: string, motion: bool, corners: string, fonts: string, notice: array{on: bool, texts: array<string, string>}}
     */
    private function load(): array
    {
        $columns = array_map(static fn (string $slot): string => SiteProfile::IMAGE_COLUMNS[$slot], self::SLOTS);
        $profile = SiteProfile::query()->first($columns);
        $ids = [];
        foreach (self::SLOTS as $slot) {
            $id = $profile?->getAttribute(SiteProfile::IMAGE_COLUMNS[$slot]);
            if (is_int($id)) {
                $ids[$slot] = $id;
            }
        }
        $keys = $ids === [] ? [] : Media::query()->whereIn('id', array_values($ids))->where('mime', 'like', 'image/%')
            ->pluck('storage_key', 'id')->all();

        $images = ['logo' => '', 'logo_dark' => '', 'favicon' => ''];
        $stale = [];
        foreach (self::SLOTS as $slot) {
            $key = isset($ids[$slot]) ? ($keys[$ids[$slot]] ?? null) : null;
            if (is_string($key) && $key !== '') {
                $images[$slot] = $key;

                continue;
            }
            if (isset($ids[$slot])) {
                $stale[] = $slot;
            }
        }

        // The header card's keys (null when the site has no header setting: no such header to set) and the notice bar.
        $rows = SiteSetting::query()->where('group_name', 'storefront')->whereIn('key', ['header', 'notice'])->pluck('value', 'key');
        $header = $rows->get('header');
        $stored = Cast::arr($rows->get('notice'));
        $texts = [];
        foreach ($this->locales() as $locale) {
            $texts[$locale] = PlainText::singleLine(Cast::string(Cast::arr($stored['texts'] ?? null)[$locale] ?? null));
        }
        $menu = null;
        if (is_array($header)) {
            $menu = [
                'tone' => in_array($header['drawer_tone'] ?? null, StorefrontChrome::DRAWER_TONES, true) ? (string) $header['drawer_tone'] : self::DEFAULT_TONE,
                'accent' => in_array($header['drawer_accent'] ?? null, StorefrontChrome::DRAWER_ACCENTS, true) ? (string) $header['drawer_accent'] : self::DEFAULT_ACCENT,
                'search' => StorefrontChrome::searchOn($header),
            ];
        }

        $tokens = app(ThemeResolver::class)->tokens();
        $density = $tokens['density'] ?? '';

        return [
            'images' => $images,
            'stale' => $stale,
            'menu' => $menu,
            'brand' => $tokens['primary'],
            'density' => array_key_exists($density, ThemeResolver::DENSITY) ? $density : self::DEFAULT_DENSITY,
            'motion' => ($tokens['motion'] ?? null) !== 'off',
            'corners' => self::isCorners($tokens['corners'] ?? null) ? $tokens['corners'] : ThemeResolver::DEFAULT_CORNERS,
            'fonts' => self::isFonts($tokens['fonts'] ?? null) ? $tokens['fonts'] : ThemeResolver::DEFAULT_FONTS,
            'notice' => ['on' => ($stored['on'] ?? null) === true, 'texts' => $texts],
        ];
    }

    /** @param  array{images: array{logo: string, logo_dark: string, favicon: string}, stale: list<string>, menu: array{tone: string, accent: string, search: bool}|null, brand: string, density: string, motion: bool, corners: string, fonts: string, notice: array{on: bool, texts: array<string, string>}}  $loaded */
    private function apply(array $loaded): void
    {
        $this->images = $loaded['images'];
        $this->saved = $loaded['images'];
        $this->stale = $loaded['stale'];
        $this->hasMenu = $loaded['menu'] !== null;
        $this->savedMenu = $loaded['menu'] ?? self::DEFAULT_MENU;
        $this->tone = $this->savedMenu['tone'];
        $this->accent = $this->savedMenu['accent'];
        $this->search = $this->savedMenu['search'];
        $this->brand = $loaded['brand'];
        $this->savedBrand = $loaded['brand'];
        $this->shownBrand = self::shownFor($loaded['brand']);
        $this->density = $loaded['density'];
        $this->savedDensity = $loaded['density'];
        $this->motion = $loaded['motion'];
        $this->savedMotion = $loaded['motion'];
        $this->corners = $loaded['corners'];
        $this->savedCorners = $loaded['corners'];
        $this->fonts = $loaded['fonts'];
        $this->savedFonts = $loaded['fonts'];
        $this->noticeOn = $loaded['notice']['on'];
        $this->notice = $loaded['notice']['texts'];
        $this->savedNotice = $loaded['notice'];
        $this->pickerFor = '';
        $this->undo = null;
    }

    /**
     * The draft as sent, checked for shape: exactly the page's slots, each a string. Null when it was tampered with.
     *
     * @return array{logo: string, logo_dark: string, favicon: string}|null
     */
    private function draft(): ?array
    {
        /** @var array<mixed> $sent */
        $sent = $this->images;
        if (array_diff(array_keys($sent), self::SLOTS) !== []) {
            return null;
        }
        $draft = ['logo' => '', 'logo_dark' => '', 'favicon' => ''];
        foreach (self::SLOTS as $slot) {
            $value = $sent[$slot] ?? '';
            if (! is_string($value)) {
                return null;
            }
            $draft[$slot] = trim($value);
        }

        return $draft;
    }

    /** @return list<string> */
    private function locales(): array
    {
        $locales = app(SiteLocale::class);

        return array_values(array_unique([$locales->default(), ...$locales->enabled()]));
    }

    /**
     * The notice bar as the draft would be stored: each enabled language's text on one line. A value of
     * the wrong type reads as off or empty (noticeErrors refuses it).
     *
     * @return array{on: bool, texts: array<string, string>}
     */
    private function noticeDraft(): array
    {
        $texts = [];
        foreach ($this->locales() as $locale) {
            $texts[$locale] = PlainText::singleLine(Cast::string(Cast::arr($this->notice)[$locale] ?? null));
        }

        return ['on' => $this->noticeOn === true, 'texts' => $texts];
    }

    /**
     * @param  array<string, string>  $texts
     * @return array<string, string> the languages whose text differs from what is saved
     */
    private function changedNoticeTexts(array $texts): array
    {
        return array_filter($texts, fn (string $text, string $locale): bool => $text !== ($this->savedNotice['texts'][$locale] ?? ''), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Every problem of the notice bar's draft, field (error-bag key) → plain message.
     *
     * @return array<string, string>
     */
    private function noticeErrors(): array
    {
        $errors = [];
        $tampered = Cast::string(__('admin.gs.err_tampered'));
        if (! is_bool($this->noticeOn)) {
            $errors['noticeOn'] = $tampered;
        }
        if (! is_array($this->notice) || array_diff(array_keys($this->notice), $this->locales()) !== []) {
            $errors['notice'] = $tampered;
        }
        foreach ($this->noticeDraft()['texts'] as $locale => $text) {
            $sent = Cast::arr($this->notice)[$locale] ?? null;
            if ($sent !== null && ! is_string($sent)) {
                $errors['notice.'.$locale] = $tampered;
            } elseif (mb_strlen($text) > SetNoticeBar::TEXT_MAX) {
                $errors['notice.'.$locale] = Cast::string(__('admin.gs.err_long', ['max' => SetNoticeBar::TEXT_MAX]));
            }
        }

        return $errors;
    }

    /** How many fields differ from what is saved (the brand colour, font pair, density, corners, motion, the image slots, the notice bar's switch and texts and the header card's keys). */
    private function changeCount(): int
    {
        $menu = $this->hasMenu ? (int) ($this->tone !== $this->savedMenu['tone']) + (int) ($this->accent !== $this->savedMenu['accent'])
            + (int) ($this->search !== $this->savedMenu['search']) : 0;
        $other = $menu + (int) $this->brandChanged() + (int) ($this->density !== $this->savedDensity) + (int) ($this->motion !== $this->savedMotion)
            + (int) ($this->corners !== $this->savedCorners) + (int) ($this->fonts !== $this->savedFonts);
        $notice = $this->noticeDraft();
        $other += (int) (! is_bool($this->noticeOn) || $notice['on'] !== $this->savedNotice['on']) + count($this->changedNoticeTexts($notice['texts']));
        $draft = $this->draft();
        if ($draft === null) {
            return count(self::SLOTS) + $other;
        }
        $n = $other;
        foreach (self::SLOTS as $slot) {
            $n += $draft[$slot] !== $this->saved[$slot] ? 1 : 0;
        }

        return $n;
    }

    /**
     * The value names a corners choice.
     *
     * @phpstan-assert-if-true string $value
     */
    private static function isCorners(mixed $value): bool
    {
        return is_string($value) && ($value === ThemeResolver::DEFAULT_CORNERS || array_key_exists($value, ThemeResolver::CORNERS));
    }

    /**
     * The value names a font pair choice.
     *
     * @phpstan-assert-if-true string $value
     */
    private static function isFonts(mixed $value): bool
    {
        return is_string($value) && ($value === ThemeResolver::DEFAULT_FONTS || array_key_exists($value, ThemeResolver::FONT_PAIRS));
    }

    /** Tone and accent are one of the allowed values (a tampered request is refused, not saved). */
    private function menuDraftValid(): bool
    {
        return in_array($this->tone, StorefrontChrome::DRAWER_TONES, true) && in_array($this->accent, StorefrontChrome::DRAWER_ACCENTS, true);
    }

    /**
     * A code as typed: `#` + 6 hex digits, the `#` and the spaces around optional. Lower case, or null
     * when it is not one.
     */
    private static function typedColor(mixed $typed): ?string
    {
        return is_string($typed) && preg_match('/\A#?([0-9a-f]{6})\z/i', trim($typed), $match) === 1
            ? '#'.strtolower($match[1])
            : null;
    }

    /** A stored colour as the picker and the preview show it: the default when it is not `#rrggbb`. */
    private static function shownFor(string $stored): string
    {
        return preg_match('/\A#[0-9a-f]{6}\z/i', $stored) === 1 ? strtolower($stored) : ThemeResolver::DEFAULT_PRIMARY;
    }

    /** The draft colour differs from the saved one (a wrong code counts, so it cannot be left unnoticed). */
    private function brandChanged(): bool
    {
        if ($this->brand === $this->savedBrand) {
            return false;
        }
        $color = self::typedColor($this->brand);

        return $color === null || $color !== strtolower($this->savedBrand);
    }

    /**
     * What the two preview frames and the ten steps are painted with, for the colour shown. Every
     * value is a checked hex colour (it goes into a `style` attribute).
     *
     * @return array{site: string, colors: array<string, string>, steps: list<array{step: int, hex: string, ink: string, mine: bool}>}
     */
    private function preview(): array
    {
        $variables = app(ThemeResolver::class)->cssVariablesFor($this->shownBrand);
        $hex = static fn (?string $value, string $fallback): string => $value !== null && preg_match('/\A#(?:[0-9a-f]{3}|[0-9a-f]{6})\z/i', $value) === 1 ? $value : $fallback;

        $surface = $hex($variables['surface'], '#ffffff');
        $ink = $hex($variables['ink'], '#111111');
        $colors = [
            // The fill the website paints, which white may have deepened; the field keeps the chosen colour.
            'brand' => $hex($variables['color-primary'], $this->shownBrand),
            'on-brand' => $hex($variables['color-on-primary'], '#ffffff'),
            'text' => $hex($variables['primary-text'], $ink),
            'on-ink' => $hex($variables['primary-on-ink'], $surface),
            'tint' => $hex($variables['brand-50'] ?? null, $surface),
            'line' => $hex($variables['brand-100'] ?? null, $surface),
            // The chip: brand text on the `line` step, fitted there.
            'chip' => ReadableColor::on($hex($variables['primary-text'], $ink), $hex($variables['brand-100'] ?? null, $surface)) ?? $ink,
            'surface' => $surface,
            'page' => $hex($variables['page'] ?? ReadableColor::mix($surface, $ink, ThemeResolver::PAGE_SURFACE_SHARE), $surface),
            'ink' => $ink,
            'body' => $hex($variables['body'], $ink),
            'foot' => $hex($variables['sch-dark-body'] ?? null, $surface),
        ];

        $steps = [];
        foreach ([50, 100, 200, 300, 400, 500, 600, 700, 800, 900] as $step) {
            $color = $hex($variables["brand-{$step}"] ?? null, $this->shownBrand);
            $steps[] = [
                'step' => $step,
                'hex' => $color,
                'ink' => ReadableColor::ratio('#ffffff', $color) >= ReadableColor::ratio('#000000', $color) ? '#ffffff' : '#000000',
                'mine' => $color === $this->shownBrand,
            ];
        }

        // The name the website itself shows, in its main language.
        $name = Cast::string(app(SiteIdentity::class)->for(app(SiteLocale::class)->default())['name'] ?? null);

        return [
            'site' => $name !== '' ? $name : app(SiteDirectory::class)->nameOfCurrent(app(CurrentSite::class)),
            'colors' => $colors,
            'steps' => $steps,
        ];
    }

    protected function settingsSection(): string
    {
        return 'appearance';
    }

    /** After «Khôi phục mặc định» or «Hoàn tác»: the images as now stored (one since purged stays empty). */
    protected function reloadSaved(): void
    {
        $this->apply($this->load());
        $this->resetErrorBag();
    }
}
