<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Platform\Plans;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Livewire\Concerns\LeavesAfterSaving;
use App\Modules\Admin\Support\Plans\PlanAccess;
use App\Modules\Admin\Support\Plans\PlanCatalog;
use App\Modules\Admin\Support\Plans\PlanFeatureText;
use App\Modules\Admin\Support\Plans\PlanImpact;
use App\Modules\Admin\Support\PlatformPlans;
use App\Modules\Admin\Support\Pricing\PricingBoard;
use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Exceptions\FeatureChangeRejectedException;
use App\Modules\Tenancy\Exceptions\PlanChangeRejectedException;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * "Thêm gói" / "Sửa gói" (design 30): the plan's name, whether it is on sale, and the whole feature
 * table saved at once (a feature left empty grants nothing, so the system default applies), with
 * "Khách dùng gói này sẽ thấy…" worked out from the table as it is being edited.
 *
 * Saving applies at once to every customer on the plan (Entitlement reads the plan), so the page
 * says how many customers that is before the save; nothing a customer already has is taken away
 * (limits only stop adding more). The change goes through PlatformPlans (`platform.billing.manage`,
 * one audit line for the name/sale and one for the feature table); each public method checks the
 * permission first. The draft lives in public properties and is cleaned on every request: a value
 * is '' (default), 'on' / 'off' for a switch, or up to 9 digits for a limit.
 *
 * A save is refused, keeping everything typed, when the plan is no longer as this page read it (its
 * name, sale or feature table changed elsewhere since): the plan row is locked while it is compared
 * and written, so a change made meanwhile is never silently undone. The customers on the plan are
 * counted when the page opens and after a save, never on each keystroke.
 *
 * A row lowered under what customers on the plan already use says whom it touches (PlanImpact): read only
 * then, and only ever printed on the page, never kept in a property the browser holds. The price is shown,
 * not edited: it changes on «Giá & bán hàng» alone, by its dated price changes.
 */
#[Layout('admin::layouts.platform')]
final class Edit extends Component
{
    use ConsoleOnly;
    use LeavesAfterSaving;

    public const int NAME_MAX = 60;

    #[Locked]
    public ?string $planKey = null;

    public string $name = '';

    public bool $sold = false;

    /** @var array<string, string> field (the feature key, dots as "__", which Livewire would read as nesting) → '' | 'on' | 'off' | digits */
    public array $features = [];

    /** @var array{name: string, sold: bool, features: array<string, string>} the saved state */
    #[Locked]
    public array $base = ['name' => '', 'sold' => false, 'features' => []];

    public bool $nameTouched = false;

    public bool $tried = false;

    /** The refusal shown above the form: name_required · num · unknown_feature · wrong_kind · plan_not_ready · plan_composed · changed */
    #[Locked]
    public string $error = '';

    /** How many customers are on the plan, one of their websites carrying it included (counted on mount and after a save). */
    #[Locked]
    public int $customers = 0;

    /** The plan as mount() read it, for the same request's render(). */
    private ?Plan $opened = null;

    public function boot(): void
    {
        abort_unless(auth()->user() instanceof User, 403);
    }

    public function mount(?string $key = null): void
    {
        $this->features = array_fill_keys(array_map(self::field(...), array_keys(FeatureRegistry::onPlans())), '');
        if ($key !== null && app(PlanAccess::class)->plans(auth()->user())) {
            $plan = strlen($key) <= 64 ? self::read($key) : null;
            abort_if($plan === null, 404);
            $this->opened = $plan;
            $this->planKey = $plan->key;
            $this->name = $plan->name;
            $this->sold = $plan->is_active;
            $this->features = self::fieldsOf($plan);
            $this->customers = app(PlanCatalog::class)->customersOn($plan);
        }
        $this->base = ['name' => $this->name, 'sold' => $this->sold, 'features' => $this->features];
    }

    public function updated(string $property): void
    {
        $this->clean();
        if ($property === 'name') {
            $this->nameTouched = true;
        }
    }

    /** A switch feature's choice: '' (default), 'on' or 'off'. */
    public function pick(string $feature, string $value): void
    {
        $this->operator();
        if (array_key_exists($feature, FeatureRegistry::onPlans()) && ! PlanFeatureText::isLimit($feature) && in_array($value, ['', 'on', 'off'], true)) {
            $this->features[self::field($feature)] = $value;
        }
    }

    public function toggleSold(): void
    {
        $this->operator();
        $this->sold = ! $this->sold;
    }

    /** "Bỏ thay đổi": back to the saved plan. */
    public function resetChanges(): void
    {
        $this->operator();
        $this->name = $this->base['name'];
        $this->sold = $this->base['sold'];
        $this->features = $this->base['features'];
        $this->tried = $this->nameTouched = false;
        $this->error = '';
    }

    /** "Lưu gói" / "Thêm gói": save, then back to the list with what changed and "Hoàn tác". */
    public function save(): void
    {
        if ($this->store()) {
            $this->leaveSaved(route('platform.plans.index'));
        }
    }

    /**
     * The save of the unsaved-changes dialog: the dialog itself goes on where the member was going.
     * A refused save leaves the changes counted and the refusal on the page, so the dialog stays.
     */
    public function saveQuietly(): void
    {
        if ($this->store()) {
            session()->forget('plans.toast'); // the list's message: the member may be going elsewhere
        }
    }

    public function render(): View
    {
        $user = auth()->user();
        $canPlans = app(PlanAccess::class)->plans($user);
        $this->clean();

        $plan = $this->opened ?? ($this->planKey !== null ? self::read($this->planKey) : null);
        $numErrors = $this->numberErrors();
        $view = view('admin::livewire.platform.plans.edit', [
            'canPlans' => $canPlans,
            'group' => $canPlans ? '' : app(PlanAccess::class)->groupName($user),
            'customers' => $plan !== null && $canPlans ? $this->customers : 0,
            'status' => $this->status($plan),
            'changes' => $this->changes(),
            'numErrors' => $numErrors,
            'impact' => $plan !== null && $canPlans ? app(PlanImpact::class)->lines($plan->id, $this->lowered($numErrors)) : [],
            'price' => $canPlans ? self::priceCard($plan) : null,
            'canPricing' => $canPlans && app(PricingBoard::class)->canView($user),
            'nameError' => ($this->nameTouched || $this->tried) && trim($this->name) === '',
            'effective' => PlanCatalog::effective($this->grants()),
            'invitation' => $canPlans && app(UpgradeInvitation::class)->isOn(),
        ]);
        $view->title($this->planKey === null ? __('admin.plans_add') : __('admin.plans_edit_title', ['name' => $this->base['name']]));

        return $view;
    }

    /** The plan of that key and, in the same statement, whether it is the custom plan (`is_composition`). */
    private static function read(string $key): ?Plan
    {
        return Plan::query()->select('plans.*')
            ->selectSub(DB::table('billing_items')->select('is_composition')->whereColumn('billing_items.plan_id', 'plans.id'), 'is_composition')
            ->where('plans.key', $key)->first();
    }

    /**
     * What «Giá bán» says: the price in force now, or why there is none (`free`, `none`: no price yet,
     * `new`: the plan is not saved yet, `composed`: the custom plan, priced by the features each customer
     * chooses, so it never has a price of its own nor a place to set one).
     *
     * @return array{state: 'priced'|'free'|'none'|'new'|'composed', price: int, yearly: ?int}
     */
    private static function priceCard(?Plan $plan): array
    {
        $price = null;
        $state = match (true) {
            $plan === null => 'new',
            $plan->getAttribute('is_composition') === true => 'composed',
            default => 'free',
        };
        if ($plan !== null && $state === 'free' && $plan->getAttribute('is_free') !== true) {
            $price = PricingBoard::planPrice($plan->id);
            $state = $price === null ? 'none' : 'priced';
        }

        return ['state' => $state, 'price' => $price['price'] ?? 0, 'yearly' => $price['yearly'] ?? null];
    }

    /**
     * The rows whose value now gives customers less than the saved plan does (an empty row counting as
     * its default), leaving out a row whose number is wrong.
     *
     * @param  array<string, string>  $numErrors
     * @return array<string, bool|int> feature key → the new value
     */
    private function lowered(array $numErrors): array
    {
        $lowered = [];
        foreach ($this->draft() as $key => $value) {
            $saved = $this->base['features'][self::field($key)] ?? '';
            if ($value === $saved || isset($numErrors[$key])) {
                continue;
            }
            $default = FeatureRegistry::default($key);
            $now = self::granted($key, $value) ?? $default;
            // off is the lower of a switch's two values, as 0 is
            if ((int) $now < (int) (self::granted($key, $saved) ?? $default)) {
                $lowered[$key] = $now;
            }
        }

        return $lowered;
    }

    private function store(): bool
    {
        $actor = $this->operator();
        $this->clean();
        $this->tried = true;
        $this->nameTouched = true;

        if (trim($this->name) === '') {
            $this->error = 'name_required';

            return false;
        }
        if ($this->numberErrors() !== []) {
            $this->error = 'num';

            return false;
        }

        $plans = app(PlatformPlans::class);
        $grants = $this->grants();
        $planId = null;
        if ($this->planKey !== null) {
            $id = Plan::query()->where('key', $this->planKey)->value('id');
            abort_if($id === null, 404);
            $planId = Cast::int($id);
        }

        $before = null;
        $after = null;
        try {
            $saved = DB::transaction(function () use ($plans, $actor, $planId, $grants, &$before, &$after): Plan {
                if ($planId === null) {
                    $plan = $plans->create($actor, $this->name, $this->sold);
                    $plans->setFeatures($actor, $plan, $grants);

                    return $plan;
                }

                // locked until the save commits: nothing changes the plan between the check and the write
                $plan = Plan::query()->whereKey($planId)->lockForUpdate()->first();
                abort_if($plan === null, 404);
                $stored = PlanCatalog::grantsOf($plan);
                if ($plan->name !== $this->base['name'] || $plan->is_active !== $this->base['sold'] || self::fieldsFrom($stored) !== $this->base['features']) {
                    throw new PlanChangeRejectedException('plan_changed');
                }
                $before = ['name' => $plan->name, 'sold' => $plan->is_active, 'features' => $stored];

                if (trim($this->name) !== $plan->name || $this->sold !== $plan->is_active) {
                    $plans->update($actor, $plan, $this->name, $this->sold);
                }
                if ($this->features !== $this->base['features']) {
                    $plans->setFeatures($actor, $plan, $grants);
                }
                $after = ['name' => $plan->name, 'sold' => $plan->is_active, 'features' => PlanCatalog::grantsOf($plan)];

                return $plan;
            });
        } catch (AuthorizationException) {
            abort(403);
        } catch (PlanChangeRejectedException|FeatureChangeRejectedException $e) {
            $this->error = match (true) {
                // a plan removed meanwhile reads as one changed elsewhere: reload and see
                in_array($e->reason, ['plan_changed', 'unknown_plan'], true) => 'changed',
                in_array($e->reason, ['name_required', 'unknown_feature', 'wrong_kind', 'plan_not_ready', 'plan_composed'], true) => $e->reason,
                default => 'changed',
            };

            return false;
        }

        $this->error = '';
        $this->features = self::fieldsOf($saved);
        $this->base = ['name' => $saved->name, 'sold' => $saved->is_active, 'features' => $this->features];
        $this->name = $saved->name;
        $this->planKey = $saved->key;
        $this->customers = app(PlanCatalog::class)->customersOn($saved);

        if ($before === null) {
            session()->put('plans.toast', [
                'text' => __($saved->is_active ? 'admin.plans_toast_added_sold' : 'admin.plans_toast_added', ['name' => $saved->name]),
                // a plan just added and not on sale can be taken back; one put on sale stays
                'undo' => $saved->is_active ? null : ['kind' => 'discard', 'plan' => $saved->key, 'after' => ['name' => $saved->name, 'features' => PlanCatalog::grantsOf($saved)]],
            ]);
        } else {
            session()->put('plans.toast', [
                'text' => $this->customers > 0
                    ? __('admin.plans_toast_saved_applied', ['name' => $saved->name, 'n' => $this->customers])
                    : __('admin.plans_toast_saved', ['name' => $saved->name]),
                // "Hoàn tác" puts $before back only while the plan is still as this save left it
                'undo' => ['kind' => 'restore', 'plan' => $saved->key, 'after' => $after] + $before,
            ]);
        }

        return true;
    }

    /** @return array<string, bool|int> the table as PlatformPlans takes it: a feature left empty is not granted */
    private function grants(): array
    {
        $grants = [];
        foreach ($this->draft() as $key => $value) {
            $grant = self::granted($key, $value);
            if ($grant !== null) {
                $grants[$key] = $grant;
            }
        }

        return $grants;
    }

    /** What a form value grants; null when it is empty (the default applies) or not a number a limit takes. */
    private static function granted(string $key, string $value): bool|int|null
    {
        if ($value === '') {
            return null;
        }
        if (! PlanFeatureText::isLimit($key)) {
            return $value === 'on';
        }

        return preg_match('/^\d{1,9}$/', $value) === 1 ? (int) $value : null;
    }

    /** @return array<string, string> feature key → what is wrong with its number */
    private function numberErrors(): array
    {
        $errors = [];
        foreach ($this->draft() as $key => $value) {
            if ($value === '' || ! PlanFeatureText::isLimit($key)) {
                continue;
            }
            $shown = $this->tried || $value !== ($this->base['features'][self::field($key)] ?? '');
            $min = PlanFeatureText::min($key);
            if ($shown && preg_match('/^\d{1,9}$/', $value) !== 1) {
                $errors[$key] = Cast::string(__('admin.plans_err_whole_number'));
            } elseif ($shown && (int) $value < $min) {
                $errors[$key] = Cast::string(__('admin.plans_err_min', ['min' => $min, 'unit' => PlanFeatureText::unit($key)]));
            }
        }

        return $errors;
    }

    private function changes(): int
    {
        $n = (int) (trim($this->name) !== $this->base['name']) + (int) ($this->sold !== $this->base['sold']);
        foreach ($this->features as $field => $value) {
            $n += (int) ($value !== ($this->base['features'][$field] ?? ''));
        }

        return $n;
    }

    /** @return 'ok'|'off'|'new' as the list tells them (PlanCatalog::plans()): a plan with customers was given out */
    private function status(?Plan $plan): string
    {
        if ($this->sold) {
            return 'ok';
        }

        return $plan !== null && ($this->customers > 0 || (Cast::arr($plan->meta)['sold_once'] ?? false) === true) ? 'off' : 'new';
    }

    private function operator(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User && app(PlanAccess::class)->plans($user), 403);

        return $user;
    }

    /** Public properties come from the browser: keep only values the screen knows. */
    private function clean(): void
    {
        $this->name = mb_substr($this->name, 0, self::NAME_MAX);
        $features = [];
        foreach (array_keys(FeatureRegistry::onPlans()) as $key) {
            $value = Cast::string($this->features[self::field($key)] ?? '');
            $features[self::field($key)] = PlanFeatureText::isLimit($key)
                ? substr((string) preg_replace('/\D/', '', $value), 0, 9)
                : (in_array($value, ['on', 'off'], true) ? $value : '');
        }
        $this->features = $features;
    }

    /** @return array<string, string> the form's values for what $plan grants now */
    private static function fieldsOf(Plan $plan): array
    {
        return self::fieldsFrom(PlanCatalog::grantsOf($plan));
    }

    /**
     * @param  array<string, bool|int>  $grants
     * @return array<string, string> every feature's form field → '' (not granted) | 'on' | 'off' | digits
     */
    private static function fieldsFrom(array $grants): array
    {
        $fields = [];
        foreach (array_keys(FeatureRegistry::onPlans()) as $key) {
            $value = $grants[$key] ?? null;
            $fields[self::field($key)] = is_bool($value) ? ($value ? 'on' : 'off') : (is_int($value) ? (string) $value : '');
        }

        return $fields;
    }

    /** The form field of a feature: its key with "__" for each dot. */
    public static function field(string $key): string
    {
        return str_replace('.', '__', $key);
    }

    /** @return array<string, string> feature key → the draft value */
    private function draft(): array
    {
        $draft = [];
        foreach (array_keys(FeatureRegistry::onPlans()) as $key) {
            $draft[$key] = $this->features[self::field($key)] ?? '';
        }

        return $draft;
    }
}
