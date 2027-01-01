<?php

namespace App\Modules\Admin\Livewire;

use App\Modules\Admin\Livewire\Concerns\RestoresSettingsSection;
use App\Modules\Admin\Livewire\Concerns\ShowsSettingsToast;
use App\Modules\Admin\Livewire\Concerns\TracksSavedState;
use App\Modules\Admin\Support\LangBar;
use App\Modules\Admin\Support\ProductsTabSwitch;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Catalog\Support\CatalogMode;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteLocale;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * How the site shows its products (site_settings group `catalog`): the mode — brochure (show the
 * catalog, hide price & ordering) vs commerce (prices and stock shown) — and, in `display`, the
 * reference price, the stock count, what happens to a product out of stock and the contact button's
 * words in each language. A field that belongs to the other mode is not drawn and keeps its value.
 * The storefront and admin both read all of it through CatalogMode, so the decision lives in
 * exactly one place. Writes are settings.manage-gated like every site-wide settings tab.
 * The page also holds the switch for the phone menu's products tab (storefront.header,
 * key drawer_products), saved with the same Lưu button. Above the fields, when the section was
 * last saved and «Khôi phục mặc định» (both back to their defaults, with «Hoàn tác»).
 */
#[Layout('admin::layouts.app')]
final class CatalogSettings extends Component
{
    use RestoresSettingsSection;
    use ShowsSettingsToast;
    use TracksSavedState;

    public string $mode = CatalogMode::BROCHURE;

    public bool $referencePrice = false;

    public bool $stockCount = false;

    public string $outOfStock = CatalogMode::OUT_SHOW;

    /** @var array<string, string> the contact button's words, locale → text; empty = the language's standard words */
    public array $contactLabel = [];

    /** The language whose button words are being edited. */
    public string $lang = '';

    public bool $drawerProducts = true;

    public function boot(): void
    {
        // Defense-in-depth: the livewire/update endpoint bypasses route middleware, so
        // re-check the site-settings permission on every request (mount + every action).
        abort_unless(Gate::allows('settings.manage'), 403);
    }

    public function mount(): void
    {
        $this->lang = app(SiteLocale::class)->default();
        $this->load();
    }

    /** Edit another language's button words (the language bar); a code the site does not have changes nothing. */
    public function setLang(string $locale): void
    {
        if (in_array($locale, $this->locales(), true)) {
            $this->lang = $locale;
        }
    }

    public function save(): bool
    {
        $this->dismissToast();   // a newer save makes the last «Hoàn tác» stale
        $default = app(SiteLocale::class)->default();
        $this->contactLabel = $this->labels();
        $this->lang = in_array($this->lang, $this->locales(), true) ? $this->lang : $default;
        foreach ($this->contactLabel as $locale => $label) {
            if (($label === '' && $locale === $default) || mb_strlen($label) > CatalogMode::LABEL_MAX) {
                $this->lang = $locale;   // the words to correct are the ones shown

                break;
            }
        }
        $rules = [
            'mode' => ['required', Rule::in(CatalogMode::MODES)],
            'referencePrice' => ['required', 'boolean'],
            'stockCount' => ['required', 'boolean'],
            'outOfStock' => ['required', Rule::in(CatalogMode::OUT_OF_STOCK)],
            'drawerProducts' => ['required', 'boolean'],
        ];
        foreach (array_keys($this->contactLabel) as $locale) {
            $rules["contactLabel.{$locale}"] = [$locale === $default ? 'required' : 'nullable', 'string', 'max:'.CatalogMode::LABEL_MAX];
        }
        $this->validate($rules, [
            'contactLabel.*.required' => __('catalog.contact_label_required', ['button' => self::standardLabel($default)]),
            'contactLabel.*.max' => __('catalog.contact_label_max', ['max' => CatalogMode::LABEL_MAX]),
        ]);

        app(SettingsRepository::class)->put(CatalogMode::GROUP, 'mode', ['value' => $this->mode]);
        app(SettingsRepository::class)->put(CatalogMode::GROUP, CatalogMode::DISPLAY, [
            'reference_price' => $this->referencePrice,
            'stock_count' => $this->stockCount,
            'out_of_stock' => $this->outOfStock,
            // the standard words are not kept as the site's own: they go on following the website's texts
            // the words of a language the site has turned off are not on this page: they stay as saved
            'contact_label' => array_diff_key(app(CatalogMode::class)->display()['contact_label'], $this->contactLabel)
                + array_filter($this->contactLabel, fn (string $label, string $locale): bool => $label !== '' && $label !== self::standardLabel($locale), ARRAY_FILTER_USE_BOTH),
        ]);
        // A site with no products tab to switch (no header setting) keeps its settings untouched.
        app(ProductsTabSwitch::class)->set($this->drawerProducts);
        $this->rememberSaved();

        session()->flash('status', __('admin.saved'));

        return true;
    }

    /** Back to the saved choice (the save bar's "Bỏ thay đổi"). */
    public function resetChanges(): void
    {
        $this->dismissToast();
        $this->load();
        $this->resetErrorBag();
    }

    public function render(): View
    {
        $locales = $this->locales();
        $default = app(SiteLocale::class)->default();
        if (! in_array($this->lang, $locales, true)) {
            $this->lang = $default;
        }
        $rows = [];
        foreach ($this->labels() as $locale => $label) {
            $rows[$locale] = ['done' => $label !== '' ? 1 : 0, 'mark' => null, 'live' => false];
        }

        $view = view('admin::livewire.catalog-settings', [
            'langBar' => LangBar::items($rows, $locales, $default, app(SiteLocale::class)->public(), $this->lang, 1, static fn (): string => '#'),
            'labelRequired' => $this->lang === $default,
            'labelStandard' => self::standardLabel($this->lang),
            // the button as visitors of the default language will read it, from what is typed now
            'button' => $this->labels()[$default] ?: self::standardLabel($default),
            'productsTabAvailable' => app(ProductsTabSwitch::class)->available(),
            'changes' => $this->unsavedCount(),
            'stamp' => $this->stampText(),
        ]);
        $view->title(__('admin.catalog_settings'));

        return $view;
    }

    /** @return array<string, mixed> */
    protected function trackedState(): array
    {
        $state = [
            'mode' => $this->mode,
            'referencePrice' => $this->referencePrice,
            'stockCount' => $this->stockCount,
            'outOfStock' => $this->outOfStock,
            'drawerProducts' => $this->drawerProducts,
        ];
        foreach ($this->labels() as $locale => $label) {
            $state["contactLabel.{$locale}"] = $label;
        }

        return $state;
    }

    protected function settingsSection(): string
    {
        return 'catalog';
    }

    protected function reloadSaved(): void
    {
        $this->load();
        $this->resetErrorBag();
    }

    /** @return array<string, list<string>> */
    protected function storedFields(): array
    {
        $fields = [
            'mode' => ['mode'],
            'referencePrice' => ['referencePrice'],
            'stockCount' => ['stockCount'],
            'outOfStock' => ['outOfStock'],
            'drawerProducts' => ['drawerProducts'],
        ];
        foreach ($this->locales() as $locale) {
            $fields["contactLabel.{$locale}"] = ["contactLabel.{$locale}"];
        }

        return $fields;
    }

    protected function loadStored(): void
    {
        $this->load();
    }

    private function load(): void
    {
        $catalog = app(CatalogMode::class);
        $display = $catalog->display();
        $this->mode = $catalog->current();
        $this->referencePrice = $display['reference_price'];
        $this->stockCount = $display['stock_count'];
        $this->outOfStock = $display['out_of_stock'];
        $default = app(SiteLocale::class)->default();
        $this->contactLabel = [];
        foreach ($this->locales() as $locale) {
            $this->contactLabel[$locale] = $display['contact_label'][$locale] ?? ($locale === $default ? self::standardLabel($locale) : '');
        }
        $this->drawerProducts = app(ProductsTabSwitch::class)->isOn();
        $this->rememberSaved();
    }

    /** The words the website's button has in $locale when the site wrote none. */
    private static function standardLabel(string $locale): string
    {
        return Cast::string(__('storefront.request_quote', [], $locale));
    }

    /**
     * The typed button words, on one line, for the site's languages only (whatever else was sent is dropped).
     *
     * @return array<string, string>
     */
    private function labels(): array
    {
        $labels = [];
        foreach ($this->locales() as $locale) {
            $typed = Cast::arr($this->contactLabel)[$locale] ?? '';
            $labels[$locale] = is_string($typed) ? trim((string) preg_replace('/[\s\p{Cc}]+/u', ' ', $typed)) : '';
        }

        return $labels;
    }

    /** @return list<string> the site's languages, the default one first */
    private function locales(): array
    {
        $locales = app(SiteLocale::class);

        return array_values(array_unique([$locales->default(), ...$locales->enabled()]));
    }
}
