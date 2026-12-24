<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Platform\Promotions;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Livewire\Concerns\PicksPromotionCustomers;
use App\Modules\Admin\Support\Pricing\MoneyInput;
use App\Modules\Admin\Support\Promotions\PercentInput;
use App\Modules\Admin\Support\Promotions\PromotionText;
use App\Modules\Billing\Actions\AddPromotionAccounts;
use App\Modules\Billing\Actions\RemovePromotionAccount;
use App\Modules\Billing\Actions\SavePromotion;
use App\Modules\Billing\Actions\SubmitPromotion;
use App\Modules\Billing\Exceptions\PromotionRefused;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\PromotionBoard;
use App\Modules\Billing\Support\PromotionDesk;
use App\Modules\Billing\Support\PromotionNeed;
use App\Modules\Billing\Support\PromotionTerms;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Js;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * «Tạo chương trình» / «Sửa chương trình» (boards 2 and 4). Everything typed, the customers added and taken
 * off included, waits in the page; «Lưu nháp» and the submit button write all of it in one transaction or
 * nothing: the terms, the list, then the submission. The save passes the updated_at the page read, so a
 * promotion someone else changed meanwhile is refused. A refusal shows at its field and keeps what was typed.
 * Once saved, the page holds the promotion it made: pressing again before the next page opens saves nothing
 * twice, and anything changed after that is saved on the same promotion. Leaving with anything typed and not
 * saved asks first (the shared dialog); a save leaves through bsLeaveTo, which tells that dialog there is nothing
 * to ask: the count it reads is not drawn again before the page goes.
 *
 * Money is a whole number of đồng and a percent is basis points, both read from the text exactly. Days are
 * days of Vietnam: the start is the first instant of its day, the end the first instant after its day.
 *
 * What the page says about a decision being needed comes from PromotionNeed; SubmitPromotion decides.
 *
 * @phpstan-import-type PromotionRecord from PromotionBoard
 *
 * @phpstan-type Row array{item: string, kind: string, value: string}
 */
#[Layout('admin::layouts.platform')]
final class Edit extends Component
{
    use ConsoleOnly;
    use PicksPromotionCustomers;

    /** The choice «every plan» in a benefit's list of items. */
    public const string EVERY_PLAN = '*';

    #[Locked]
    public ?string $ulid = null;

    /** The promotion's updated_at as this page read it, to the microsecond. */
    #[Locked]
    public string $readAt = '';

    #[Locked]
    public string $state = PromotionDesk::DRAFT;

    #[Locked]
    public string $savedName = '';

    public string $name = '';

    public string $code = '';

    public string $audience = PromotionDesk::EVERYONE;

    public string $startsOn = '';

    public string $endsOn = '';

    public string $maxUses = '';

    public string $perAccount = '1';

    public string $budget = '';

    /** @var list<Row> */
    public array $benefits = [];

    /** @var array<string, mixed> typed() as last read or saved */
    #[Locked]
    public array $saved = [];

    /** @var array<string, array{name: string, email: string}> customers to put on the list at the next save */
    #[Locked]
    public array $picked = [];

    /** @var list<string> customers to take off the list at the next save */
    #[Locked]
    public array $dropped = [];

    /** @var array<string, string> field → why it was refused, in words */
    #[Locked]
    public array $refused = [];

    /** @var array{submit: bool, toast: string}|null the last save, while nothing was changed after it */
    #[Locked]
    public ?array $done = null;

    public function boot(): void
    {
        abort_unless(auth()->user() instanceof User, 403);
    }

    public function mount(?string $promotion = null): void
    {
        $this->benefits = [['item' => self::EVERY_PLAN, 'kind' => 'percent', 'value' => '']];
        $this->saved = $this->typed();
        $user = auth()->user();
        if ($promotion === null || ! $user instanceof User || ! app(BillingAccess::class)->allows($user)) {
            return;
        }
        $row = app(PromotionBoard::class)->one($user, $promotion);
        abort_if($row === null || $row['updated_at'] === null, 404);
        if (! in_array($row['state'], [PromotionDesk::DRAFT, PromotionDesk::PENDING, PromotionDesk::REJECTED], true)) {
            // approved or stopped: its terms are fixed, so there is nothing to edit
            $this->redirectRoute('platform.promotions.show', ['promotion' => $row['ulid']], navigate: true);

            return;
        }
        $this->ulid = $row['ulid'];
        $this->readAt = Catalog::at($row['updated_at']);
        $this->state = $row['state'];
        $this->name = $this->savedName = $row['name'];
        $this->code = $row['code'] ?? '';
        $this->audience = $row['audience'];
        $this->startsOn = $row['starts_at']?->setTimezone(PromotionText::TIMEZONE)->format('Y-m-d') ?? '';
        $this->endsOn = $row['ends_at'] === null ? '' : PromotionText::lastDay($row['ends_at'])->setTimezone(PromotionText::TIMEZONE)->format('Y-m-d');
        $this->maxUses = $row['max_uses'] === null ? '' : self::digits($row['max_uses']);
        $this->perAccount = self::digits($row['per_account_limit']);
        $this->budget = $row['budget_vnd'] === null ? '' : self::digits($row['budget_vnd']);
        if ($row['benefits'] !== []) {
            $this->benefits = array_map(static fn (array $b): array => [
                'item' => $b['item'] ?? self::EVERY_PLAN,
                'kind' => $b['percent_bp'] === null ? 'amount' : 'percent',
                'value' => $b['percent_bp'] === null ? self::digits($b['amount_vnd'] ?? 0) : PercentInput::show($b['percent_bp']),
            ], $row['benefits']);
        }
        $this->saved = $this->typed();
    }

    /**
     * Only the fields the page shows may be set from the browser, each as a short text.
     *
     * @throws AuthorizationException
     */
    public function updating(string $property, mixed $value): void
    {
        $this->operator();
        $ok = is_string($value) && mb_strlen($value) <= 200 && match (true) {
            $property === 'audience' => in_array($value, [PromotionDesk::EVERYONE, PromotionDesk::ACCOUNTS], true),
            preg_match('/\Abenefits\.(0|[1-9]\d?)\.(item|kind|value)\z/', $property, $m) === 1 => isset($this->benefits[(int) $m[1]])
                && ($m[2] !== 'kind' || in_array($value, ['percent', 'amount'], true)),
            default => in_array($property, ['name', 'code', 'startsOn', 'endsOn', 'maxUses', 'perAccount', 'budget', 'customerSearch'], true),
        };
        if (! $ok) {
            throw new AuthorizationException;
        }
    }

    public function updated(string $property): void
    {
        if ($property !== 'customerSearch') {
            $this->done = null;
        }
        // a changed field is no longer the one refused; the code is looked up at once
        unset($this->refused[match ($property) {
            'startsOn' => 'starts', 'endsOn' => 'ends', 'maxUses' => 'max', 'perAccount' => 'per', 'audience' => 'customers', default => $property,
        }], $this->refused['page']);
        if ($property === 'audience') {
            unset($this->refused['gone']);
        }
        if (str_starts_with($property, 'benefits.')) {
            $this->forgetBenefits();
        }
        if ($property === 'code') {
            $this->code = strtoupper(trim($this->code));
            $problem = $this->code === '' ? null : $this->codeProblem($this->operator());
            if ($problem !== null) {
                $this->refused['code'] = $problem;
            }
        }
    }

    public function addBenefit(): void
    {
        $this->operator();
        $this->forgetBenefits();
        if (count($this->benefits) >= PromotionTerms::MAX_BENEFITS) {
            $this->refused['benefits'] = self::words(PromotionRefused::TOO_MANY_BENEFITS);

            return;
        }
        $this->done = null;
        $this->benefits[] = ['item' => self::EVERY_PLAN, 'kind' => 'percent', 'value' => ''];
        $this->dispatch('promo-focus', id: 'km-b'.(count($this->benefits) - 1).'-i');
    }

    public function removeBenefit(int $at): void
    {
        $this->operator();
        if (! isset($this->benefits[$at])) {
            return;
        }
        $this->done = null;
        $this->forgetBenefits();
        $this->benefits = array_values(array_filter($this->benefits, static fn (int $i): bool => $i !== $at, ARRAY_FILTER_USE_KEY));
        // the row now in its place, the last one, or the button that adds one
        $this->dispatch('promo-focus', id: $this->benefits === [] ? 'km-add-offer' : 'km-b'.min($at, count($this->benefits) - 1).'-i');
    }

    /** A customer the search shows, put on the list at the next save. */
    public function addCustomer(string $customer): void
    {
        $actor = $this->operator();
        unset($this->refused['customers'], $this->refused['gone']);
        if (in_array($customer, $this->dropped, true)) {
            // on the saved list and marked to be taken off: it stays there
            $this->dropped = array_values(array_diff($this->dropped, [$customer]));
            $this->listed();

            return;
        }
        $found = $this->foundCustomers($actor, $this->ulid, array_keys($this->picked))['rows'][$customer] ?? null;
        if ($found === null) {
            return;
        }
        if (count($this->picked) >= AddPromotionAccounts::MAX) {
            $this->refused['customers'] = self::words(PromotionRefused::CUSTOMERS_INVALID);

            return;
        }
        $this->picked[$customer] = $found;
        $this->listed();
    }

    /** A customer taken off: one not saved yet leaves the page, one of the saved list leaves it at the next save. */
    public function removeCustomer(string $customer): void
    {
        $actor = $this->operator();
        unset($this->refused['customers'], $this->refused['gone']);
        if (isset($this->picked[$customer])) {
            unset($this->picked[$customer]);
        } elseif ($this->ulid !== null && ! in_array($customer, $this->dropped, true)
            && app(PromotionDesk::class)->listed($actor, $this->ulid, [$customer]) !== []) {
            $this->dropped[] = $customer;
        } else {
            return;
        }
        $this->done = null;
        $this->dispatch('promo-focus', id: 'km-customers-h');
    }

    /** «Lưu nháp». */
    public function saveDraft(): void
    {
        if ($this->store(false)) {
            $this->leave();
        }
    }

    /** «Lưu và rời đi» of the leave dialog, which goes on itself; a refused save keeps the page. */
    public function saveQuietly(): void
    {
        if ($this->store(false)) {
            session()->flash('promotions.toast', $this->done['toast'] ?? '');
        }
    }

    /** «Bỏ thay đổi và rời đi» of the leave dialog: back to what was read or saved last. */
    public function resetChanges(): void
    {
        $this->operator();
        $this->fill($this->saved);
        $this->picked = $this->dropped = $this->refused = [];
        $this->customerSearch = '';
    }

    /** «Gửi duyệt» or «Lưu và chạy»: save, then submit; which of the two it becomes is SubmitPromotion's answer. */
    public function submit(): void
    {
        if ($this->store(true)) {
            $this->leave();
        }
    }

    public function render(): View
    {
        $user = auth()->user();
        $may = $user instanceof User && app(BillingAccess::class)->allows($user);
        $forList = $this->audience === PromotionDesk::ACCOUNTS;
        $list = ['rows' => [], 'next' => null, 'total' => 0];
        $items = [];
        $found = ['rows' => [], 'more' => false];
        if ($may) {
            $items = app(PromotionDesk::class)->items($user);
            if ($forList) {
                if ($this->ulid !== null) {
                    $list = app(PromotionDesk::class)->customers($user, $this->ulid, $this->listTrail === [] ? null : $this->listTrail[array_key_last($this->listTrail)]);
                }
                $found = $this->foundCustomers($user, $this->ulid, array_keys($this->picked), $this->dropped);
            }
        }
        $this->listNext = $list['next'];
        $used = array_column($this->benefits, 'item');

        $view = view('admin::livewire.platform.promotions.edit', [
            'may' => $may,
            'need' => $this->need(),
            'choices' => array_filter($items, static fn (array $i): bool => $i['offered'] || in_array($i['code'], $used, true)),
            'list' => array_values(array_filter($list['rows'], fn (array $c): bool => ! in_array($c['ulid'], $this->dropped, true))),
            'total' => $list['total'] - count($this->dropped) + count($this->picked),
            'found' => $found['rows'],
            'foundMore' => $found['more'],
            'changes' => (int) ($this->typed() !== $this->saved) + ($forList ? count($this->picked) + count($this->dropped) : 0),
        ]);
        $view->title($this->ulid === null ? __('admin.promo_create') : __('admin.promo_edit_title', ['name' => $this->savedName]));

        return $view;
    }

    /** Whether all of it is saved, now or by the press before; $done then says how. */
    private function store(bool $submit): bool
    {
        $actor = $this->operator();
        if ($this->done !== null && ($this->done['submit'] || ! $submit)) {
            // pressed again before the next page opened: it is saved already
            return true;
        }
        $terms = $this->terms($actor);
        if ($terms === null) {
            return false;
        }

        try {
            [$row, $readAt] = DB::transaction(function () use ($actor, $terms, $submit): array {
                $ulid = app(SavePromotion::class)->handle($actor, $this->ulid, $terms, $this->ulid === null ? null : CarbonImmutable::parse($this->readAt));
                if ($terms->audience === PromotionDesk::ACCOUNTS) {
                    foreach ($this->dropped as $customer) {
                        app(RemovePromotionAccount::class)->handle($actor, $ulid, $customer);
                    }
                    if ($this->picked !== []) {
                        app(AddPromotionAccounts::class)->handle($actor, $ulid, array_map(strval(...), array_keys($this->picked)));
                    }
                }
                // the row is this transaction's since the save, so what is submitted, and read again, is what was just written
                if ($submit) {
                    app(SubmitPromotion::class)->handle($actor, $ulid, $this->stored($actor, $ulid)[1]);
                }

                return $this->stored($actor, $ulid);
            });
        } catch (PromotionRefused $e) {
            $this->refuse($e);

            return false;
        }

        $this->ulid = $row['ulid'];
        $this->readAt = Catalog::at($readAt);
        $this->state = $row['state'];
        $this->savedName = $row['name'];
        if ($terms->audience === PromotionDesk::ACCOUNTS) {
            $this->picked = $this->dropped = [];
        }
        $this->saved = $this->typed();
        $this->done = ['submit' => $submit, 'toast' => $submit
            ? PromotionText::sent($row['state'], $row['name'], $row['starts_at'])
            : PromotionText::say('toast_draft', ['name' => $row['name']])];

        return true;
    }

    /**
     * The promotion as it is stored now, and its updated_at.
     *
     * @return array{PromotionRecord, CarbonImmutable}
     *
     * @throws PromotionRefused not_found
     */
    private function stored(User $actor, string $ulid): array
    {
        $row = app(PromotionBoard::class)->one($actor, $ulid);

        return $row === null || $row['updated_at'] === null ? throw new PromotionRefused(PromotionRefused::NOT_FOUND) : [$row, $row['updated_at']];
    }

    /** To the promotion's page once submitted, to the list with a draft, the message going along. */
    private function leave(): void
    {
        session()->flash('promotions.toast', $this->done['toast'] ?? '');
        $this->js('window.bsLeaveTo('.Js::encode(($this->done['submit'] ?? false)
            ? route('platform.promotions.show', ['promotion' => $this->ulid])
            : route('platform.promotions.index')).')');
    }

    /** The terms as typed, or null with every field that cannot be read or is wrong marked. */
    private function terms(User $actor): ?PromotionTerms
    {
        $this->refused = [];
        $starts = $this->instant($this->startsOn, 'starts');
        $ends = $this->instant($this->endsOn, 'ends', nextDay: true);
        $max = $this->count($this->maxUses, 'max', required: false);
        $per = $this->count($this->perAccount, 'per', required: true);
        $budget = MoneyInput::parse($this->budget);
        if (! MoneyInput::blank($this->budget) && ($budget === null || $budget < 1)) {
            $this->refused['budget'] = self::words(PromotionRefused::BUDGET_INVALID);
        }
        if (trim($this->name) === '') {
            $this->refused['name'] = self::words(PromotionRefused::NAME_REQUIRED);
        }
        $code = trim($this->code) === '' ? null : $this->codeProblem($actor);
        if ($code !== null) {
            $this->refused['code'] = $code;
        }
        $benefits = $this->typedBenefits(mark: true);

        // a field already marked keeps its own words; what is left is asked of the terms themselves
        if ($this->refused !== []) {
            return null;
        }
        try {
            return PromotionTerms::from($this->name, $this->audience, $starts, $ends, $max, $per ?? 1, $budget, $this->code, $benefits);
        } catch (PromotionRefused $e) {
            $this->refuse($e);

            return null;
        }
    }

    /**
     * The benefits that can be read. With $mark, a row that cannot be, and the second of two for one item,
     * is marked; the single row of a new promotion, untouched, is no benefit yet.
     *
     * @return list<array{item: string|null, percent_bp: int|null, amount_vnd: int|null}>
     */
    private function typedBenefits(bool $mark = false): array
    {
        $benefits = [];
        $seen = [];
        foreach ($this->benefits as $at => $row) {
            if (trim($row['value']) === '' && $row['item'] === self::EVERY_PLAN && count($this->benefits) === 1) {
                continue;
            }
            $percent = $row['kind'] === 'percent' ? PercentInput::parse($row['value']) : null;
            $amount = $row['kind'] === 'amount' ? MoneyInput::parse($row['value']) : null;
            $bad = ($percent === null && $amount === null) || $percent === 0 || $percent > 10_000 || $amount === 0;
            if ($mark && $bad) {
                $this->refused['benefit.'.$at] = self::words(PromotionRefused::BENEFIT_INVALID);
            } elseif ($mark && isset($seen[$row['item']])) {
                $this->refused['benefit.'.$at] = self::words(PromotionRefused::BENEFIT_TWICE);
            }
            $seen[$row['item']] = true;
            if (! $bad) {
                $benefits[] = ['item' => $row['item'] === self::EVERY_PLAN ? null : $row['item'], 'percent_bp' => $percent, 'amount_vnd' => $amount];
            }
        }

        return $benefits;
    }

    private function need(): PromotionNeed
    {
        // a budget that cannot be read is no «no budget»: its field says what is wrong when it is saved
        return PromotionNeed::of($this->typedBenefits(), MoneyInput::blank($this->budget) ? null : (MoneyInput::parse($this->budget) ?? 1));
    }

    /** What is wrong with the code typed: its shape, or that another promotion has it. */
    private function codeProblem(User $actor): ?string
    {
        try {
            $code = PromotionTerms::from('-', code: $this->code)->code ?? '';
        } catch (PromotionRefused $e) {
            return $e->text();
        }

        return app(PromotionDesk::class)->codeTaken($actor, $code, $this->ulid) ? self::words(PromotionRefused::CODE_TAKEN) : null;
    }

    /** A whole number from 1 the engine can hold; null when nothing is typed or it is wrong (then marked). */
    private function count(string $typed, string $field, bool $required): ?int
    {
        $count = MoneyInput::parse($typed);
        if (($count === null && ($required || ! MoneyInput::blank($typed))) || ($count !== null && ($count < 1 || $count > 2_147_483_647))) {
            $this->refused[$field] = self::words(PromotionRefused::LIMIT_INVALID);

            return null;
        }

        return $count;
    }

    /** The first instant in Vietnam of the day typed (of the day after it with $nextDay); null when none is. */
    private function instant(string $day, string $field, bool $nextDay = false): ?CarbonImmutable
    {
        if (trim($day) === '') {
            return null;
        }
        $at = preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $day) === 1 ? CarbonImmutable::createFromFormat('!Y-m-d', $day, PromotionText::TIMEZONE) : null;
        if ($at === null || $at->format('Y-m-d') !== $day) {
            $this->refused[$field] = self::words($nextDay ? PromotionRefused::DATES_INVALID : PromotionRefused::START_REQUIRED);

            return null;
        }

        return ($nextDay ? $at->addDay() : $at)->utc();
    }

    /**
     * What is typed and saved, by its field; the customers wait in $picked and $dropped.
     *
     * @return array<string, string|list<Row>>
     */
    private function typed(): array
    {
        return [
            'name' => $this->name, 'code' => $this->code, 'audience' => $this->audience, 'startsOn' => $this->startsOn, 'endsOn' => $this->endsOn,
            'maxUses' => $this->maxUses, 'perAccount' => $this->perAccount, 'budget' => $this->budget, 'benefits' => $this->benefits,
        ];
    }

    /** Puts the engine's own sentence at the field it is about. */
    private function refuse(PromotionRefused $e): void
    {
        $field = match ($e->reason) {
            PromotionRefused::NAME_REQUIRED, PromotionRefused::TEXT_TOO_LONG => 'name',
            PromotionRefused::CODE_INVALID, PromotionRefused::CODE_REQUIRED, PromotionRefused::CODE_TAKEN => 'code',
            PromotionRefused::START_REQUIRED => 'starts',
            PromotionRefused::DATES_INVALID, PromotionRefused::END_PASSED => 'ends',
            PromotionRefused::LIMIT_INVALID => 'max',
            PromotionRefused::BUDGET_INVALID => 'budget',
            PromotionRefused::BENEFIT_REQUIRED, PromotionRefused::TOO_MANY_BENEFITS => 'benefits',
            PromotionRefused::BENEFIT_INVALID, PromotionRefused::BENEFIT_TWICE, PromotionRefused::ITEM_NOT_FOUND,
            PromotionRefused::ITEM_NOT_ALLOWED, PromotionRefused::PLAN_NOT_SOLD => $this->rowOf($e->item),
            PromotionRefused::LIST_EMPTY, PromotionRefused::CUSTOMERS_INVALID, PromotionRefused::CUSTOMER_NOT_FOUND, PromotionRefused::CUSTOMER_HAS_USED => 'customers',
            default => 'page',
        };
        $gone = $e->reason === PromotionRefused::CUSTOMER_NOT_FOUND ? $this->gone() : '';
        $gone === '' ? $this->refused[$field] = $e->text() : $this->refused['gone'] = PromotionText::say('customers_gone', ['names' => $gone]);
    }

    /** The names of the customers put on the list here who are no longer on the platform. */
    private function gone(): string
    {
        $there = Tenant::query()->whereIn('ulid', array_map(strval(...), array_keys($this->picked)))->pluck('ulid', 'ulid')->all();

        return implode(', ', array_column(array_diff_key($this->picked, $there), 'name'));
    }

    /** After a customer was put on the list: the search is over, and its box is ready for the next one. */
    private function listed(): void
    {
        $this->done = null;
        $this->customerSearch = '';
        $this->dispatch('promo-focus', id: 'km-customer-search');
    }

    private function rowOf(?string $item): string
    {
        $at = array_search($item ?? self::EVERY_PLAN, array_column($this->benefits, 'item'), true);

        return $at === false ? 'benefits' : 'benefit.'.$at;
    }

    private function forgetBenefits(): void
    {
        $this->refused = array_filter($this->refused, static fn (string $field): bool => ! str_starts_with($field, 'benefit'), ARRAY_FILTER_USE_KEY);
    }

    /** The signed-in member, when they manage billing; anyone else is refused. */
    private function operator(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User && app(BillingAccess::class)->allows($user), 403);

        return $user;
    }

    private static function words(string $reason): string
    {
        return (new PromotionRefused($reason))->text();
    }

    /** «30.000.000», as MoneyInput reads it back. */
    private static function digits(int $n): string
    {
        return number_format($n, 0, '', '.');
    }
}
