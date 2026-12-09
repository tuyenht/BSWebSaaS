<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Platform\Pricing;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Support\Plans\PlanAccess;
use App\Modules\Admin\Support\PlatformPlans;
use App\Modules\Admin\Support\Pricing\PricingBoard;
use App\Modules\Billing\Actions\CancelScheduledPrice;
use App\Modules\Billing\Actions\SaveItem;
use App\Modules\Billing\Actions\SaveItemText;
use App\Modules\Billing\Actions\SavePlanComposition;
use App\Modules\Billing\Actions\SchedulePrice;
use App\Modules\Billing\Exceptions\CatalogChangeRejected;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\BoundedRead;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Exceptions\FeatureChangeRejectedException;
use App\Modules\Tenancy\Exceptions\PlanChangeRejectedException;
use App\Modules\Tenancy\Models\Plan;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Throwable;

/**
 * «Giá & bán hàng» (board c-gia-va-ban-hang), the platform console's sales catalog: feature prices,
 * plans built from features, the dated price changes of each plan, the AI packs, the services, and the
 * names of each plan per language.
 *
 * The page keeps the board's working model: what is typed in «Giá tính năng», «Dựng gói», «Gói AI mua
 * thêm» and «Tên theo ngôn ngữ» waits in the page until «Lưu» (or «Bỏ thay đổi»), which writes every
 * change in one transaction through the catalog Actions (a refusal rolls all of it back and says why);
 * a price change with its own date (the «Đổi giá» dialog) is written at once, as the board does.
 *
 * Every public method checks the member first (the livewire/update endpoint skips route middleware): a
 * write needs platform.billing.manage, checked again by each Action; staff with platform.tenants.view
 * read the page only. What a write acts on is taken from the server's own read, never from the browser.
 *
 * @phpstan-import-type Item from PricingBoard
 */
#[Layout('admin::layouts.platform')]
final class Index extends Component
{
    use ConsoleOnly;

    public const array TABS = ['feats', 'packs', 'prices', 'addons', 'svcs', 'langs'];

    /** Billing works by the calendar of Vietnam (AiQuotaBook::TIMEZONE), whatever the server's. */
    public const string TIMEZONE = 'Asia/Ho_Chi_Minh';

    /** The board's AI rule: price ≥ cost × 1.5 (the floor), aim for × 1.7. */
    public const float AI_MIN = 1.5;

    public const float AI_GOAL = 1.7;

    /** The board's saving band for a plan against its retail sum (SAVE_MIN / SAVE_MAX), in percent. */
    public const int SAVE_MIN = 10;

    public const int SAVE_MAX = 35;

    public const int NAME_MAX = 40;

    public const int FIT_MAX = 90;

    public const int ADDON_NAME_MAX = 30;

    public const int QTY_MAX = 20;

    #[Url(except: 'feats')]
    public string $tab = 'feats';

    /** @var array<string, string> feature code → its monthly price as typed */
    public array $featPrice = [];

    /** @var array<string, bool> feature code → «Đang bán lẻ» */
    public array $featSold = [];

    /** @var array<string, array{name: string, fit: string, comps: array<string, int>, aiW: string, aiI: string, rec: bool, sold: bool, price: string}> plan code (or "new") → the plan as edited */
    public array $packs = [];

    public string $pkSel = '';

    /** @var array<string, bool> AI pack code → «Đang bán» */
    public array $addSold = [];

    /** @var array<string, bool> AI pack code → «Gợi ý chọn» */
    public array $addRec = [];

    /** @var array<string, array<string, array{name: string, fit: string, ben: string, approve: bool}>> locale → plan code → the text as edited */
    public array $tr = [];

    public string $trPlan = '';

    public string $trLoc = 'en';

    /** @var list<string> plan codes whose «Lịch sử» is open */
    public array $histOpen = [];

    /** Whether «Lưu» was pressed with an error left (the board shows a plan's errors from then on). */
    public bool $tried = false;

    /** Why the catalog refused a plan's features at the last «Lưu», shown on that plan in «Dựng gói». */
    #[Locked]
    public string $pkFail = '';

    // ---- the «Đổi giá» / AI pack dialog ----
    public bool $dlgOpen = false;

    #[Locked]
    public string $dlgKind = '';

    #[Locked]
    public string $dlgCode = '';

    #[Locked]
    public string $dlgBook = '';

    #[Locked]
    public string $dlgRecurrence = '';

    public string $dlgName = '';

    public string $dlgN = '';

    public string $dlgPrice = '';

    public string $dlgYm = '';

    public string $dlgFrom = '';

    public string $dlgMode = 'renewal';

    public bool $dlgTried = false;

    /** A refusal the server gave the dialog's last save, already in words. */
    #[Locked]
    public string $dlgFail = '';

    /** @var array<string, mixed> what the page loaded, to tell what changed */
    #[Locked]
    public array $saved = [];

    #[Locked]
    public string $toast = '';

    #[Locked]
    public string $toastTone = 'success';

    #[Locked]
    public int $toastSeq = 0;

    public function boot(): void
    {
        abort_unless(auth()->user() instanceof User, 403);
    }

    public function mount(): void
    {
        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = 'feats';
        }
        if (app(PricingBoard::class)->canView(auth()->user())) {
            $this->load();
        }
    }

    public function setTab(string $tab): void
    {
        $this->viewer();
        if (in_array($tab, self::TABS, true)) {
            $this->tab = $tab;
        }
    }

    /** «Thử lại» after the board failed to load. */
    public function retry(): void
    {
        $this->viewer();
        $this->load();
    }

    // ------------------------------------------------------------------ the batch («Lưu» / «Bỏ thay đổi»)

    public function toggleFeatSold(string $code): void
    {
        $this->operator();
        $key = self::k($code);
        if (array_key_exists($key, $this->featSold)) {
            $this->featSold[$key] = ! $this->featSold[$key];
        }
    }

    public function pickPack(string $code): void
    {
        $this->viewer();
        $key = self::k($code);
        if (array_key_exists($key, $this->packs)) {
            $this->pkSel = $key;
        }
    }

    /** «Thêm gói»: a draft plan in the page, made a plan only by «Lưu». */
    public function newPack(): void
    {
        $this->operator();
        $this->packs['new'] ??= ['name' => '', 'fit' => '', 'comps' => [], 'aiW' => '', 'aiI' => '', 'rec' => false, 'sold' => false, 'price' => ''];
        $this->pkSel = 'new';
    }

    /** «Xóa gói nháp này». */
    public function dropDraft(): void
    {
        $this->operator();
        if (! isset($this->packs['new'])) {
            return;
        }
        unset($this->packs['new']);
        $this->pkSel = Cast::string(array_key_first($this->packs), '');
        $this->say(Cast::string(__('admin.pricing_toast_dropped')));
    }

    /** A feature's checkbox in «Dựng gói»: in the plan once, or out. */
    public function toggleComponent(string $feature): void
    {
        $this->operator();
        if ($this->pkSel === '' || ! isset($this->packs[$this->pkSel]) || ! array_key_exists(self::k($feature), $this->featSold)) {
            return;
        }
        $comps = $this->packs[$this->pkSel]['comps'];
        if (($comps[$feature] ?? 0) > 0) {
            unset($comps[$feature]);
        } else {
            $comps[$feature] = 1;
        }
        $this->packs[$this->pkSel]['comps'] = $comps;
    }

    public function togglePackFlag(string $flag): void
    {
        $this->operator();
        if ($this->pkSel !== '' && isset($this->packs[$this->pkSel]) && in_array($flag, ['rec', 'sold'], true)) {
            $this->packs[$this->pkSel][$flag] = ! $this->packs[$this->pkSel][$flag];
        }
    }

    public function toggleAddon(string $code, string $flag): void
    {
        $this->operator();
        $code = self::k($code);
        if ($flag === 'sold' && array_key_exists($code, $this->addSold)) {
            $this->addSold[$code] = ! $this->addSold[$code];
        } elseif ($flag === 'rec' && array_key_exists($code, $this->addRec)) {
            $on = ! $this->addRec[$code];
            if ($on) {
                // one suggestion per book, as the catalog keeps it
                $book = Cast::string($this->savedOf('addBook')[$code] ?? '');
                foreach ($this->addRec as $other => $was) {
                    if (($this->savedOf('addBook')[$other] ?? '') === $book) {
                        $this->addRec[$other] = false;
                    }
                }
            }
            $this->addRec[$code] = $on;
        }
    }

    public function pickCell(string $plan, string $locale): void
    {
        $this->viewer();
        $plan = self::k($plan);
        if (isset($this->tr['vi'][$plan]) && in_array($locale, PricingBoard::LOCALES, true)) {
            $this->trPlan = $plan;
            $this->trLoc = $locale;
        }
    }

    /** «Duyệt bản dịch»: the translation as shown goes live with «Lưu». */
    public function approveCell(): void
    {
        $this->operator();
        if ($this->trLoc === 'vi' || ! isset($this->tr[$this->trLoc][$this->trPlan])) {
            return;
        }
        $cell = $this->tr[$this->trLoc][$this->trPlan];
        $lines = count(array_filter(array_map('trim', explode("\n", $cell['ben'])), fn (string $l): bool => $l !== ''));
        if (trim($cell['name']) === '' || $lines < 3 || $lines > 12) {
            $this->say(Cast::string(__('admin.pricing_tr_approve_err')), 'error');

            return;
        }
        $this->tr[$this->trLoc][$this->trPlan]['approve'] = true;
    }

    public function resetChanges(): void
    {
        $this->viewer();
        $this->tried = false;
        $this->load();
    }

    /** «Lưu»: every change of the page, all of it or none. */
    public function save(): void
    {
        $actor = $this->operator();
        $board = $this->board();
        $parts = $this->dirtyParts();
        $this->pkFail = '';
        if (array_filter($parts) === []) {
            return;
        }
        $errors = $this->batchErrors($board);
        if ($errors !== []) {
            $this->tried = true;
            $feats = count($errors['feats'] ?? []);
            $this->say(Cast::string($feats > 0
                ? __('admin.pricing_block_feats', ['n' => $feats])
                : __('admin.pricing_block_packs', ['n' => count($errors)])), 'error');

            return;
        }

        try {
            DB::transaction(function () use ($actor, $board, $parts): void {
                if ($parts['ft']) {
                    $this->saveFeatures($actor, $board);
                }
                if ($parts['pk']) {
                    $this->savePacks($actor, $board);
                }
                if ($parts['add']) {
                    $this->saveAddons($actor);
                }
                if ($parts['tr']) {
                    $this->saveTexts($actor);
                }
            });
        } catch (CatalogChangeRejected $e) {
            $text = $this->refusal($e, $board);
            if (in_array($e->reason, ['plan_customers_lose_features', 'plan_has_customers', 'component_coming_soon'], true)) {
                // a refusal of a plan's features: shown on the plan as well, in «Dựng gói»
                $plans = Cast::strings($e->details['plans'] ?? [$e->details['plan'] ?? '']);
                $key = self::k($plans[0] ?? '');
                $this->pkFail = $text;
                $this->tab = 'packs';
                if (isset($this->packs[$key])) {
                    $this->pkSel = $key;
                }
            }
            $this->say($text, 'error');

            return;
        } catch (PlanChangeRejectedException|FeatureChangeRejectedException) {
            $this->say(Cast::string(__('admin.pricing_err_other')), 'error');

            return;
        }

        $this->tried = false;
        $keep = $this->pkSel;
        $this->load();
        if (isset($this->packs[$keep])) {
            $this->pkSel = $keep;
        }
        $this->say(Cast::string(__('admin.pricing_toast_saved')));
    }

    // ------------------------------------------------------------------ «Lịch đổi giá»

    public function toggleHistory(string $code): void
    {
        $this->viewer();
        if (! isset($this->board()[$code])) {
            return;
        }
        $this->histOpen = in_array($code, $this->histOpen, true)
            ? array_values(array_diff($this->histOpen, [$code]))
            : [...$this->histOpen, $code];
    }

    /** «Hủy lịch này». */
    public function cancelSchedule(string $code): void
    {
        $actor = $this->operator();
        $item = $this->board()[$code] ?? null;
        abort_if($item === null || $item['kind'] !== 'plan', 404);

        try {
            app(CancelScheduledPrice::class)->handle($actor, $code);
        } catch (CatalogChangeRejected $e) {
            $this->say($this->refusal($e, $this->board()), 'error');

            return;
        }
        $this->say(Cast::string(__('admin.pricing_toast_cancelled', ['name' => PricingBoard::name($item)])));
    }

    /** «Đổi giá» of a plan. */
    public function openPlanPrice(string $code): void
    {
        $this->operator();
        $item = $this->board()[$code] ?? null;
        abort_if($item === null || $item['kind'] !== 'plan' || $item['free'], 404);

        $this->openDialog('plan', $code);
        $this->dlgPrice = $item['price'] === null ? '' : (string) Cast::int($item['price']);
        $this->dlgYm = (string) Cast::int($item['yearly'] ?? 12);
        $this->dlgFrom = $this->firstNextMonth();
    }

    /** «Sửa» of an AI pack, or «Thêm gói» of a group (monthly / once). */
    public function openAddon(?string $code = null, string $recurrence = 'monthly', string $book = 'words'): void
    {
        $this->operator();
        if ($code === null) {
            abort_unless(in_array($recurrence, ['monthly', 'once'], true) && in_array($book, ['words', 'images'], true), 404);
            $this->openDialog('add', '');
            $this->dlgRecurrence = $recurrence;
            $this->dlgBook = $book;
            $this->dlgFrom = $this->today();

            return;
        }
        $item = $this->board()[$code] ?? null;
        abort_if($item === null || $item['kind'] !== 'ai_pack', 404);
        $this->openDialog('add', $code);
        $this->dlgRecurrence = Cast::string($item['recurrence']);
        $this->dlgBook = Cast::string($item['book']);
        $this->dlgName = PricingBoard::name($item);
        $this->dlgN = $item['units'] === null ? '' : (string) Cast::int($item['units']);
        $this->dlgPrice = $item['price'] === null ? '' : (string) Cast::int($item['price']);
        $this->dlgFrom = $this->firstNextMonth();
    }

    /** The dialog's «Hẹn đổi giá» / «Áp dụng từ hôm nay» / «Thêm gói» / «Cập nhật». */
    public function saveDialog(): void
    {
        $actor = $this->operator();
        $board = $this->board();
        $this->dlgFail = '';
        $calc = $this->dialogCalc($board);
        if ($calc === null) {
            $this->dlgOpen = false;

            return;
        }
        if ($calc['errs'] !== []) {
            $this->dlgTried = true;

            return;
        }

        $from = $this->dlgFrom === $this->today() ? null : CarbonImmutable::createFromFormat('!Y-m-d', $this->dlgFrom, self::TIMEZONE);
        $price = ['price_vnd' => $calc['price'], 'effective_from' => $from, 'apply_to' => $this->dlgMode === 'new_only' ? 'new_only' : 'renewal'];

        try {
            if ($this->dlgKind === 'plan') {
                $item = $board[$this->dlgCode];
                app(SchedulePrice::class)->handle($actor, $this->dlgCode, $price + ['yearly_months' => $calc['ym']]);
                $text = $from === null
                    ? __('admin.pricing_toast_plan_now', ['name' => PricingBoard::name($item)])
                    : __('admin.pricing_toast_plan_sched', ['name' => PricingBoard::name($item), 'date' => $from->format('d/m/Y')])
                        .($calc['cust'] > 0 && $this->dlgMode !== 'new_only' ? ' '.__('admin.pricing_toast_plan_notice', ['n' => $calc['cust']]) : '');
                if (! in_array($this->dlgCode, $this->histOpen, true)) {
                    $this->histOpen[] = $this->dlgCode;
                }
            } else {
                $name = trim($this->dlgName);
                DB::transaction(function () use ($actor, $board, $calc, $name, $price): void {
                    $code = $this->dlgCode;
                    if ($code === '') {
                        $code = app(SaveItem::class)->create($actor, [
                            'code' => 'ai.'.$this->dlgBook.'.'.Str::lower(Str::random(8)),
                            'kind' => 'ai_pack', 'book' => $this->dlgBook, 'units' => $calc['n'], 'recurrence' => $this->dlgRecurrence,
                            'valid_months' => $this->dlgRecurrence === 'once' ? 12 : null, 'scope' => 'account',
                            'text' => ['name' => $name],
                        ]);
                    } else {
                        if ($calc['n'] !== $board[$code]['units']) {
                            app(SaveItem::class)->update($actor, $code, ['units' => $calc['n']]);
                        }
                        app(SaveItemText::class)->handle($actor, $code, 'vi', ['name' => $name]);
                    }
                    if ($code === $this->dlgCode && $calc['price'] === $board[$code]['price']) {
                        return;
                    }
                    app(SchedulePrice::class)->handle($actor, $code, $price);
                });
                $text = $this->dlgCode === ''
                    ? __('admin.pricing_toast_add_new', ['name' => $name])
                    : __('admin.pricing_toast_add_saved', ['name' => $name]);
            }
        } catch (CatalogChangeRejected $e) {
            $this->dlgTried = true;
            $this->dlgFail = $this->refusal($e, $board);

            return;
        }

        $this->dlgOpen = false;
        $this->load(keepEdits: true);
        $this->say(Cast::string($text));
    }

    public function dismissToast(?int $seq = null): void
    {
        if ($seq === null || $seq === $this->toastSeq) {
            $this->toast = '';
        }
    }

    public function render(): View
    {
        $user = auth()->user();
        $access = app(PricingBoard::class);
        $canView = $access->canView($user);
        $canEdit = $access->canEdit($user);

        $failed = false;
        $board = [];
        $history = [];
        if ($canView) {
            try {
                [$board, $history] = app(BoundedRead::class)->run(function () use ($access): array {
                    $board = $access->read();
                    $history = [];
                    foreach ($this->histOpen as $code) {
                        if (isset($board[$code])) {
                            $history[$code] = $access->history($board[$code]['id']);
                        }
                    }

                    return [$board, $history];
                });
            } catch (QueryException $e) {
                if (! BoundedRead::timedOut($e)) {
                    report($e);
                }
                $failed = true;
            }
            if (! $failed && $this->saved === []) {
                $this->fillCopy($board, keepEdits: false);
            }
        }

        $view = view('admin::livewire.platform.pricing.index', [
            'canView' => $canView,
            'canEdit' => $canEdit,
            'group' => app(PlanAccess::class)->groupName($user),
            'failed' => $failed,
            'board' => $board,
            'history' => $history,
            'dirty' => $failed ? [] : array_keys(array_filter($this->dirtyParts())),
            'packErrors' => $failed ? [] : $this->batchErrors($board),
            'dlg' => $this->dlgOpen && ! $failed ? $this->dialogCalc($board) : null,
            'today' => $this->today(),
            'noticeDays' => CatalogSettings::noticeDays(),
        ]);
        $view->title(__('admin.platform_pricing'));

        return $view;
    }

    // ------------------------------------------------------------------ the page's working copy

    /** Read the catalog and start the working copy from it. */
    private function load(bool $keepEdits = false): void
    {
        try {
            $board = app(BoundedRead::class)->run(fn (): array => app(PricingBoard::class)->read());
        } catch (QueryException $e) {
            if (! BoundedRead::timedOut($e)) {
                report($e);
            }
            $this->saved = [];

            return;
        }
        $this->fillCopy($board, $keepEdits);
    }

    /**
     * @param  array<string, Item>  $board
     */
    private function fillCopy(array $board, bool $keepEdits): void
    {
        $was = $keepEdits ? ['featPrice' => $this->featPrice, 'featSold' => $this->featSold, 'packs' => $this->packs, 'addSold' => $this->addSold, 'addRec' => $this->addRec, 'tr' => $this->tr] : null;

        $featPrice = $featSold = $addSold = $addRec = $addBook = $packs = [];
        $tr = array_fill_keys(PricingBoard::LOCALES, []);
        foreach ($board as $code => $item) {
            // the working copy is keyed without dots, so a wire:model path can name an item
            $key = self::k($code);
            if ($item['kind'] === 'feature') {
                $featPrice[$key] = $item['price'] === null ? '' : (string) $item['price'];
                $featSold[$key] = $item['sold'];
            } elseif ($item['kind'] === 'ai_pack') {
                $addSold[$key] = $item['sold'];
                $addRec[$key] = $item['recommended'];
                $addBook[$key] = (string) $item['book'];
            } elseif ($item['kind'] === 'plan') {
                $vi = $item['texts']['vi'] ?? null;
                $packs[$key] = [
                    'name' => $vi['name'] ?? '', 'fit' => $vi['fit'] ?? '',
                    'comps' => $item['components'],
                    'aiW' => $item['ai_words'] === null ? '' : (string) $item['ai_words'],
                    'aiI' => $item['ai_images'] === null ? '' : (string) $item['ai_images'],
                    'rec' => $item['recommended'], 'sold' => $item['plan_sold'], 'price' => '',
                ];
                foreach (PricingBoard::LOCALES as $loc) {
                    $t = $item['texts'][$loc] ?? null;
                    $tr[$loc][$key] = ['name' => $t['name'] ?? '', 'fit' => $t['fit'] ?? '', 'ben' => implode("\n", $t['benefits'] ?? []), 'approve' => false];
                }
            }
        }

        $this->saved = compact('featPrice', 'featSold', 'packs', 'addSold', 'addRec', 'addBook', 'tr');
        $this->featPrice = $featPrice;
        $this->featSold = $featSold;
        $this->packs = $packs;
        $this->addSold = $addSold;
        $this->addRec = $addRec;
        $this->tr = $tr;
        if ($was !== null) {
            // a dialog's save keeps what was typed elsewhere on the page
            $this->featPrice = self::keep($this->featPrice, $was['featPrice']);
            $this->featSold = self::keep($this->featSold, $was['featSold']);
            $this->packs = self::keep($this->packs, $was['packs'], 'new');
            $this->addSold = self::keep($this->addSold, $was['addSold']);
            $this->addRec = self::keep($this->addRec, $was['addRec']);
            foreach ($was['tr'] as $loc => $plans) {
                $this->tr[$loc] = self::keep($this->tr[$loc] ?? [], $plans);
            }
        }
        if (! isset($this->packs[$this->pkSel])) {
            $this->pkSel = Cast::string(array_key_first($this->packs), '');
        }
        if (! isset($this->tr['vi'][$this->trPlan])) {
            $this->trPlan = $this->pkSel === 'new' ? Cast::string(array_key_first($packs), '') : $this->pkSel;
        }
    }

    /** @return array<string, mixed> */
    private function savedOf(string $part): array
    {
        return Cast::arr($this->saved[$part] ?? []);
    }

    /** @return array{ft: bool, pk: bool, add: bool, tr: bool} */
    public function dirtyParts(): array
    {
        if ($this->saved === []) {
            return ['ft' => false, 'pk' => false, 'add' => false, 'tr' => false];
        }

        return [
            'ft' => $this->featPrice != $this->savedOf('featPrice') || $this->featSold != $this->savedOf('featSold'),
            'pk' => $this->packs != $this->savedOf('packs'),
            'add' => $this->addSold != $this->savedOf('addSold') || $this->addRec != $this->savedOf('addRec'),
            'tr' => $this->tr != $this->savedOf('tr'),
        ];
    }

    /**
     * The errors the board shows before a save: a plan's list (name, price, retail, cost) keyed by its code,
     * and "feats" for a feature price that is not a whole thousand.
     *
     * @param  array<string, Item>  $board
     * @return array<string, list<string>>
     */
    public function batchErrors(array $board): array
    {
        $errors = [];
        foreach ($this->featPrice as $key => $typed) {
            $code = self::c($key);
            if (! isset($board[$code]) || $board[$code]['everywhere']) {
                continue;
            }
            // board ftBad: a feature on sale whose price is under its floor or not a whole thousand
            $price = self::number($typed);
            $floor = $board[$code]['floor'] === null ? 0 : Cast::int($board[$code]['floor']);
            $edited = $typed !== ($board[$code]['price'] === null ? '' : (string) $board[$code]['price']);
            if (($edited || ($this->featSold[$key] ?? false)) && ($price === null || $price < max(1000, $floor) || $price % 1000 !== 0)) {
                $errors['feats'][] = $code;
            }
        }
        foreach ($this->packs as $key => $pack) {
            $code = self::c($key);
            $list = $this->packCalc($pack, $code, $board)['errs'];
            if ($list !== []) {
                $errors[$code] = $list;
            }
        }

        return $errors;
    }

    /**
     * The board's packCalc: retail sum, cost, saving and what blocks a sale.
     *
     * @param  array{name: string, fit: string, comps: array<string, int>, aiW: string, aiI: string, rec: bool, sold: bool, price: string}  $pack
     * @param  array<string, Item>  $board
     * @return array{retail: int, n: int, price: ?int, cost: int, save: int, errs: list<string>, warn: string, waiting: list<string>, free: bool}
     */
    public function packCalc(array $pack, string $code, array $board): array
    {
        $item = $board[$code] ?? null;
        $free = $item !== null && $item['free'];
        $comps = [];
        foreach ($pack['comps'] as $feature => $qty) {
            $comps[$feature] = Cast::int($qty);
        }
        [$retail, $n] = PricingBoard::retail($comps, $board);
        $cost = PricingBoard::planCost($comps, $item === null || $item['cost'] === null ? null : Cast::int($item['cost']), $board);
        $price = $code === 'new' ? self::number($pack['price']) : ($item === null || $item['price'] === null ? null : Cast::int($item['price']));
        $save = $retail > 0 && $price !== null && $price > 0 ? (int) round((1 - $price / $retail) * 100) : 0;
        $waiting = [];
        foreach (array_keys(array_filter($comps)) as $feature) {
            $f = $board[$feature] ?? null;
            if ($f !== null && ! $f['everywhere'] && ($f['soon'] || ! ($this->featSold[self::k($feature)] ?? $f['sold']))) {
                $waiting[] = PricingBoard::name($f);
            }
        }

        $errs = [];
        if (trim($pack['name']) === '') {
            $errs[] = Cast::string(__('admin.pricing_pk_err_name'));
        }
        if (! $free) {
            if ($price === null || $price < 1000) {
                $errs[] = Cast::string(__('admin.pricing_pk_err_price'));
            } elseif ($price % 1000 !== 0) {
                $errs[] = Cast::string(__('admin.pricing_pk_err_round'));
            } elseif ($price >= $retail && $n > 1) {
                $errs[] = Cast::string(__('admin.pricing_pk_err_retail', ['retail' => self::money($retail)]));
            } elseif ($price < $cost) {
                $errs[] = Cast::string(__('admin.pricing_pk_err_cost', ['cost' => self::money($cost)]));
            }
        }
        $warn = '';
        if ($errs === [] && ! $free && $n > 1) {
            if ($save < self::SAVE_MIN) {
                $warn = Cast::string(__('admin.pricing_pk_warn_low', ['save' => $save, 'min' => self::SAVE_MIN]));
            } elseif ($save > self::SAVE_MAX) {
                $warn = Cast::string(__('admin.pricing_pk_warn_high', ['save' => $save, 'max' => self::SAVE_MAX]));
            }
        }

        return ['retail' => $retail, 'n' => $n, 'price' => $free ? 0 : $price, 'cost' => $cost, 'save' => $save, 'errs' => $errs, 'warn' => $warn, 'waiting' => $waiting, 'free' => $free];
    }

    /**
     * The board's dlgCalc: the numbers the dialog shows and what is wrong with it.
     *
     * @param  array<string, Item>  $board
     * @return array{price: ?int, old: int, floor: ?int, cust: int, ym: ?int, perMonthYear: ?int, up: bool, minFrom: string, n: ?int, errs: list<string>, retail: int}|null
     */
    public function dialogCalc(array $board): ?array
    {
        $item = $this->dlgCode === '' ? null : ($board[$this->dlgCode] ?? null);
        if ($this->dlgKind === '' || ($this->dlgCode !== '' && $item === null)) {
            return null;
        }
        $price = self::number($this->dlgPrice);
        $old = $item === null ? 0 : Cast::int($item['price']);
        $floor = $item === null ? null : ($item['floor'] === null ? null : Cast::int($item['floor']));
        $cust = $item === null ? 0 : Cast::int($item['customers']);
        $isPlan = $this->dlgKind === 'plan';
        $ym = $isPlan ? self::number($this->dlgYm) : null;
        $n = $isPlan ? null : self::number($this->dlgN);
        $retail = $isPlan && $item !== null ? PricingBoard::retail($item['components'], $board)[0] : 0;

        $errs = [];
        if ($price === null || $price < 1000) {
            $errs[] = 'price';
        } elseif ($price % 1000 !== 0) {
            $errs[] = 'round';
        }
        if ($isPlan && ($ym === null || $ym < 9 || $ym > 12)) {
            $errs[] = 'ym';
        }
        if (! $isPlan) {
            if (trim($this->dlgName) === '' || mb_strlen(trim($this->dlgName)) > self::ADDON_NAME_MAX) {
                $errs[] = 'name';
            }
            if ($n === null || $n < 1) {
                $errs[] = 'n';
            }
        }
        $perMonthYear = $isPlan && $price !== null && $ym !== null ? (int) round($price * $ym / 12) : $price;
        if ($price !== null && $price > 0 && $floor !== null && ($price < $floor || ($isPlan && $perMonthYear !== null && $perMonthYear < $floor))) {
            $errs[] = 'floor';
        }
        if ($isPlan && $price !== null && $price > 0 && $retail > 0 && $price >= $retail) {
            $errs[] = 'retail';
        }
        $up = $price !== null && $price > $old;
        $minFrom = $up && $cust > 0 && $this->dlgMode !== 'new_only'
            ? CarbonImmutable::now(self::TIMEZONE)->addDays(CatalogSettings::noticeDays())->format('Y-m-d')
            : $this->today();
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->dlgFrom) !== 1 || $this->dlgFrom < $this->today()) {
            $errs[] = 'from';
        } elseif ($this->dlgFrom < $minFrom) {
            $errs[] = 'notice';
        }
        if ($isPlan && $item !== null && $price === $old && $ym === $item['yearly']) {
            $errs[] = 'same';
        }

        return compact('price', 'old', 'floor', 'cust', 'ym', 'perMonthYear', 'up', 'minFrom', 'n', 'errs', 'retail');
    }

    // ------------------------------------------------------------------ writes of the batch

    /** @param  array<string, Item>  $board */
    private function saveFeatures(User $actor, array $board): void
    {
        foreach ($this->featPrice as $key => $typed) {
            $code = self::c($key);
            if (! isset($board[$code])) {
                continue;
            }
            $price = self::number($typed);
            if ($price !== null && $price !== $board[$code]['price'] && ! $board[$code]['everywhere']) {
                app(SchedulePrice::class)->handle($actor, $code, ['price_vnd' => $price, 'effective_from' => null]);
            }
            $sold = (bool) ($this->featSold[$key] ?? false);
            if ($sold !== $board[$code]['sold']) {
                app(SaveItem::class)->update($actor, $code, ['is_sold' => $sold]);
            }
        }
    }

    /** @param  array<string, Item>  $board */
    private function savePacks(User $actor, array $board): void
    {
        $saved = $this->savedOf('packs');
        foreach ($this->packs as $key => $pack) {
            if (isset($saved[$key]) && $saved[$key] == $pack) {
                continue;
            }
            $name = trim($pack['name']);
            $code = self::c($key);
            if ($key === 'new') {
                $plan = app(PlatformPlans::class)->create($actor, $name, false);
                $code = 'plan.'.$plan->key;
                $was = null;
            } else {
                $was = Cast::arr($saved[$key] ?? []);
                $plan = Plan::query()->where('key', Cast::string($board[$code]['plan_key'] ?? ''))->first();
                abort_if($plan === null, 404);
                if ($name !== Cast::string($was['name'] ?? '')) {
                    app(PlatformPlans::class)->update($actor, $plan, $name, $plan->is_active);
                }
            }

            $text = ['name' => $name, 'fit' => trim($pack['fit'])];
            app(SaveItemText::class)->handle($actor, $code, 'vi', $text);

            $comps = array_filter(array_map(fn (mixed $q): int => Cast::int($q), $pack['comps']), fn (int $q): bool => $q > 0);
            if ($was === null || $comps != Cast::arr($was['comps'] ?? [])) {
                app(SavePlanComposition::class)->handle($actor, $code, $comps);
            }

            $data = [
                'ai_words_monthly' => self::number($pack['aiW']),
                'ai_images_monthly' => self::number($pack['aiI']),
                'is_recommended' => $pack['rec'],
            ];
            app(SaveItem::class)->update($actor, $code, $data);

            if ($was === null) {
                $price = self::number($pack['price']);
                if ($price !== null) {
                    app(SchedulePrice::class)->handle($actor, $code, ['price_vnd' => $price, 'effective_from' => null]);
                }
            }
            if ($pack['sold'] !== (bool) ($was['sold'] ?? false)) {
                app(PlatformPlans::class)->update($actor, $plan->fresh() ?? $plan, $name, $pack['sold']);
            }
        }
    }

    private function saveAddons(User $actor): void
    {
        $sold = $this->savedOf('addSold');
        $rec = $this->savedOf('addRec');
        // switches off first, so a suggestion moved within a book never meets two on at once
        foreach ([false, true] as $on) {
            foreach ($this->addRec as $key => $value) {
                if ($value === $on && $value !== (bool) ($rec[$key] ?? false)) {
                    app(SaveItem::class)->update($actor, self::c($key), ['is_recommended' => $value]);
                }
            }
        }
        foreach ($this->addSold as $key => $value) {
            if ($value !== (bool) ($sold[$key] ?? false)) {
                app(SaveItem::class)->update($actor, self::c($key), ['is_sold' => $value]);
            }
        }
    }

    private function saveTexts(User $actor): void
    {
        $saved = $this->savedOf('tr');
        foreach ($this->tr as $locale => $plans) {
            foreach ($plans as $key => $text) {
                $was = Cast::arr(Cast::arr($saved[$locale] ?? [])[$key] ?? []);
                if ($was == $text || trim($text['name']) === '') {
                    continue;
                }
                app(SaveItemText::class)->handle($actor, self::c($key), $locale, [
                    'name' => $text['name'],
                    'fit' => $text['fit'],
                    'benefits' => array_values(array_filter(array_map('trim', explode("\n", $text['ben'])), fn (string $l): bool => $l !== '')),
                ]);
            }
        }
    }

    // ------------------------------------------------------------------ helpers

    private function openDialog(string $kind, string $code): void
    {
        $this->dlgKind = $kind;
        $this->dlgCode = $code;
        $this->dlgBook = '';
        $this->dlgRecurrence = '';
        $this->dlgName = '';
        $this->dlgN = '';
        $this->dlgPrice = '';
        $this->dlgYm = '';
        $this->dlgMode = 'renewal';
        $this->dlgTried = false;
        $this->dlgFail = '';
        $this->dlgOpen = true;
    }

    /**
     * A refusal of the catalog, in the board's words where the board has them.
     *
     * @param  array<string, Item>  $board
     */
    private function refusal(CatalogChangeRejected $e, array $board): string
    {
        $d = $e->details;
        // item codes named in a refusal, as the board names them
        $names = fn (mixed $codes): string => implode(', ', array_map(
            fn (string $c): string => isset($board[$c]) ? PricingBoard::name($board[$c]) : $c, Cast::strings($codes)));
        $text = match ($e->reason) {
            'below_floor' => __($this->dlgKind === 'plan' ? 'admin.pricing_err_floor_plan' : 'admin.pricing_err_floor', ['floor' => self::money(Cast::int($d['floor_vnd'] ?? 0))]),
            'not_below_retail' => __('admin.pricing_err_retail', ['retail' => self::money(Cast::int($d['retail_vnd'] ?? 0))]),
            'notice' => __('admin.pricing_err_notice', ['days' => Cast::int($d['days'] ?? CatalogSettings::noticeDays()),
                'date' => self::date(Cast::string($d['earliest'] ?? ''))]),
            'past' => __('admin.pricing_err_from'),
            'name_required' => __('admin.pricing_pk_err_name'),
            'name_too_long', 'fit_too_long' => __('admin.pricing_err_too_long', ['max' => Cast::int($d['max'] ?? self::NAME_MAX)]),
            'benefits_count' => __('admin.pricing_tr_ben_err'),
            'schedule_pending' => __('admin.pricing_err_schedule_pending'),
            'components_unpriced' => __('admin.pricing_err_unpriced', ['list' => $names($d['codes'] ?? [])]),
            'coming_soon' => __('admin.pricing_err_coming_soon'),
            'identity_fixed' => __('admin.pricing_err_identity_fixed'),
            'in_plans' => __('admin.pricing_err_in_plans'),
            'in_plans_on_sale' => __('admin.pricing_err_in_plans_on_sale', ['list' => $names($d['plans'] ?? [])]),
            'plan_has_customers' => __('admin.pricing_err_has_customers', ['plan' => $names([$d['plan'] ?? ''])]),
            'plan_customers_lose_features' => __('admin.pricing_err_lose_features', ['list' => $names($d['plans'] ?? [])]),
            'component_coming_soon' => __('admin.pricing_err_comp_soon', ['list' => $names($d['codes'] ?? [])]),
            default => __('admin.pricing_err_other'),
        };

        return Cast::string($text);
    }

    /**
     * What was typed over what was read again, for the keys that are still there (and a draft).
     *
     * @template T
     *
     * @param  array<string, T>  $fresh
     * @param  array<string, T>  $typed
     * @return array<string, T>
     */
    private static function keep(array $fresh, array $typed, ?string $draft = null): array
    {
        foreach ($typed as $key => $value) {
            if (array_key_exists($key, $fresh) || $key === $draft) {
                $fresh[$key] = $value;
            }
        }

        return $fresh;
    }

    /** An item's code as the working copy keys it: without dots, so a wire:model path can name it. */
    public static function k(string $code): string
    {
        return str_replace('.', ':', $code);
    }

    /** The item code behind a working-copy key (codes never hold ':'). */
    public static function c(string $key): string
    {
        return str_replace(':', '.', $key);
    }

    /** @return array<string, Item> */
    private function board(): array
    {
        return app(PricingBoard::class)->read();
    }

    private function viewer(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User && app(PricingBoard::class)->canView($user), 403);

        return $user;
    }

    private function operator(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User && app(PricingBoard::class)->canEdit($user), 403);

        return $user;
    }

    private function say(string $text, string $tone = 'success'): void
    {
        $this->toast = $text;
        $this->toastTone = $tone;
        $this->toastSeq++;
    }

    private function today(): string
    {
        return CarbonImmutable::now(self::TIMEZONE)->format('Y-m-d');
    }

    private function firstNextMonth(): string
    {
        return CarbonImmutable::now(self::TIMEZONE)->startOfMonth()->addMonth()->format('Y-m-d');
    }

    /** A whole number of đồng as typed ("490.000", "490000 ₫"), or null when there is none. */
    public static function number(string $typed): ?int
    {
        $digits = preg_replace('/\D+/', '', $typed) ?? '';
        if ($digits === '' || strlen($digits) > 13) {
            return null;
        }

        return (int) $digits;
    }

    public static function money(int|float $vnd): string
    {
        return Number::format((int) round($vnd), locale: app()->getLocale()).' ₫';
    }

    public static function date(string $at): string
    {
        try {
            return CarbonImmutable::parse($at)->setTimezone(self::TIMEZONE)->format('d/m/Y');
        } catch (Throwable) {
            return '';
        }
    }
}
