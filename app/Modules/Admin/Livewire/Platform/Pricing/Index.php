<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Platform\Pricing;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Support\Plans\PlanAccess;
use App\Modules\Admin\Support\Plans\PlanFeatureText;
use App\Modules\Admin\Support\PlatformPlans;
use App\Modules\Admin\Support\PricePage;
use App\Modules\Admin\Support\Pricing\MoneyInput;
use App\Modules\Admin\Support\Pricing\PlanTextsAiRun;
use App\Modules\Admin\Support\Pricing\PricingBoard;
use App\Modules\Billing\Actions\CancelScheduledPrice;
use App\Modules\Billing\Actions\SaveItem;
use App\Modules\Billing\Actions\SaveItemText;
use App\Modules\Billing\Actions\SavePlanComposition;
use App\Modules\Billing\Actions\SchedulePrice;
use App\Modules\Billing\Exceptions\CatalogChangeRejected;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\PriceTiers;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\BoundedRead;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Exceptions\FeatureChangeRejectedException;
use App\Modules\Tenancy\Exceptions\PlanChangeRejectedException;
use App\Modules\Tenancy\Models\Plan;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use PDOException;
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
 * «Lưu» writes only the fields changed since the page read them (the copy in `saved`), and refuses the
 * whole batch, keeping what was typed, when someone else saved one of those fields in the meantime: a
 * second member's save never puts back the values the first one replaced. The check runs in the
 * transaction that writes, after the rows it reads are locked. A field typed keeps the value it was typed
 * over as its base through any later read of the page (a dialog's save, «Thử lại»); a field not typed
 * takes what the new read holds. The dialog does the same with its own copy (`dlgWas`), and «Hủy lịch
 * này» cancels only the change the page showed.
 *
 * A feature sold by the unit also has price tiers («Bậc giá»: from unit N on, each unit at the tier's price).
 * Their dialog changes the page's draft only; «Lưu» writes them with the feature's price in one new price
 * row, and names them to the catalog only when this page changed them, so a price saved alone keeps the
 * tiers its row has.
 *
 * Every public method checks the member first (the livewire/update endpoint skips route middleware): a
 * write needs platform.billing.manage, checked again by each Action; staff with platform.tenants.view
 * read the page only. The browser may set only the fields the page shows, as strings of the shape each
 * field holds (updating()); what a write acts on is taken from the server's own read.
 *
 * @phpstan-import-type Item from PricingBoard
 *
 * @phpstan-type Pack array{name: string, fit: string, comps: array<string, int>, aiW: string, aiI: string, rec: bool, sold: bool, price: string}
 * @phpstan-type Cell array{name: string, fit: string, ben: string, approve: bool, ai?: bool}
 * @phpstan-type DialogCopy array{name?: string, price?: ?int, ym?: ?int}
 * @phpstan-type Tier array{from: int, vnd: int|null}
 * @phpstan-type TierCalc array{code: string, name: string, unit: string, price: int, rows: list<array{from: ?int, vnd: ?int, fromErr: string, vndErr: string}>, errs: int, example: array{0: string, 1: string}|null}
 * @phpstan-type Copy array{featPrice: array<string, string>, featTiers: array<string, list<Tier>>, featSold: array<string, bool>, packs: array<string, Pack>, addSold: array<string, bool>, addRec: array<string, bool>, addBook: array<string, string>, tr: array<string, array<string, Cell>>}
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

    /**
     * The most AI calls one member's «Dịch bằng AI» makes in an hour, so dropping the answers and asking again
     * cannot go on without end. Translating the whole catalog once stays under it: a Vietnamese source text of
     * full length (TYPED_MAX characters of benefits, the name, «Phù hợp với») is about 470 words, so a call of
     * 4,000 words (`bs-ai.translate.max_words`) takes 8 such plans, and even PricingBoard::MAX_ITEMS of them in
     * 3 languages are 189 calls. A cell at a time, it is 66 plans in 3 languages.
     */
    public const int AI_CALLS_AN_HOUR = 200;

    /** The longest text the browser may put in a field of the page (a benefits list of 12 lines included). */
    private const int TYPED_MAX = 2000;

    #[Url(except: 'feats')]
    public string $tab = 'feats';

    /** @var array<string, string> feature code → its monthly price as typed */
    public array $featPrice = [];

    /** @var array<string, list<Tier>> feature code → its price tiers as applied in the draft; only a feature sold by the unit has a key */
    #[Locked]
    public array $featTiers = [];

    /** @var array<string, bool> feature code → «Đang bán lẻ» */
    #[Locked]
    public array $featSold = [];

    /** @var array<string, string> feature code → why the catalog refused it at the last «Lưu», shown on its row */
    #[Locked]
    public array $ftFail = [];

    /** @var array<string, Pack> plan code (or "new") → the plan as edited */
    public array $packs = [];

    #[Locked]
    public string $pkSel = '';

    /** @var array<string, bool> AI pack code → «Đang bán» */
    #[Locked]
    public array $addSold = [];

    /** @var array<string, bool> AI pack code → «Gợi ý chọn» */
    #[Locked]
    public array $addRec = [];

    /** @var array<string, array<string, Cell>> locale → plan code → the text as edited */
    public array $tr = [];

    #[Locked]
    public string $trPlan = '';

    #[Locked]
    public string $trLoc = 'en';

    /** @var list<array{string, string}> the empty cells «Dịch bằng AI» has still to ask for: language, plan */
    #[Locked]
    public array $aiQueue = [];

    /** How many cells the running «Dịch bằng AI» has filled. */
    #[Locked]
    public int $aiDone = 0;

    /** @var list<string> plan codes whose «Lịch sử» is open */
    #[Locked]
    public array $histOpen = [];

    /** Whether «Lưu» was pressed with an error left (the board shows a plan's errors from then on). */
    #[Locked]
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

    #[Locked]
    public bool $dlgTried = false;

    /** A refusal the server gave the dialog's last save, already in words. */
    #[Locked]
    public string $dlgFail = '';

    /** @var DialogCopy what the dialog read when it opened (the stored name, price, months), to tell what changed */
    #[Locked]
    public array $dlgWas = [];

    // ---- the «Bậc giá» dialog of a feature ----
    public bool $tdOpen = false;

    #[Locked]
    public string $tdKey = '';

    /** @var list<array{from: string, vnd: string}> the tiers as typed; a row is added or removed only through the methods */
    public array $tdRows = [];

    /** Whether the dialog shows what is wrong with its fields: after «Áp dụng», or opened on a tier to put right. */
    #[Locked]
    public bool $tdTried = false;

    /** @var array<string, mixed> what the page loaded (a Copy), to tell what changed */
    #[Locked]
    public array $saved = [];

    #[Locked]
    public string $toast = '';

    #[Locked]
    public string $toastTone = 'success';

    #[Locked]
    public int $toastSeq = 0;

    /** @var array<string, Item>|null the catalog as read in this request, so one request reads it once */
    private ?array $memo = null;

    /** The item a write of this request is about, to word a refusal that does not name it. */
    private string $writing = '';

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

    /**
     * Only the fields the page shows may be set from the browser, each as a string of its own size; the
     * rest (switches, the selected plan or cell, the open history) change through the methods.
     *
     * @throws AuthorizationException
     */
    public function updating(string $property, mixed $value): void
    {
        $ok = match (true) {
            $property === 'tab' => is_string($value) && in_array($value, self::TABS, true),
            in_array($property, ['dlgName', 'dlgN', 'dlgPrice', 'dlgYm', 'dlgFrom'], true) => is_string($value) && mb_strlen($value) <= 200,
            $property === 'dlgMode' => in_array($value, ['renewal', 'new_only'], true),
            in_array($property, ['dlgOpen', 'tdOpen'], true) => is_bool($value),
            preg_match('/^tdRows\.(\d)\.(?:from|vnd)\z/', $property, $m) === 1 => isset($this->tdRows[(int) $m[1]]) && is_string($value) && $value !== '__rm__' && mb_strlen($value) <= 200,
            default => $this->typedField($property, $value),
        };
        if (! $ok) {
            throw new AuthorizationException;
        }
    }

    /** A feature's price typed again: why its last save was refused is no longer about what the row says. */
    public function updatedFeatPrice(mixed $value, ?string $key = null): void
    {
        unset($this->ftFail[$key ?? '']);
    }

    /** A translation emptied by staff holds nothing of the AI any more: what is typed next is their own text. */
    public function updatedTr(mixed $value, ?string $key = null): void
    {
        [$locale, $plan] = [...explode('.', $key ?? ''), '', ''];
        $cell = $this->tr[$locale][$plan] ?? null;
        if ($cell !== null && ($cell['ai'] ?? false) && trim($cell['name'].$cell['fit'].$cell['ben']) === '') {
            $this->tr[$locale][$plan]['ai'] = false;
        }
    }

    public function setTab(string $tab): void
    {
        $this->viewer();
        if (in_array($tab, self::TABS, true)) {
            $this->tab = $tab;
        }
    }

    /** «Thử lại» after the board failed to load: what was typed stays (load's keepEdits). */
    public function retry(): void
    {
        $this->viewer();
        $this->memo = null;
        $this->load(keepEdits: true);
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

    /**
     * The «Bậc giá» dialog of a feature sold by the unit, on the draft's tiers. With a tier that breaks a rule
     * against the unit price as typed or the floor of now, it opens on that field, marked wrong.
     */
    public function openTiers(string $code): void
    {
        $this->operator();
        $key = self::k($code);
        $item = $this->board()[self::c($key)] ?? null;
        abort_if($item === null || PricingBoard::unit($item) === null || ! array_key_exists($key, $this->featTiers), 404);

        $tiers = $this->featTiers[$key];
        $fault = self::tierFault($tiers, MoneyInput::parse($this->featPrice[$key] ?? ''), $item['floor'] ?? 0);
        $this->tdKey = $key;
        $this->tdRows = self::typedTiers($tiers);
        $this->tdTried = $fault !== null;
        $this->tdOpen = true;
        if ($tiers !== []) {
            $this->focusTier($fault ?? 'gb-td-f0');
        }
    }

    /** «Thêm bậc giá» in the dialog: a row from the unit after the last one's, up to PriceTiers::MAX_TIERS. */
    public function addTier(): void
    {
        $this->operator();
        $n = count($this->tdRows);
        if (! array_key_exists($this->tdKey, $this->featTiers) || $n >= PriceTiers::MAX_TIERS) {
            return;
        }
        $last = $n === 0 ? 1 : (MoneyInput::parse($this->tdRows[$n - 1]['from']) ?? $n + 1);
        $this->tdRows[] = ['from' => (string) ($last + 1), 'vnd' => ''];
        $this->focusTier('gb-td-v'.$n);
    }

    /** The bin of a row. The focus goes to the row that takes its place, the last one, or «Thêm bậc giá». */
    public function removeTier(int $i): void
    {
        $this->operator();
        if (! isset($this->tdRows[$i])) {
            return;
        }
        $rows = $this->tdRows;
        unset($rows[$i]);
        $this->tdRows = array_values($rows);
        $this->focusTier($this->tdRows === [] ? 'gb-td-add' : 'gb-td-rm'.min($i, count($this->tdRows) - 1));
    }

    /** «Áp dụng»: the tiers go to the page's draft, written with the price by «Lưu»; a wrong field keeps the dialog open. */
    public function applyTiers(): void
    {
        $this->operator();
        $calc = $this->tierCalc($this->board());
        if ($calc === null) {
            $this->tdOpen = false;

            return;
        }
        $tiers = [];
        foreach ($calc['rows'] as $i => $row) {
            if ($row['fromErr'] !== '' || $row['vndErr'] !== '' || $row['from'] === null || $row['vnd'] === null) {
                $this->tdTried = true;
                $this->focusTier(($row['fromErr'] !== '' ? 'gb-td-f' : 'gb-td-v').$i);

                return;
            }
            $tiers[] = ['from' => $row['from'], 'vnd' => $row['vnd']];
        }
        $this->tdOpen = false;
        if ($tiers === $this->featTiers[$this->tdKey]) {
            return;
        }
        $this->featTiers[$this->tdKey] = $tiers;
        unset($this->ftFail[$this->tdKey]);
        $this->say(Cast::string(__('admin.pricing_toast_tiers', ['name' => $calc['name']])));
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
        $this->focusOn($this->pkSel === '' ? 'gb-panel' : 'gb-pk-h', keep: false);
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
            if ($flag === 'sold' && ! $this->packs[$this->pkSel][$flag]) {
                $this->focusOn('gb-pk-h'); // a plan that cannot be sold locks the switch once it is off
            }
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
                // one suggestion per book, as the catalog keeps it (SaveItem clears the others of the book)
                $books = $this->savedOf('addBook');
                $book = Cast::string($books[$code] ?? '');
                foreach (array_keys($this->addRec) as $other) {
                    if (Cast::string($books[$other] ?? '') === $book) {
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

    /** «Duyệt bản dịch»: the translation as shown goes live with «Lưu» (SaveItemText::approve). */
    public function approveCell(): void
    {
        $this->operator();
        if ($this->trLoc === 'vi' || ! isset($this->tr[$this->trLoc][$this->trPlan])) {
            return;
        }
        $cell = $this->tr[$this->trLoc][$this->trPlan];
        $lines = count(self::lines($cell['ben']));
        if (trim($cell['name']) === '' || $lines < 3 || $lines > 12) {
            $this->say(Cast::string(__('admin.pricing_tr_approve_err')), 'error');

            return;
        }
        $this->tr[$this->trLoc][$this->trPlan]['approve'] = true;
        $this->focusOn("gb-tr-cell-{$this->trPlan}-{$this->trLoc}", keep: false);
    }

    /** «Dịch ô này bằng AI»: the open cell, while it is empty. */
    public function translateCell(): void
    {
        $this->operator();
        $this->aiDone = 0;
        $this->aiQueue = array_values(array_filter($this->emptyCells(), fn (array $cell): bool => $cell === [$this->trLoc, $this->trPlan]));
        $this->askAi(tell: false);
    }

    /** «Dịch bằng AI N ô còn trống»: a language per request, so none waits for all of them. */
    public function translateMissing(): void
    {
        $this->operator();
        $this->aiDone = 0;
        $this->aiQueue = $this->emptyCells();
        $this->askAi(tell: true);
    }

    /** The next language of «Dịch bằng AI N ô còn trống» (the page asks for it when one is done). */
    public function translateNext(): void
    {
        $this->operator();
        $this->askAi(tell: true);
    }

    public function resetChanges(): void
    {
        $this->viewer();
        $this->aiQueue = [];
        $this->tried = false;
        $this->load();
        $this->focusOn($this->savedPlace());
    }

    /** «Lưu»: every change of the page, all of it or none. */
    public function save(): void
    {
        $actor = $this->operator();
        $parts = $this->dirtyParts();
        $this->pkFail = '';
        $this->ftFail = [];
        if (array_filter($parts) === []) {
            return;
        }
        $this->focusOn($this->savedPlace()); // refused: the button keeps it; saved: the bar is gone
        $board = $this->board();
        $errors = $this->batchErrors($board);
        if ($errors !== []) {
            $this->tried = true;
            foreach ($errors['feats'] ?? [] as $code) {
                // tiers under a floor that rose since «Áp dụng»: the row's check of the price alone says nothing of it
                $price = MoneyInput::parse($this->featPrice[self::k($code)] ?? '');
                $tiers = $this->featTiers[self::k($code)] ?? [];
                if (self::tierAbove($tiers, $price) === null && self::tierFault($tiers, $price, $board[$code]['floor'] ?? 0) !== null) {
                    $this->ftFail[self::k($code)] = Cast::string(__('admin.pricing_err_tiers'));
                }
            }
            $feats = count($errors['feats'] ?? []);
            $this->say(Cast::string($feats > 0
                ? __('admin.pricing_block_feats', ['n' => $feats])
                : __('admin.pricing_block_packs', ['n' => count($errors)])), 'error');

            return;
        }

        try {
            $clash = DB::transaction(function () use ($actor, $parts): array {
                // the rows changed here are locked first, then read again and compared with what the page
                // read: a save that commits meanwhile is seen here, or waits until this one ends
                $this->lockChanged();
                $this->memo = null;
                $board = $this->board();
                $clash = $this->conflicts($board);
                if ($clash !== []) {
                    return $clash;
                }
                if ($parts['ft']) {
                    $this->saveFeatures($actor, $board);
                }
                if ($parts['pk']) {
                    $this->savePacks($actor, $board);
                }
                if ($parts['add']) {
                    $this->saveAddons($actor, $board);
                }
                if ($parts['tr']) {
                    $this->saveTexts($actor, $board);
                }

                return [];
            });
        } catch (CatalogChangeRejected $e) {
            $text = $this->refusal($e, $this->board());
            if (in_array($e->reason, ['plan_customers_lose_features', 'plan_has_customers', 'plan_not_composed', 'component_coming_soon', 'one_base'], true)) {
                // a refusal of a plan's features: shown on the plan as well, in «Dựng gói»
                $plans = Cast::strings($e->details['plans'] ?? [$e->details['plan'] ?? $this->writing]);
                $this->failOnPlan($text, $plans[0] ?? $this->writing);
            } elseif (array_key_exists(self::k($this->writing), $this->featPrice)) {
                // a refusal of a feature: shown on its row as well, in «Giá tính năng»
                $this->ftFail = [self::k($this->writing) => $text];
                $this->tab = 'feats';
            }
            $this->say($text, 'error');

            return;
        } catch (PlanChangeRejectedException $e) {
            $text = $this->planRefusal($e->reason, $this->board());
            if ($e->reason === 'plan_not_ready') {
                $this->failOnPlan($text, $this->writing);
            }
            $this->say($text, 'error');

            return;
        } catch (FeatureChangeRejectedException) {
            $this->say(Cast::string(__('admin.pricing_err_other')), 'error');

            return;
        } catch (QueryException|DeadlockException $e) {
            // another save took the same rows at the same moment: nothing was written, what was typed stays
            $this->say(self::busy($e), 'error');

            return;
        }
        if ($clash !== []) {
            $this->say(Cast::string(__('admin.pricing_err_conflict', ['list' => implode(', ', $clash)])), 'error');

            return;
        }

        $this->tried = false;
        $keep = $this->pkSel;
        $this->memo = null;
        $this->load();
        if (isset($this->packs[$keep])) {
            $this->pkSel = $keep;
        }
        $this->say(Cast::string(__(PricePage::enabled() ? 'admin.pricing_toast_saved_public' : 'admin.pricing_toast_saved')));
    }

    // ------------------------------------------------------------------ «Lịch đổi giá»

    public function toggleHistory(string $code): void
    {
        $this->viewer();
        if (($this->board()[$code]['kind'] ?? null) !== 'plan') {
            return;
        }
        $this->histOpen = in_array($code, $this->histOpen, true)
            ? array_values(array_diff($this->histOpen, [$code]))
            : [...$this->histOpen, $code];
    }

    /**
     * «Hủy lịch này» of the change the page shows: its price and its start, as listed. Under the item's
     * lock, the change waiting must still be that one; else someone changed the schedule since and nothing
     * is cancelled.
     */
    public function cancelSchedule(string $code, int $price, string $from): void
    {
        $actor = $this->operator();
        $item = $this->board()[$code] ?? null;
        abort_if($item === null || $item['kind'] !== 'plan', 404);

        $history = "gb-pr-hist-{$code}";
        try {
            $this->writing = $code;
            $done = DB::transaction(function () use ($actor, $code, $price, $from): bool {
                $pending = Catalog::pendingPrice(Cast::int(Catalog::lockItem($code)->id));
                if ($pending === null || Cast::int($pending->price_vnd) !== $price || ! self::sameInstant(Cast::string($pending->effective_from), $from)) {
                    return false;
                }
                app(CancelScheduledPrice::class)->handle($actor, $code);

                return true;
            });
        } catch (CatalogChangeRejected $e) {
            $this->say($this->refusal($e, $this->board()), 'error');
            $this->focusOn($history);

            return;
        } catch (QueryException|DeadlockException $e) {
            $this->say(self::busy($e), 'error');
            $this->focusOn($history);

            return;
        }
        $this->memo = null;
        $this->focusOn($history, keep: ! $done);
        if (! $done) {
            $this->say(Cast::string(__('admin.pricing_err_conflict', ['list' => PricingBoard::name($item)])), 'error');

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
        $this->dlgWas = ['price' => $item['price'], 'ym' => $item['yearly']];
        $this->dlgPrice = $item['price'] === null ? '' : (string) $item['price'];
        $this->dlgYm = (string) ($item['yearly'] ?? 12);
        $this->dlgFrom = $this->firstFrom($item['customers']);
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
        $this->dlgRecurrence = $item['recurrence'];
        $this->dlgBook = Cast::string($item['book']);
        $this->dlgName = PricingBoard::name($item);
        $this->dlgWas = ['name' => $this->dlgName, 'price' => $item['price']];
        $this->dlgN = $item['units'] === null ? '' : (string) $item['units'];
        $this->dlgPrice = $item['price'] === null ? '' : (string) $item['price'];
        $this->dlgFrom = $this->firstFrom($item['customers']);
    }

    /**
     * The dialog's «Hẹn đổi giá» / «Áp dụng từ hôm nay» / «Thêm gói» / «Cập nhật». It writes only what was
     * changed in it since it opened (`dlgWas`), and refuses, keeping what was typed, when someone else
     * changed one of those values meanwhile: checked under the item's lock, in the transaction that writes.
     */
    public function saveDialog(): void
    {
        $actor = $this->operator();
        $this->dlgFail = '';
        $calc = $this->dialogCalc($this->board());
        if ($calc === null) {
            $this->dlgOpen = false;

            return;
        }
        if ($calc['errs'] !== [] || $calc['price'] === null) {
            $this->dlgTried = true;
            $this->focusOn('gb-d-p');

            return;
        }

        $from = $this->dlgFrom === $this->today() ? null : CarbonImmutable::createFromFormat('!Y-m-d', $this->dlgFrom, self::TIMEZONE);
        $price = ['effective_from' => $from, 'apply_to' => $this->dlgMode === 'new_only' ? 'new_only' : 'renewal'];
        $name = trim($this->dlgName);

        try {
            $text = DB::transaction(function () use ($actor, $calc, $from, $price, $name): ?string {
                if ($this->dlgCode !== '') {
                    Catalog::lockItem($this->dlgCode);
                }
                $this->memo = null;
                $board = $this->board();

                return $this->dlgKind === 'plan'
                    ? $this->writePlanPrice($actor, $board, $calc, $price, $from)
                    : $this->writeAddon($actor, $board, $calc, $price, $name);
            });
        } catch (CatalogChangeRejected $e) {
            $this->dlgTried = true;
            $this->dlgFail = $this->refusal($e, $this->board());
            $this->focusOn('gb-d-p');

            return;
        } catch (QueryException|DeadlockException $e) {
            $this->dlgTried = true;
            $this->dlgFail = self::busy($e);
            $this->focusOn('gb-d-p');

            return;
        }
        if ($text === null) {
            // someone else changed what this dialog changes since it opened: nothing written, the typed values stay
            $this->dlgTried = true;
            $item = $this->board()[$this->dlgCode] ?? null;
            $this->dlgFail = Cast::string(__('admin.pricing_err_conflict', ['list' => $item === null ? $name : PricingBoard::name($item)]));
            $this->focusOn('gb-d-p');

            return;
        }

        $this->dlgOpen = false;
        $this->memo = null;
        $this->load(keepEdits: true);
        $this->say($text);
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
        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = 'feats';
        }

        $failed = false;
        $board = [];
        $history = [];
        if ($canView) {
            try {
                [$board, $history] = app(BoundedRead::class)->run(function () use ($access): array {
                    $board = $this->memo ?? $access->read();
                    // only plans the catalog has, each once: the list is the server's, but a stale one may name a plan gone since
                    $plans = array_keys(array_filter($board, fn (array $i): bool => $i['kind'] === 'plan'));
                    $this->histOpen = array_values(array_intersect($plans, array_unique($this->histOpen)));
                    $ids = array_map(fn (string $code): int => $board[$code]['id'], $this->histOpen);
                    $byId = $access->histories($ids);
                    $history = [];
                    foreach ($this->histOpen as $code) {
                        $history[$code] = $byId[$board[$code]['id']] ?? [];
                    }

                    return [$board, $history];
                });
                $this->memo = $board;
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

        $calcs = [];
        if (! $failed) {
            foreach ($this->packs as $key => $pack) {
                $calcs[$key] = $this->packCalc($pack, self::c($key), $board);
            }
        }

        $view = view('admin::livewire.platform.pricing.index', [
            'canView' => $canView,
            'canEdit' => $canEdit,
            'group' => app(PlanAccess::class)->groupName($user),
            'failed' => $failed,
            'board' => $board,
            'history' => $history,
            'calcs' => $calcs,
            'dirty' => $failed ? [] : array_keys(array_filter($this->dirtyParts())),
            'packErrors' => $failed ? [] : $this->batchErrors($board, $calcs),
            'dlg' => $this->dlgOpen && ! $failed ? $this->dialogCalc($board) : null,
            'aiOn' => PlanTextsAiRun::available(),
            'aiEmpty' => $this->tab === 'langs' && $canEdit && ! $failed ? $this->emptyCells() : [],
            'td' => $this->tdKey !== '' && ! $failed ? $this->tierCalc($board) : null,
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
            if (! $keepEdits) {
                $this->saved = [];
            }

            return;
        }
        $this->memo = $board;
        $this->fillCopy($board, $keepEdits);
    }

    /**
     * The working copy of a catalog read: what the page edits, and what it compares the edits with.
     *
     * @param  array<string, Item>  $board
     * @return Copy
     */
    private static function copyOf(array $board): array
    {
        $featPrice = $featTiers = $featSold = $addSold = $addRec = $addBook = $packs = [];
        $tr = array_fill_keys(PricingBoard::LOCALES, []);
        foreach ($board as $code => $item) {
            // the working copy is keyed without dots, so a wire:model path can name an item
            $key = self::k($code);
            if ($item['kind'] === 'feature') {
                $featPrice[$key] = $item['price'] === null ? '' : (string) $item['price'];
                $featSold[$key] = $item['sold'];
                if (PricingBoard::unit($item) !== null) {
                    $featTiers[$key] = $item['tiers'];
                }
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
                    $tr[$loc][$key] = ['name' => $t['name'] ?? '', 'fit' => $t['fit'] ?? '', 'ben' => implode("\n", $t['benefits'] ?? []), 'approve' => false, 'ai' => false];
                }
            }
        }

        return compact('featPrice', 'featTiers', 'featSold', 'packs', 'addSold', 'addRec', 'addBook', 'tr');
    }

    /**
     * Start the working copy from a read. With $keepEdits (a dialog's save, «Thử lại») what was typed
     * stays: see rebase().
     *
     * @param  array<string, Item>  $board
     */
    private function fillCopy(array $board, bool $keepEdits): void
    {
        $copy = $base = self::copyOf($board);
        if ($keepEdits && $this->saved !== []) {
            [$copy, $base] = $this->rebase($copy);
        }
        $this->saved = $base;
        $this->featPrice = $copy['featPrice'];
        $this->featTiers = $copy['featTiers'];
        $this->ftFail = [];
        $this->featSold = $copy['featSold'];
        $this->packs = $copy['packs'];
        $this->addSold = $copy['addSold'];
        $this->addRec = $copy['addRec'];
        $this->tr = $copy['tr'];
        if (! isset($this->packs[$this->pkSel])) {
            $this->pkSel = Cast::string(array_key_first($this->packs), '');
        }
        if (! isset($this->tr['vi'][$this->trPlan])) {
            $this->trPlan = $this->pkSel === 'new' ? Cast::string(array_key_first($copy['packs']), '') : $this->pkSel;
        }
    }

    /**
     * What was typed, over a new read: a field typed since the page read it (it differs from `saved`)
     * keeps its typed value AND the value it was typed over as its base, so conflicts() still sees a
     * change someone else saved to it meanwhile; any other field takes the new read, as shown and as base,
     * so «Lưu» never writes back an old value the user did not type. A plan's draft stays as typed; a row
     * gone from the catalog goes. A translation marked «Duyệt bản dịch» stays whole: it approves the text
     * the user saw.
     *
     * @param  Copy  $fresh
     * @return array{0: Copy, 1: Copy} what the page shows, and its base
     */
    private function rebase(array $fresh): array
    {
        /** @var Copy $was */
        $was = $this->saved;
        $was += ['featTiers' => []]; // a page opened before the tiers were part of its copy
        $shown = $base = $fresh;
        [$shown['featPrice'], $base['featPrice']] = self::rebaseFlat($fresh['featPrice'], $this->featPrice, $was['featPrice']);
        [$shown['featTiers'], $base['featTiers']] = self::rebaseFlat($fresh['featTiers'], $this->featTiers, $was['featTiers']);
        foreach ($this->featTiers as $key => $tiers) {
            // tiers changed here were set against the price shown with them: that price stays, as shown and as base
            if (isset($base['featTiers'][$key], $was['featTiers'][$key], $was['featPrice'][$key], $this->featPrice[$key]) && $tiers !== $was['featTiers'][$key]) {
                [$shown['featPrice'][$key], $base['featPrice'][$key]] = [$this->featPrice[$key], $was['featPrice'][$key]];
            }
        }
        [$shown['featSold'], $base['featSold']] = self::rebaseFlat($fresh['featSold'], $this->featSold, $was['featSold']);
        [$shown['addSold'], $base['addSold']] = self::rebaseFlat($fresh['addSold'], $this->addSold, $was['addSold']);
        [$shown['addRec'], $base['addRec']] = self::rebaseFlat($fresh['addRec'], $this->addRec, $was['addRec']);
        foreach ($this->packs as $key => $pack) {
            if ($key === 'new') {
                $shown['packs']['new'] = $pack;
            } elseif (isset($fresh['packs'][$key], $was['packs'][$key])) {
                [$shown['packs'][$key], $base['packs'][$key]] = self::rebasePack($fresh['packs'][$key], $pack, $was['packs'][$key]);
            }
        }
        foreach ($this->tr as $locale => $plans) {
            foreach ($plans as $key => $cell) {
                if (! isset($fresh['tr'][$locale][$key], $was['tr'][$locale][$key])) {
                    continue;
                }
                $old = $was['tr'][$locale][$key];
                $new = $fresh['tr'][$locale][$key];
                if ($cell['approve']) {
                    [$shown['tr'][$locale][$key], $base['tr'][$locale][$key]] = [$cell, $old];

                    continue;
                }
                [$name, $bName] = self::pick($cell['name'], $old['name'], $new['name']);
                [$fit, $bFit] = self::pick($cell['fit'], $old['fit'], $new['fit']);
                [$ben, $bBen] = self::pick($cell['ben'], $old['ben'], $new['ben']);
                $shown['tr'][$locale][$key] = ['name' => $name, 'fit' => $fit, 'ben' => $ben, 'approve' => false, 'ai' => ($cell['ai'] ?? false) && $name === $cell['name']];
                $base['tr'][$locale][$key] = ['name' => $bName, 'fit' => $bFit, 'ben' => $bBen, 'approve' => false, 'ai' => false];
            }
        }

        return [$shown, $base];
    }

    /**
     * rebase() for a list of values keyed by item.
     *
     * @template T
     *
     * @param  array<string, T>  $fresh
     * @param  array<string, T>  $typed
     * @param  array<string, T>  $was
     * @return array{0: array<string, T>, 1: array<string, T>}
     */
    private static function rebaseFlat(array $fresh, array $typed, array $was): array
    {
        $base = $fresh;
        foreach ($typed as $key => $value) {
            if (array_key_exists($key, $fresh) && array_key_exists($key, $was) && $value !== $was[$key]) {
                $fresh[$key] = $value;
                $base[$key] = $was[$key];
            }
        }

        return [$fresh, $base];
    }

    /**
     * rebase() for one plan of «Dựng gói», field by field.
     *
     * @param  Pack  $fresh
     * @param  Pack  $typed
     * @param  Pack  $was
     * @return array{0: Pack, 1: Pack}
     */
    private static function rebasePack(array $fresh, array $typed, array $was): array
    {
        [$name, $bName] = self::pick($typed['name'], $was['name'], $fresh['name']);
        [$fit, $bFit] = self::pick($typed['fit'], $was['fit'], $fresh['fit']);
        [$comps, $bComps] = self::pick($typed['comps'], $was['comps'], $fresh['comps']);
        [$aiW, $bAiW] = self::pick($typed['aiW'], $was['aiW'], $fresh['aiW']);
        [$aiI, $bAiI] = self::pick($typed['aiI'], $was['aiI'], $fresh['aiI']);
        [$rec, $bRec] = self::pick($typed['rec'], $was['rec'], $fresh['rec']);
        [$sold, $bSold] = self::pick($typed['sold'], $was['sold'], $fresh['sold']);

        return [
            ['name' => $name, 'fit' => $fit, 'comps' => $comps, 'aiW' => $aiW, 'aiI' => $aiI, 'rec' => $rec, 'sold' => $sold, 'price' => $fresh['price']],
            ['name' => $bName, 'fit' => $bFit, 'comps' => $bComps, 'aiW' => $bAiW, 'aiI' => $bAiI, 'rec' => $bRec, 'sold' => $bSold, 'price' => $fresh['price']],
        ];
    }

    /**
     * One field over a new read: typed (it differs from what was read) → the typed value, on its old base;
     * else the new read, as shown and as base.
     *
     * @template T
     *
     * @param  T  $typed
     * @param  T  $was
     * @param  T  $fresh
     * @return array{0: T, 1: T}
     */
    private static function pick(mixed $typed, mixed $was, mixed $fresh): array
    {
        // a plan's features compare as a set; any other field as typed
        $changed = is_array($typed) ? $typed != $was : $typed !== $was;

        return $changed ? [$typed, $was] : [$fresh, $fresh];
    }

    /**
     * Locks, before any write, every catalog row this «Lưu» changes or its writers lock, in the catalog's
     * lock order (Catalog::lockPlans): the plan rows first, then the plans' items, then the other items in
     * one pass in id order. The other items are those changed (for update) and, shared, the components
     * (as typed and as saved) of every plan changed here, which SavePlanComposition and a plan going on
     * sale read under a shared lock. A «Gợi ý chọn» switched on also locks the items of its kind × book
     * that hold it now (SaveItem clears them), with their plan rows. So no writer of the batch waits on
     * a row it did not lock up front, and the catalog version's row (CatalogSettings::bumpVersion) is the
     * last row it locks.
     */
    private function lockChanged(): void
    {
        $codes = [];
        $shared = [];
        $recOn = [];
        foreach (['featPrice', 'featTiers', 'featSold', 'addSold', 'addRec'] as $part) {
            $was = $this->savedOf($part);
            foreach (Cast::arr($this->{$part}) as $key => $value) {
                if (! array_key_exists($key, $was) || $was[$key] !== $value) {
                    $codes[] = self::c($key);
                    if ($part === 'addRec' && $value === true) {
                        $recOn[] = self::c($key);
                    }
                }
            }
        }
        $was = $this->savedOf('packs');
        foreach ($this->packs as $key => $pack) {
            $before = Cast::arr($was[$key] ?? null);
            if ($key !== 'new' && $before == $pack) {
                continue;
            }
            if ($key !== 'new') {
                $codes[] = self::c($key);
                if ($pack['rec'] && ! Cast::bool($before['rec'] ?? null)) {
                    $recOn[] = self::c($key);
                }
            } elseif ($pack['rec']) {
                // the new plan takes «Gợi ý chọn» from the plan holding it now: lock that one up front too
                $codes = [...$codes, ...DB::table('billing_items')->where('kind', 'plan')->where('is_recommended', true)
                    ->pluck('code')->map(fn (mixed $code): string => Cast::string($code))->all()];
            }
            $shared = [...$shared, ...array_keys(array_filter($pack['comps'], fn (int $q): bool => $q > 0)), ...array_keys(Cast::arr($before['comps'] ?? null))];
        }
        $was = $this->savedOf('tr');
        foreach ($this->tr as $locale => $plans) {
            foreach ($plans as $key => $cell) {
                if ((Cast::arr($was[$locale] ?? [])[$key] ?? null) != $cell) {
                    $codes[] = self::c($key);
                }
            }
        }
        if ($codes === [] && $shared === []) {
            return;
        }
        if ($recOn !== []) {
            $codes = [...$codes, ...DB::table('billing_items as s')->where('s.is_recommended', true)
                ->whereExists(fn (Builder $q): Builder => $q->from('billing_items as o')->whereIn('o.code', $recOn)
                    ->whereColumn('o.kind', 's.kind')->whereRaw('o.book is not distinct from s.book'))
                ->pluck('s.code')->map(fn (mixed $code): string => Cast::string($code))->all()];
        }
        $codes = array_values(array_unique($codes));
        // kind and plan never change: read unlocked, to lock in order
        $rows = DB::table('billing_items')->whereIn('code', array_values(array_unique([...$codes, ...$shared])))->get(['id', 'code', 'plan_id']);
        $changed = array_flip(array_map(fn (string $code): string => mb_strtolower($code), $codes));
        $plans = $planItems = $update = $share = [];
        foreach ($rows as $row) {
            $id = Cast::int($row->id);
            if (! isset($changed[mb_strtolower(Cast::string($row->code))])) {
                $share[] = $id;
            } elseif ($row->plan_id !== null) {
                $plans[] = Cast::int($row->plan_id);
                $planItems[] = $id;
            } else {
                $update[] = $id;
            }
        }
        sort($plans);
        Catalog::lockPlans($plans);
        Catalog::lockItemIds($planItems);
        Catalog::lockItemIds($update, $share);
    }

    /** @return array<string, mixed> */
    private function savedOf(string $part): array
    {
        return Cast::arr($this->saved[$part] ?? []);
    }

    /** A field the page shows, set from the browser: an existing row's field, as a string of a sane size. */
    private function typedField(string $property, mixed $value): bool
    {
        if (! is_string($value) || $value === '__rm__' || mb_strlen($value) > self::TYPED_MAX) { // Livewire reads «__rm__» as «take the key away»
            return false;
        }
        if (preg_match('/^featPrice\.([^.]+)\z/', $property, $m) === 1) {
            return array_key_exists($m[1], $this->featPrice);
        }
        if (preg_match('/^packs\.([^.]+)\.(name|fit|aiW|aiI|price)\z/', $property, $m) === 1) {
            return isset($this->packs[$m[1]]) && ($m[2] !== 'price' || $m[1] === 'new');
        }
        if (preg_match('/^tr\.([^.]+)\.([^.]+)\.(name|fit|ben)\z/', $property, $m) === 1) {
            // the source language's text is edited in «Dựng gói», never in the matrix
            return $m[1] !== 'vi' && isset($this->tr[$m[1]][$m[2]]);
        }

        return false;
    }

    /** @return array{ft: bool, pk: bool, add: bool, tr: bool} */
    private function dirtyParts(): array
    {
        if ($this->saved === []) {
            return ['ft' => false, 'pk' => false, 'add' => false, 'tr' => false];
        }

        return [
            'ft' => $this->featPrice != $this->savedOf('featPrice') || $this->featTiers !== $this->savedOf('featTiers') || $this->featSold != $this->savedOf('featSold'),
            'pk' => $this->packs != $this->savedOf('packs'),
            'add' => $this->addSold != $this->savedOf('addSold') || $this->addRec != $this->savedOf('addRec'),
            'tr' => $this->tr != $this->savedOf('tr'),
        ];
    }

    /**
     * The errors the board shows before a save: a plan's list (name, price, retail, cost) keyed by its code,
     * and "feats" for a feature price that is not a whole amount, too large, under its floor, not a whole
     * thousand or below one of its tiers, and for tiers changed here that break a rule of their dialog.
     *
     * @param  array<string, Item>  $board
     * @param  array<string, array{errs: list<string>}>|null  $calcs  the plans' packCalc, when already made
     * @return array<string, list<string>>
     */
    private function batchErrors(array $board, ?array $calcs = null): array
    {
        $errors = [];
        $saved = $this->savedOf('featPrice');
        $savedTiers = $this->savedOf('featTiers');
        foreach ($this->featPrice as $key => $typed) {
            $code = self::c($key);
            if (! isset($board[$code]) || $board[$code]['everywhere']) {
                continue;
            }
            if (MoneyInput::problem($typed) !== null) {
                $errors['feats'][] = $code;

                continue;
            }
            // board ftBad: a feature on sale whose price is under its floor or not a whole thousand
            $price = MoneyInput::parse($typed);
            $floor = $board[$code]['floor'] ?? 0;
            $tiers = $this->featTiers[$key] ?? [];
            $tiersEdited = $tiers !== ($savedTiers[$key] ?? []);
            $edited = $tiersEdited || $price !== MoneyInput::parse(Cast::string($saved[$key] ?? ''));
            if (($edited || ($this->featSold[$key] ?? false)) && ($price === null || $price < max(1000, $floor) || $price % 1000 !== 0
                || self::tierAbove($tiers, $price) !== null)) {
                $errors['feats'][] = $code;
            } elseif ($tiersEdited ? self::tierFault($tiers, $price, $floor) !== null : ($edited && array_filter($tiers, fn (array $t): bool => $t['vnd'] < $floor) !== [])) {
                // a tier applied when the price or the floor was another, or kept while the floor rose above it
                $errors['feats'][] = $code;
            }
        }
        foreach ($this->packs as $key => $pack) {
            $list = ($calcs[$key] ?? $this->packCalc($pack, self::c($key), $board))['errs'];
            if ($list !== []) {
                $errors[self::c($key)] = $list;
            }
        }

        return $errors;
    }

    /**
     * The board's packCalc: retail sum, cost, saving and what blocks a sale.
     *
     * @param  Pack  $pack
     * @param  array<string, Item>  $board
     * @return array{retail: int, n: int, price: ?int, cost: int, save: int, errs: list<string>, warn: string, waiting: list<string>, free: bool}
     */
    private function packCalc(array $pack, string $code, array $board): array
    {
        $item = $board[$code] ?? null;
        $free = $item !== null && $item['free'];
        $comps = $pack['comps'];
        [$retail, $n] = PricingBoard::retail($comps, $board);
        $cost = PricingBoard::planCost($comps, $item === null ? null : $item['cost'], $board);
        $price = $code === 'new' ? MoneyInput::parse($pack['price']) : ($item === null ? null : $item['price']);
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
            $problem = $code === 'new' ? MoneyInput::problem($pack['price']) : null;
            if ($problem !== null) {
                $errs[] = self::moneyText($problem);
            } elseif ($price === null || $price < 1000) {
                $errs[] = Cast::string(__('admin.pricing_pk_err_price'));
            } elseif ($price % 1000 !== 0) {
                $errs[] = Cast::string(__('admin.pricing_pk_err_round'));
            } elseif ($price >= $retail && $n > 1) {
                $errs[] = Cast::string(__('admin.pricing_pk_err_retail', ['retail' => self::money($retail)]));
            } elseif ($price < $cost) {
                $errs[] = Cast::string(__('admin.pricing_pk_err_cost', ['cost' => self::money($cost)]));
            }
        }
        foreach ([$pack['aiW'], $pack['aiI']] as $typed) {
            $problem = MoneyInput::problem($typed, MoneyInput::MAX_COUNT);
            if ($problem !== null) {
                $errs[] = self::countText($problem);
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

        return ['retail' => $retail, 'n' => $n, 'price' => $free ? 0 : $price, 'cost' => $cost, 'save' => $save, 'errs' => array_values(array_unique($errs)), 'warn' => $warn, 'waiting' => $waiting, 'free' => $free];
    }

    /**
     * The board's dlgCalc: the numbers the dialog shows and what is wrong with it.
     *
     * @param  array<string, Item>  $board
     * @return array{price: ?int, old: int, floor: ?int, cust: int, ym: ?int, perMonthYear: ?int, up: bool, minFrom: string, n: ?int, errs: list<string>, retail: int}|null
     */
    private function dialogCalc(array $board): ?array
    {
        $item = $this->dlgCode === '' ? null : ($board[$this->dlgCode] ?? null);
        if ($this->dlgKind === '' || ($this->dlgCode !== '' && $item === null)) {
            return null;
        }
        $price = MoneyInput::parse($this->dlgPrice);
        $old = $item === null ? 0 : (int) $item['price'];
        $floor = $item === null ? null : $item['floor'];
        $cust = $item === null ? 0 : $item['customers'];
        $isPlan = $this->dlgKind === 'plan';
        $ym = $isPlan ? MoneyInput::parse($this->dlgYm) : null;
        // an existing pack's number of units is fixed (SaveItem::IDENTITY): the stored one, whatever was typed
        $n = $isPlan ? null : ($item === null ? MoneyInput::parse($this->dlgN) : $item['units']);
        $retail = $isPlan && $item !== null ? PricingBoard::retail($item['components'], $board)[0] : 0;

        $errs = [];
        $problem = MoneyInput::problem($this->dlgPrice);
        if ($problem !== null) {
            $errs[] = $problem === 'max' ? 'max' : 'money';
            $price = null;
        } elseif ($price === null || $price < 1000) {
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
            $nProblem = $item === null ? MoneyInput::problem($this->dlgN, MoneyInput::MAX_COUNT) : null;
            if ($nProblem !== null) {
                $errs[] = $nProblem === 'max' ? 'n_max' : 'n_shape';
            } elseif ($n === null || $n < 1) {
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
            ? self::earliestNotice(CatalogSettings::noticeDays())
            : $this->today();
        if (preg_match('/^\d{4}-\d{2}-\d{2}\z/', $this->dlgFrom) !== 1 || $this->dlgFrom < $this->today()) {
            $errs[] = 'from';
        } elseif ($this->dlgFrom < $minFrom) {
            $errs[] = 'notice';
        }
        // nothing changed since the dialog opened (what it read then, not a newer read)
        if ($isPlan && $item !== null && $price === ($this->dlgWas['price'] ?? null) && $ym === ($this->dlgWas['ym'] ?? null)) {
            $errs[] = 'same';
        }

        return compact('price', 'old', 'floor', 'cust', 'ym', 'perMonthYear', 'up', 'minFrom', 'n', 'errs', 'retail');
    }

    /**
     * The board's tierCalc: the rows of the «Bậc giá» dialog as numbers, what is wrong with each field, and an
     * example sum once every row is right. Null when no feature sold by the unit is open.
     *
     * @param  array<string, Item>  $board
     * @return TierCalc|null
     */
    private function tierCalc(array $board): ?array
    {
        $code = self::c($this->tdKey);
        $item = $board[$code] ?? null;
        $unit = $item === null ? null : PricingBoard::unit($item);
        if ($item === null || $unit === null || ! array_key_exists($this->tdKey, $this->featTiers) || count($this->tdRows) > PriceTiers::MAX_TIERS) {
            return null;
        }
        $price = MoneyInput::problem($this->featPrice[$this->tdKey] ?? '') === null ? (MoneyInput::parse($this->featPrice[$this->tdKey] ?? '') ?? 0) : 0;
        $rows = self::tierRows($this->tdRows, $price, $item['floor'] ?? 0, $unit);
        $errs = count(array_filter($rows, fn (array $r): bool => $r['fromErr'] !== '' || $r['vndErr'] !== ''));

        return ['code' => $code, 'name' => PricingBoard::name($item), 'unit' => $unit, 'price' => $price, 'rows' => $rows, 'errs' => $errs,
            'example' => $errs > 0 ? null : self::tierExample($rows, $price, $unit)];
    }

    /**
     * The rows of a list of tiers read as numbers, each with the words for what is wrong with it, by the rules
     * the catalog keeps (SchedulePrice): the first tier from unit 2, each later one from a larger unit, up to
     * MAX_UNITS; its price a whole amount, a whole thousand, not above the unit price, not under the floor.
     * A price of 0 is refused here as for the unit price: no unit is sold for nothing.
     *
     * @param  list<array{from: string, vnd: string}>  $typed
     * @return list<array{from: ?int, vnd: ?int, fromErr: string, vndErr: string}>
     */
    private static function tierRows(array $typed, int $price, int $floor, string $unit): array
    {
        $rows = [];
        $prev = 1;
        foreach ($typed as $row) {
            $from = MoneyInput::parse($row['from']);
            $vnd = MoneyInput::parse($row['vnd']);
            $problem = MoneyInput::problem($row['vnd']);
            $fromErr = match (true) {
                MoneyInput::problem($row['from'], SchedulePrice::MAX_UNITS) === 'max' => __('admin.pricing_err_count_max', ['max' => Number::format(SchedulePrice::MAX_UNITS, locale: app()->getLocale())]),
                $from !== null && $from > $prev => '',
                $prev === 1 => __('admin.pricing_td_err_first', ['unit' => $unit]),
                default => __('admin.pricing_td_err_after', ['n' => Number::format($prev, locale: app()->getLocale())]),
            };
            $vndErr = match (true) {
                $problem !== null => self::moneyText($problem),
                $vnd === null || $vnd === 0 => __('admin.pricing_td_err_price'),
                $vnd % 1000 !== 0 => __('admin.pricing_td_err_round'),
                $vnd > $price => __('admin.pricing_td_err_above', ['price' => self::money($price)]),
                $vnd < $floor => __('admin.pricing_err_floor_feature', ['floor' => self::money($floor)]),
                default => '',
            };
            $rows[] = ['from' => $from, 'vnd' => $vnd, 'fromErr' => Cast::string($fromErr), 'vndErr' => Cast::string($vndErr)];
            $prev = $fromErr === '' && $from !== null ? $from : $prev;
        }

        return $rows;
    }

    /**
     * Tiers of the draft as the dialog's rows hold them.
     *
     * @param  list<Tier>  $tiers
     * @return list<array{from: string, vnd: string}>
     */
    private static function typedTiers(array $tiers): array
    {
        return array_map(fn (array $t): array => ['from' => (string) $t['from'], 'vnd' => $t['vnd'] === null ? '' : (string) $t['vnd']], $tiers);
    }

    /**
     * «Ví dụ 3 ngôn ngữ / tháng: 199.000 + 2 × 149.000 = 497.000 ₫», for one unit past the last tier's first;
     * the unit price alone without tiers. The sum is the catalog's own (PriceTiers::amount).
     *
     * @param  list<array{from: ?int, vnd: ?int, fromErr: string, vndErr: string}>  $rows  with nothing wrong
     * @return array{0: string, 1: string} the label and the sum
     */
    private static function tierExample(array $rows, int $price, string $unit): array
    {
        if ($rows === []) {
            return [Cast::string(__('admin.pricing_td_each', ['unit' => $unit])), self::money($price)];
        }
        $num = fn (int $n): string => (string) Number::format($n, locale: app()->getLocale());
        $part = fn (int $units, int $vnd): string => $units === 1 ? $num($vnd) : $num($units).' × '.$num($vnd);
        $tiers = $parts = [];
        $from = 1;
        $band = $price;
        foreach ($rows as $row) {
            $tiers[] = ['from' => (int) $row['from'], 'vnd' => (int) $row['vnd']];
            $parts[] = $part((int) $row['from'] - $from, $band);
            [$from, $band] = [(int) $row['from'], (int) $row['vnd']];
        }
        $parts[] = $part(2, $band);

        return [Cast::string(__('admin.pricing_td_example', ['n' => $num($from + 1), 'unit' => $unit])),
            implode(' + ', $parts).' = '.self::money((int) PriceTiers::amount($price, $tiers, $from + 1))];
    }

    /**
     * The first of a feature's tiers dearer than its unit price (the catalog refuses it), by its place in the
     * list; null when there is none, or no price to compare with.
     *
     * @param  list<Tier>  $tiers
     */
    public static function tierAbove(array $tiers, ?int $price): ?int
    {
        foreach ($tiers as $i => $tier) {
            if ($price !== null && $tier['vnd'] !== null && $tier['vnd'] > $price) {
                return $i;
            }
        }

        return null;
    }

    /**
     * The field of the dialog that holds the first broken rule of a feature's tiers (tierRows), by its id; null
     * when every tier is right, or there is no price to compare with.
     *
     * @param  list<Tier>  $tiers
     */
    private static function tierFault(array $tiers, ?int $price, int $floor): ?string
    {
        foreach ($price === null ? [] : self::tierRows(self::typedTiers($tiers), $price, $floor, '') as $i => $row) {
            if ($row['fromErr'] !== '' || $row['vndErr'] !== '') {
                return ($row['fromErr'] !== '' ? 'gb-td-f' : 'gb-td-v').$i;
            }
        }

        return null;
    }

    /** Puts the cursor in a field of the «Bậc giá» dialog once it is drawn (the dialog's own listener). */
    private function focusTier(string $id): void
    {
        $this->dispatch('gb-td-focus', id: $id);
    }

    /**
     * Where the focus goes once a press is answered, when the browser dropped it with a control that was turned
     * off or taken off the page: back to that control while it is still usable and $keep, else to $id.
     */
    private function focusOn(string $id, bool $keep = true): void
    {
        $this->dispatch('gb-focus', id: $id, keep: $keep);
    }

    /** What stands for the save bar once «Lưu» or «Bỏ thay đổi» has taken it away. */
    private function savedPlace(): string
    {
        return $this->tab === 'langs' && $this->trPlan !== '' ? "gb-tr-cell-{$this->trPlan}-{$this->trLoc}" : 'gb-panel';
    }

    /**
     * The names of the rows changed here that someone else saved since this page read them: for each
     * field changed on the page, the catalog must still hold what the page read. A feature's price
     * and its tiers are one price row: with either changed here, neither may have changed there.
     *
     * @param  array<string, Item>  $board
     * @return list<string>
     */
    private function conflicts(array $board): array
    {
        $now = self::copyOf($board);
        $names = [];
        $clash = function (string $code) use ($board, &$names): void {
            $names[$code] = isset($board[$code]) ? PricingBoard::name($board[$code]) : $code;
        };

        foreach (['featPrice', 'featTiers', 'featSold', 'addSold', 'addRec'] as $part) {
            $was = $this->savedOf($part);
            foreach (Cast::arr($this->{$part}) as $key => $typed) {
                if (array_key_exists($key, $was) && $typed !== $was[$key]
                    && (! array_key_exists($key, $now[$part]) || $now[$part][$key] !== $was[$key])) {
                    $clash(self::c($key));
                }
            }
        }

        $prices = $this->savedOf('featPrice');
        $tiers = $this->savedOf('featTiers');
        foreach ($this->featTiers as $key => $typed) {
            if (! array_key_exists($key, $tiers) || ! array_key_exists($key, $prices)) {
                continue;
            }
            if (($typed !== $tiers[$key] || ($this->featPrice[$key] ?? '') !== $prices[$key])
                && (($now['featPrice'][$key] ?? null) !== $prices[$key] || ($now['featTiers'][$key] ?? []) !== $tiers[$key])) {
                $clash(self::c($key));
            }
        }

        $was = $this->savedOf('packs');
        foreach ($this->packs as $key => $pack) {
            $before = Cast::arr($was[$key] ?? null);
            if ($key === 'new' || $before == $pack) {
                continue;
            }
            $fresh = $now['packs'][$key] ?? null;
            foreach (['name', 'fit', 'comps', 'aiW', 'aiI', 'rec', 'sold'] as $field) {
                if ($pack[$field] != ($before[$field] ?? null) && ($fresh === null || $fresh[$field] != ($before[$field] ?? null))) {
                    $clash(self::c($key));
                }
            }
        }

        $was = $this->savedOf('tr');
        foreach ($this->tr as $locale => $plans) {
            $before = Cast::arr($was[$locale] ?? []);
            foreach ($plans as $key => $cell) {
                $old = Cast::arr($before[$key] ?? null);
                if ($old == $cell) {
                    continue;
                }
                $fresh = $now['tr'][$locale][$key] ?? null;
                // a field typed over, or the text approved as it was read: the catalog must still hold it
                foreach (['name', 'fit', 'ben'] as $field) {
                    if (($cell[$field] !== ($old[$field] ?? null) || $cell['approve']) && ($fresh === null || $fresh[$field] !== ($old[$field] ?? null))) {
                        $clash(self::c($key));
                    }
                }
            }
        }

        return array_values($names);
    }

    // ------------------------------------------------------------------ writes of the batch

    /**
     * A feature's price and tiers changed here go into one new price row. The one not changed here is the
     * catalog's own: the price as read again under the lock, the tiers as the row replaced has them
     * (SchedulePrice keeps them when none are given).
     *
     * @param  array<string, Item>  $board
     */
    private function saveFeatures(User $actor, array $board): void
    {
        $prices = $this->savedOf('featPrice');
        $savedTiers = $this->savedOf('featTiers');
        $sold = $this->savedOf('featSold');
        foreach ($this->featPrice as $key => $typed) {
            $code = self::c($key);
            if (! isset($board[$code]) || $board[$code]['everywhere']) {
                continue;
            }
            $price = $typed === Cast::string($prices[$key] ?? '') ? $board[$code]['price'] : MoneyInput::parse($typed);
            $tiers = $this->featTiers[$key] ?? [];
            $tiersChanged = $tiers !== ($savedTiers[$key] ?? []);
            // the same amount typed another way («199.000» over «199000») changes nothing
            if ($price === null || ($price === $board[$code]['price'] && ! $tiersChanged)) {
                continue;
            }
            $this->writing = $code;
            app(SchedulePrice::class)->handle($actor, $code, ['price_vnd' => $price, 'effective_from' => null]
                + ($tiersChanged ? ['tiers' => array_map(fn (array $t): array => [$t['from'], $t['vnd']], $tiers)] : []));
        }
        foreach ($this->featSold as $key => $on) {
            $code = self::c($key);
            if (isset($board[$code]) && $on !== Cast::bool($sold[$key] ?? null)) {
                $this->writing = $code;
                app(SaveItem::class)->update($actor, $code, ['is_sold' => $on]);
            }
        }
    }

    /** @param  array<string, Item>  $board */
    private function savePacks(User $actor, array $board): void
    {
        $saved = $this->savedOf('packs');
        foreach ($this->packs as $key => $pack) {
            $was = $key === 'new' ? null : Cast::arr($saved[$key] ?? null);
            if ($was == $pack) {
                continue;
            }
            $name = trim($pack['name']);
            $changed = fn (string $field): bool => $was === null || $pack[$field] != ($was[$field] ?? null);

            if ($was === null) {
                $this->writing = 'plan.new';
                $plan = app(PlatformPlans::class)->create($actor, $name, false);
                $code = 'plan.'.$plan->key;
            } else {
                $code = self::c($key);
                $plan = Plan::query()->where('key', Cast::string($board[$code]['plan_key'] ?? ''))->first();
                if ($plan === null) {
                    throw new PlanChangeRejectedException('plan_changed');
                }
                $this->writing = $code;
                if ($changed('name')) {
                    app(PlatformPlans::class)->update($actor, $plan, $name, $plan->is_active);
                }
            }
            $this->writing = $code;

            $text = array_filter(['name' => $name, 'fit' => trim($pack['fit'])], fn (string $field): bool => $changed($field), ARRAY_FILTER_USE_KEY);
            if ($text !== []) {
                app(SaveItemText::class)->handle($actor, $code, 'vi', $text);
            }

            if ($changed('comps')) {
                app(SavePlanComposition::class)->handle($actor, $code, array_filter($pack['comps'], fn (int $q): bool => $q > 0));
            }

            $data = array_filter([
                'ai_words_monthly' => $changed('aiW') ? [MoneyInput::parse($pack['aiW'])] : null,
                'ai_images_monthly' => $changed('aiI') ? [MoneyInput::parse($pack['aiI'])] : null,
                'is_recommended' => $changed('rec') ? [$pack['rec']] : null,
            ], fn (?array $set): bool => $set !== null);
            if ($data !== []) {
                app(SaveItem::class)->update($actor, $code, array_map(fn (array $set): mixed => $set[0], $data));
            }

            if ($was === null) {
                $price = MoneyInput::parse($pack['price']);
                if ($price !== null) {
                    app(SchedulePrice::class)->handle($actor, $code, ['price_vnd' => $price, 'effective_from' => null]);
                }
            }
            if ($pack['sold'] !== Cast::bool($was['sold'] ?? null)) {
                app(PlatformPlans::class)->update($actor, $plan->fresh() ?? $plan, $name, $pack['sold']);
            }
        }
    }

    /** @param  array<string, Item>  $board */
    private function saveAddons(User $actor, array $board): void
    {
        $sold = $this->savedOf('addSold');
        $rec = $this->savedOf('addRec');
        // switches off first, so a suggestion moved within a book never meets two on at once
        foreach ([false, true] as $on) {
            foreach ($this->addRec as $key => $value) {
                if ($value === $on && isset($board[self::c($key)]) && $value !== Cast::bool($rec[$key] ?? null)) {
                    $this->writing = self::c($key);
                    app(SaveItem::class)->update($actor, self::c($key), ['is_recommended' => $value]);
                }
            }
        }
        foreach ($this->addSold as $key => $value) {
            if (isset($board[self::c($key)]) && $value !== Cast::bool($sold[$key] ?? null)) {
                $this->writing = self::c($key);
                app(SaveItem::class)->update($actor, self::c($key), ['is_sold' => $value]);
            }
        }
    }

    /** @param  array<string, Item>  $board */
    private function saveTexts(User $actor, array $board): void
    {
        $saved = $this->savedOf('tr');
        foreach ($this->tr as $locale => $plans) {
            if ($locale === 'vi') {
                continue; // the source text is «Dựng gói»'s, written with its plan
            }
            foreach ($plans as $key => $text) {
                $code = self::c($key);
                $was = Cast::arr(Cast::arr($saved[$locale] ?? [])[$key] ?? null);
                if (! isset($board[$code]) || $was == $text || trim($text['name']) === '') {
                    continue;
                }
                $this->writing = $code;
                $set = [];
                if ($text['name'] !== ($was['name'] ?? null)) {
                    $set['name'] = $text['name'];
                }
                if ($text['fit'] !== ($was['fit'] ?? null)) {
                    $set['fit'] = $text['fit'];
                }
                if ($text['ben'] !== ($was['ben'] ?? null)) {
                    $set['benefits'] = self::lines($text['ben']);
                }
                if (($text['ai'] ?? false) && ! $text['approve']) { // no `ai`: a page opened before the mark was part of a cell
                    app(SaveItemText::class)->draft($actor, $code, $locale, [
                        'name' => $text['name'], 'fit' => $text['fit'], 'benefits' => self::lines($text['ben']),
                    ]);
                } elseif ($set !== []) {
                    // a text staff write in another language is stored approved (SaveItemText)
                    app(SaveItemText::class)->handle($actor, $code, $locale, $set);
                } elseif ($text['approve']) {
                    app(SaveItemText::class)->approve($actor, $code, $locale);
                }
            }
        }
    }

    /**
     * The cells the AI may fill: nothing stored in that language, nothing typed on the page, and a source
     * text to translate.
     *
     * @return list<array{string, string}> language, plan
     */
    private function emptyCells(): array
    {
        $board = $this->board();
        $cells = [];
        foreach ($this->tr as $locale => $plans) {
            foreach ($locale === 'vi' ? [] : $plans as $key => $cell) {
                $texts = $board[self::c($key)]['texts'] ?? [];
                if (trim($cell['name'].$cell['fit'].$cell['ben']) === '' && ! isset($texts[$locale]) && trim($texts['vi']['name'] ?? '') !== '') {
                    $cells[] = [$locale, $key];
                }
            }
        }

        return $cells;
    }

    /** Where a member's AI calls of the hour are counted. */
    public static function aiCallsKey(User $user): string
    {
        return 'plan-names-ai:'.Cast::int($user->getAuthIdentifier());
    }

    /**
     * One AI call for the first language of the queue, its answers put in the cells as «AI dịch · chờ
     * duyệt»: «Lưu» stores them, and they reach customers once approved. A refused or failed call changes no
     * cell and ends the queue; so does one past AI_CALLS_AN_HOUR, counted before the AI is asked.
     */
    private function askAi(bool $tell): void
    {
        $actor = $this->operator();
        // a cell filled since the queue was made is left as it is
        $open = $this->emptyCells();
        $queue = array_values(array_filter($this->aiQueue, fn (array $cell): bool => in_array($cell, $open, true)));
        $this->aiQueue = [];
        if ($queue === []) {
            return;
        }
        // «Dịch ô này» lands on the field it fills, «Dịch … ô còn trống» on the table's heading
        $filled = $tell ? 'gb-tr-h' : 'gb-tr-n';
        $limit = self::aiCallsKey($actor);
        if (RateLimiter::hit($limit, 3600) > self::AI_CALLS_AN_HOUR) {
            $this->say(Cast::string(__('admin.domains_https_err_ratelimit', ['minutes' => (int) ceil(max(1, RateLimiter::availableIn($limit)) / 60)])), 'error');
            $this->focusOn($filled);

            return;
        }
        $locale = $queue[0][0];
        $board = $this->board();
        $sources = [];
        foreach ($queue as [$loc, $key]) {
            $text = $board[self::c($key)]['texts']['vi'] ?? null;
            if ($loc === $locale && $text !== null) {
                $sources[$key] = ['name' => $text['name'], 'fit' => trim((string) $text['fit']), 'benefits' => $text['benefits']];
            }
        }
        $sources = array_slice($sources, 0, PlanTextsAiRun::fits(array_values($sources)), true);
        $result = app(PlanTextsAiRun::class)->run($actor, $sources, $locale);
        if ($result['why'] !== 'done') {
            $this->say(Cast::string(__(match ($result['why']) {
                'busy' => 'entries.ai.err_busy',
                'paused' => 'admin.voice.err_paused',
                default => 'entries.ai.err_failed',
            })), 'error');
            $this->focusOn($filled);

            return;
        }
        foreach ($result['texts'] as $key => $text) {
            $this->tr[$locale][$key] = ['name' => $text['name'], 'fit' => $text['fit'], 'ben' => implode("\n", $text['benefits']), 'approve' => false, 'ai' => true];
        }
        $this->aiDone += count($result['texts']);
        $this->aiQueue = array_values(array_filter($queue, fn (array $cell): bool => $cell[0] !== $locale || ! isset($sources[$cell[1]])));
        if ($this->aiQueue !== []) {
            $this->js('$wire.translateNext()');

            return;
        }
        $this->focusOn($filled, keep: false);
        if ($tell) {
            $this->say(Cast::string(__('admin.pricing_tr_ai_done', ['n' => $this->aiDone])));
        }
    }

    // ------------------------------------------------------------------ writes of the dialog

    /**
     * A plan's new price row: the price and «12 tháng chỉ tính» as changed in the dialog, the other one as
     * stored now. Null when a value changed here was changed by someone else since the dialog opened.
     *
     * @param  array<string, Item>  $board
     * @param  array{price: ?int, ym: ?int}  $calc
     * @param  array{effective_from: ?CarbonImmutable, apply_to: string}  $price
     */
    private function writePlanPrice(User $actor, array $board, array $calc, array $price, ?CarbonImmutable $from): ?string
    {
        $item = $board[$this->dlgCode] ?? null;
        $was = $this->dlgWas;
        if ($item === null) {
            return null;
        }
        $wasPrice = $was['price'] ?? null;
        $wasYm = $was['ym'] ?? null;
        $priceChanged = $calc['price'] !== $wasPrice;
        $ymChanged = $calc['ym'] !== $wasYm;
        if (($priceChanged && $item['price'] !== $wasPrice) || ($ymChanged && $item['yearly'] !== $wasYm)) {
            return null;
        }
        $vnd = $priceChanged ? $calc['price'] : $item['price'];
        if ($vnd === null) {
            return null;
        }
        $this->writing = $this->dlgCode;
        app(SchedulePrice::class)->handle($actor, $this->dlgCode, $price + ['price_vnd' => $vnd, 'yearly_months' => $ymChanged ? $calc['ym'] : $item['yearly']]);
        if (! in_array($this->dlgCode, $this->histOpen, true)) {
            $this->histOpen[] = $this->dlgCode;
        }

        // the customers' notice emails come with subscriptions: until then the toast promises none
        return Cast::string($from === null
            ? __('admin.pricing_toast_plan_now', ['name' => PricingBoard::name($item)])
            : __('admin.pricing_toast_plan_sched', ['name' => PricingBoard::name($item), 'date' => $from->format('d/m/Y')]));
    }

    /**
     * A new AI pack, or an AI pack's name and price as changed in the dialog (only those changed). Null when
     * a value changed here was changed by someone else since the dialog opened.
     *
     * @param  array<string, Item>  $board
     * @param  array{price: ?int, n: ?int}  $calc
     * @param  array{effective_from: ?CarbonImmutable, apply_to: string}  $price
     */
    private function writeAddon(User $actor, array $board, array $calc, array $price, string $name): ?string
    {
        $vnd = $calc['price'];
        if ($this->dlgCode === '') {
            $this->writing = 'ai.new';
            $code = app(SaveItem::class)->create($actor, [
                'code' => 'ai.'.$this->dlgBook.'.'.Str::lower(Str::random(8)),
                'kind' => 'ai_pack', 'book' => $this->dlgBook, 'units' => $calc['n'], 'recurrence' => $this->dlgRecurrence,
                'valid_months' => $this->dlgRecurrence === 'once' ? 12 : null, 'scope' => 'account',
                'text' => ['name' => $name],
            ]);
            $this->writing = $code;
            app(SchedulePrice::class)->handle($actor, $code, $price + ['price_vnd' => $vnd]);

            return Cast::string(__('admin.pricing_toast_add_new', ['name' => $name]));
        }

        $item = $board[$this->dlgCode] ?? null;
        $was = $this->dlgWas;
        if ($item === null) {
            return null;
        }
        $wasName = $was['name'] ?? '';
        $wasPrice = $was['price'] ?? null;
        $nameChanged = $name !== $wasName;
        $priceChanged = $vnd !== $wasPrice;
        if (($nameChanged && PricingBoard::name($item) !== $wasName) || ($priceChanged && $item['price'] !== $wasPrice)) {
            return null;
        }
        $this->writing = $this->dlgCode;
        if ($nameChanged) {
            // the number of units is part of what a pack is (SaveItem::IDENTITY): the dialog shows it, never changes it
            app(SaveItemText::class)->handle($actor, $this->dlgCode, 'vi', ['name' => $name]);
        }
        if ($priceChanged && $vnd !== null) {
            app(SchedulePrice::class)->handle($actor, $this->dlgCode, $price + ['price_vnd' => $vnd]);
        }

        return Cast::string(__('admin.pricing_toast_add_saved', ['name' => $name]));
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
        $this->dlgWas = [];
        $this->dlgOpen = true;
    }

    /** A refusal of a plan's features, shown on that plan in «Dựng gói» too. */
    private function failOnPlan(string $text, string $code): void
    {
        $this->pkFail = $text;
        $this->tab = 'packs';
        $key = $code === 'plan.new' ? 'new' : self::k($code);
        if (isset($this->packs[$key])) {
            $this->pkSel = $key;
        }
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
        // the item the refused write was about: a plan's price has its own floor text
        $plan = str_starts_with($this->writing, 'plan.');
        // a feature's price starts at once and has no date, schedule or «Chỉ khách mua mới» on this page to point to
        $feature = ($board[$this->writing]['kind'] ?? null) === 'feature';
        $text = match ($e->reason) {
            'below_floor' => __($plan ? 'admin.pricing_err_floor_plan' : ($feature ? 'admin.pricing_err_floor_feature' : 'admin.pricing_err_floor'), ['floor' => self::money(Cast::int($d['floor_vnd'] ?? 0))]),
            'not_below_retail' => __('admin.pricing_err_retail', ['retail' => self::money(Cast::int($d['retail_vnd'] ?? 0))]),
            'invalid' => __(($d['field'] ?? null) === 'tiers' ? 'admin.pricing_err_tiers' : 'admin.pricing_err_other'),
            'notice' => __($feature ? 'admin.pricing_err_notice_feature' : 'admin.pricing_err_notice', ['days' => Cast::int($d['days'] ?? CatalogSettings::noticeDays()),
                'date' => self::noticeDate(Cast::string($d['earliest'] ?? ''))]),
            'past' => __('admin.pricing_err_from'),
            'name_required' => __('admin.pricing_pk_err_name'),
            'name_too_long', 'fit_too_long' => __('admin.pricing_err_too_long', ['max' => Cast::int($d['max'] ?? self::NAME_MAX)]),
            'benefits_count' => __('admin.pricing_tr_ben_err'),
            'schedule_pending' => __($feature ? 'admin.pricing_err_pending_feature' : 'admin.pricing_err_schedule_pending'),
            // another price of the item starting at that very instant: someone saved it meanwhile
            'same_moment' => __('admin.pricing_err_same_moment', ['list' => $names([$this->writing])]),
            'plan_not_composed' => __('admin.pricing_err_not_composed', ['plan' => $names([$d['plan'] ?? $this->writing])]),
            'components_unpriced' => __('admin.pricing_err_unpriced', ['list' => $names($d['codes'] ?? [])]),
            'coming_soon' => __('admin.pricing_err_coming_soon'),
            'identity_fixed' => __('admin.pricing_err_identity_fixed'),
            'in_plans' => __('admin.pricing_err_in_plans'),
            'in_plans_on_sale' => __('admin.pricing_err_in_plans_on_sale', ['list' => $names($d['plans'] ?? [])]),
            'plan_has_customers' => __('admin.pricing_err_has_customers', ['plan' => $names([$d['plan'] ?? $this->writing])]),
            'plan_customers_lose_features' => __('admin.pricing_err_lose_features', ['list' => $names($d['plans'] ?? [$this->writing])]),
            'component_coming_soon' => __('admin.pricing_err_comp_soon', ['list' => $names($d['codes'] ?? [])]),
            'one_base' => __('billing.quote.refusal.one_base'),
            'composition_plan' => __('admin.pricing_err_composition_plan'),
            // a price saved alone keeps its tiers: one below a tier asks for the tiers again
            'below_tier' => __('admin.pricing_err_below_tier', ['from' => Cast::int($d['from'] ?? 2), 'tier' => self::money(Cast::int($d['tier_vnd'] ?? 0))]),
            'price_held_by_subscription' => __('admin.pricing_err_held_subscription'),
            'price_held_by_checkout' => __('admin.pricing_err_held_checkout'),
            'gift_key' => __('admin.pricing_err_gift_key', ['feature' => PlanFeatureText::name(Cast::string($d['key'] ?? ''))]),
            default => __('admin.pricing_err_other'),
        };

        return Cast::string($text);
    }

    /**
     * A refusal of the plan list the batch writes through (a new plan, a plan's name or «Đang bán»).
     *
     * @param  array<string, Item>  $board
     */
    private function planRefusal(string $reason, array $board): string
    {
        $name = isset($board[$this->writing]) ? PricingBoard::name($board[$this->writing]) : '';

        return Cast::string(match ($reason) {
            'plan_not_ready' => __('admin.pricing_err_not_ready'),
            'name_required' => __('admin.pricing_pk_err_name'),
            'plan_changed' => __('admin.pricing_err_conflict', ['list' => $name]),
            default => __('admin.pricing_err_other'),
        });
    }

    /** The words for a money field that is not a whole amount ("shape") or too large ("max"). */
    public static function moneyText(string $problem): string
    {
        return Cast::string($problem === 'max'
            ? __('admin.pricing_err_money_max', ['max' => self::money(MoneyInput::MAX_PRICE)])
            : __('admin.pricing_err_money_shape'));
    }

    /** The words for a count field (AI words, images, units) that is not a whole number or too large. */
    public static function countText(string $problem): string
    {
        return Cast::string($problem === 'max'
            ? __('admin.pricing_err_count_max', ['max' => Number::format(MoneyInput::MAX_COUNT, locale: app()->getLocale())])
            : __('admin.pricing_err_count_shape'));
    }

    /** Whether two instants as the database writes them are the same (false when one is not a date). */
    private static function sameInstant(string $a, string $b): bool
    {
        try {
            return CarbonImmutable::parse($a)->equalTo(CarbonImmutable::parse($b));
        } catch (Throwable) {
            return false;
        }
    }

    /** @return list<string> the non-empty lines of a benefits box */
    private static function lines(string $text): array
    {
        return array_values(array_filter(array_map('trim', explode("\n", $text)), fn (string $l): bool => $l !== ''));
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

    /** @return array<string, Item> the catalog, read once per request (until a write of the request) */
    private function board(): array
    {
        return $this->memo ??= app(PricingBoard::class)->read();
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

    /**
     * The date the dialog starts with: the first of next month, or for an item customers are on the
     * earliest a rise for them may start when that is later, so the date offered never trips the notice.
     */
    private function firstFrom(int $customers): string
    {
        $first = $this->firstNextMonth();

        return $customers > 0 ? max($first, self::earliestNotice(CatalogSettings::noticeDays())) : $first;
    }

    /**
     * The earliest day a rise for customers may start, by the calendar of Vietnam: the first day whose
     * 00:00 there is at least $days days from now (the day after today + $days). A date picked in the
     * dialog starts at that 00:00, and the catalog refuses a start before now + $days (SchedulePrice).
     */
    public static function earliestNotice(int $days): string
    {
        return self::firstDayFrom(CarbonImmutable::now()->addDays($days));
    }

    /** The first day, by the calendar of Vietnam, whose 00:00 there is not before $at ('Y-m-d'). */
    private static function firstDayFrom(CarbonImmutable $at): string
    {
        $at = $at->setTimezone(self::TIMEZONE);
        $day = $at->startOfDay();

        return ($day->lt($at) ? $day->addDay() : $day)->format('Y-m-d');
    }

    /**
     * The words for a save that met another one on the same rows (SQLSTATE 40P01, a deadlock, or 40001,
     * a serialization failure): the database undid this one whole, so «Lưu» again goes through. Any
     * other database error is not this page's to explain and is thrown on.
     *
     * @throws QueryException|DeadlockException
     */
    private static function busy(QueryException|DeadlockException $e): string
    {
        for ($x = $e; $x !== null; $x = $x->getPrevious()) {
            if ($x instanceof PDOException && in_array((string) $x->getCode(), ['40P01', '40001'], true)) {
                return Cast::string(__('admin.pricing_err_busy'));
            }
        }

        throw $e;
    }

    public static function money(int|float $vnd): string
    {
        return Number::format((int) round($vnd), locale: app()->getLocale()).' ₫';
    }

    /** The earliest instant the catalog named for a rise, as the first day a date picked here may be. */
    private static function noticeDate(string $earliest): string
    {
        try {
            return (string) CarbonImmutable::createFromFormat('!Y-m-d', self::firstDayFrom(CarbonImmutable::parse($earliest)), self::TIMEZONE)?->format('d/m/Y');
        } catch (Throwable) {
            return '';
        }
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
