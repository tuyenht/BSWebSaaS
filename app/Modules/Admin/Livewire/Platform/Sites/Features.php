<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Platform\Sites;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Support\Customers\CustomerPermissions;
use App\Modules\Admin\Support\Customers\PlanChangePreview;
use App\Modules\Admin\Support\Plans\PlanFeatureText;
use App\Modules\Admin\Support\SiteFeatures;
use App\Modules\Admin\Support\Sites\SiteFeatureRows;
use App\Modules\Admin\Support\Sites\SitePermissions;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Actions\OverrideSiteFeature;
use App\Modules\Tenancy\Exceptions\FeatureChangeRejectedException;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * A website's «Tính năng» tab (design 04): every feature with where its value comes from (its
 * plan, or the website's own value with its reason, who and when), what the website already uses of
 * it, and the value that holds; «Sửa» gives the website its own value with a reason, «Bỏ ghi đè — theo
 * gói» hands it back to the plan (with «Hoàn tác», which puts the value back with its reason, who and
 * when). A feature that belongs to the whole customer is changed by the plan only, on the customer's
 * page.
 *
 * Seeing the tab is seeing websites (`platform.sites.view`, re-checked in boot(): livewire/update
 * skips the route middleware). Every change re-checks SitePermissions::canOverrideFeatures and goes
 * through SiteFeatures (which checks again, writes through OverrideSiteFeature with the reason on the
 * row and the customer's history row, then the audit entry carrying the reason). A refused value comes
 * back as the board's plain sentence inside the dialog, which keeps what was typed.
 */
final class Features extends Component
{
    use ConsoleOnly;

    public const int REASON_MAX = OverrideSiteFeature::REASON_MAX;

    #[Locked]
    public string $siteUlid = '';

    public bool $open = false;

    /** The feature the dialog changes ('' = none). */
    #[Locked]
    public string $feature = '';

    /** The value typed or chosen: a whole number for a limit, 'on' / 'off' for a switch. */
    public string $value = '';

    public string $reason = '';

    /** A save was tried: the fields that are not right say so. */
    public bool $tried = false;

    /** Why the last save was refused: '' · unknown_feature · wrong_kind · customer_wide. */
    #[Locked]
    public string $failure = '';

    #[Locked]
    public string $toast = '';

    /** Counts the messages shown: a new one, even with the same words, starts its own timer. */
    #[Locked]
    public int $toastSeq = 0;

    /**
     * The website's own value «Hoàn tác» puts back after «Bỏ ghi đè», with its reason, who and when;
     * null = nothing to undo.
     *
     * @var array{key: string, value: bool|int, was: array{reason: string|null, set_by: int|null, at: string}}|null
     */
    #[Locked]
    public ?array $undo = null;

    /** The website read once per request (its key, name and customer). */
    private ?Site $siteModel = null;

    /**
     * The feature rows read once per request; a change empties it, so the page shows what was written.
     *
     * @var list<array{key: string, name: string, kind: 'boolean'|'limit', wide: bool, siteOnly: bool, plan: bool|int, own: bool|int|null, note: array{reason: string|null, set_by: int|null, by: string|null, at: string}|null, value: bool|int, used: int|null, over: bool, extra: int}>|null
     */
    private ?array $rowsRead = null;

    public function boot(): void
    {
        abort_unless(app(SitePermissions::class)->canView(auth()->user()), 403);
    }

    public function mount(string $ulid): void
    {
        $this->siteUlid = $ulid;
        $this->site(); // an unknown website answers 404
    }

    /** Open «Ghi đè» for one feature, with the value that holds now. */
    public function edit(string $key): void
    {
        $this->authorizeFeature($key);
        $row = $this->row($key);
        if ($row === null || $row['wide']) {
            return;
        }

        $this->feature = $key;
        $this->value = is_bool($row['value']) ? ($row['value'] ? 'on' : 'off') : (string) $row['value'];
        $this->reason = $this->failure = '';
        $this->tried = false;
        $this->open = true;
    }

    /** «Bật» / «Tắt» of a switch. */
    public function pick(string $choice): void
    {
        $this->authorizeFeature($this->feature);
        if (in_array($choice, ['on', 'off'], true)) {
            $this->value = $choice;
        }
    }

    public function save(): void
    {
        $this->authorizeFeature($this->feature);
        $row = $this->feature === '' ? null : $this->row($this->feature);
        if ($row === null) {
            $this->failure = 'unknown_feature';

            return;
        }

        $this->reason = mb_substr($this->reason, 0, self::REASON_MAX);
        $value = self::parse($row['kind'], $this->value, PlanFeatureText::min($this->feature));
        if ($value === null || trim($this->reason) === '') {
            $this->tried = true;
            if ($value !== null) {
                $this->js("document.getElementById('sf-reason')?.focus()");
            }

            return;
        }

        try {
            app(SiteFeatures::class)->override($this->member(), $this->site(), $this->feature, $value, $this->reason);
            $this->rowsRead = null;
        } catch (AuthorizationException) {
            abort(403);
        } catch (FeatureChangeRejectedException $e) {
            $this->failure = $e->reason;

            return;
        }

        $this->flash(__('admin.psites.feat_saved', ['name' => $row['name'], 'value' => PlanChangePreview::format($this->feature, $value)]));
        $this->open = false;
        $this->feature = $this->value = $this->reason = $this->failure = '';
        $this->tried = false;
    }

    /** «Bỏ ghi đè — theo gói»: the plan decides again; «Hoàn tác» can put the website's value back. */
    public function clear(string $key): void
    {
        $this->authorizeFeature($key);
        $row = $this->row($key);
        if ($row === null || $row['wide'] || $row['own'] === null) {
            return;
        }

        try {
            $was = app(SiteFeatures::class)->clear($this->member(), $this->site(), $key);
            $this->rowsRead = null;
        } catch (AuthorizationException) {
            abort(403);
        } catch (FeatureChangeRejectedException) {
            return; // a feature that cannot be the website's own has no value of its own to take away
        }

        $this->flash(__('admin.psites.feat_cleared', ['name' => $row['name'], 'plan' => PlanChangePreview::format($key, $row['plan'])]));
        $note = $row['note'] ?? null;
        $this->undo = $was === null ? null : ['key' => $key, 'value' => $was, 'was' => [
            'reason' => $note['reason'] ?? null, 'set_by' => $note['set_by'] ?? null, 'at' => $note['at'] ?? now()->toIso8601String(),
        ]];
        // the pressed button goes with the website's own value: focus stays on the same line, on «Sửa»
        $this->js('document.querySelector('.json_encode('[data-sf-edit="'.$key.'"]').')?.focus()');
    }

    public function undoClear(): void
    {
        $undo = $this->undo;
        if ($undo === null) {
            return;
        }
        $this->authorizeFeature($undo['key']);
        $this->toast = '';
        $this->undo = null;
        // only while the website still follows its plan (checked where it is written): a value set since then stays
        try {
            app(SiteFeatures::class)->restore($this->member(), $this->site(), $undo['key'], $undo['value'], $undo['was']);
            $this->rowsRead = null;
        } catch (AuthorizationException) {
            abort(403);
        } catch (FeatureChangeRejectedException) {
            // the feature changed kind meanwhile: nothing to put back
        }
    }

    /** The message $seq hid itself or was closed; a newer one stays. */
    public function dismissToast(int $seq): void
    {
        if ($seq === $this->toastSeq) {
            $this->toast = '';
            $this->undo = null;
        }
    }

    public function render(): View
    {
        $user = $this->member();
        $site = $this->site();
        $permissions = app(SitePermissions::class);
        $rows = $this->rows();
        $canEdit = $permissions->canOverrideFeatures($user);
        // a switch no plan carries is a super admin's alone: its buttons lock for anyone else
        $may = [];
        foreach ($rows as $row) {
            $may[$row['key']] = $canEdit && (! $row['siteOnly'] || $permissions->canOverrideFeatures($user, $row['key']));
        }

        $editing = null;
        if ($this->open && $this->feature !== '') {
            foreach ($rows as $row) {
                if ($row['key'] === $this->feature) {
                    $editing = $row;
                }
            }
        }

        return view('admin::livewire.platform.sites.features', [
            'site' => $site,
            'rows' => $rows,
            'canEdit' => $canEdit,
            'may' => $may,
            'lockWhy' => __('admin.psites.feat_lock', ['role' => app(CustomerPermissions::class)->groupName($user)]),
            'canOpenCustomers' => $permissions->canOpenCustomers($user),
            'editing' => $editing,
            'typed' => $editing === null ? null : self::parse($editing['kind'], $this->value, PlanFeatureText::min($editing['key'])),
            // a whole number under the least a plan may give (one language): said as the plan editor says it
            'belowMin' => $editing !== null && preg_match('/^\d{1,9}$/', trim($this->value)) === 1 && (int) trim($this->value) < PlanFeatureText::min($editing['key']),
        ]);
    }

    /** What $raw means for a feature of $kind, or null when it is not a value of that kind (a limit under $min included). */
    public static function parse(string $kind, string $raw, int $min = 0): bool|int|null
    {
        if ($kind === 'boolean') {
            return match ($raw) {
                'on' => true,
                'off' => false,
                default => null,
            };
        }

        // a limit is a whole number of at most 9 digits, as the plan editor takes it: a wider one
        // would overflow what a limit counts in (megabytes become bytes)
        $raw = trim($raw);

        return preg_match('/^\d{1,9}$/', $raw) === 1 && (int) $raw >= $min ? (int) $raw : null;
    }

    private function flash(string $message): void
    {
        $this->toast = $message;
        $this->toastSeq++;
        $this->undo = null;
    }

    /**
     * @return array{key: string, name: string, kind: 'boolean'|'limit', wide: bool, siteOnly: bool, plan: bool|int, own: bool|int|null, note: array{reason: string|null, set_by: int|null, by: string|null, at: string}|null, value: bool|int, used: int|null, over: bool, extra: int}|null
     */
    private function row(string $key): ?array
    {
        if (! FeatureRegistry::has($key)) {
            return null;
        }
        foreach ($this->rows() as $row) {
            if ($row['key'] === $key) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @return list<array{key: string, name: string, kind: 'boolean'|'limit', wide: bool, siteOnly: bool, plan: bool|int, own: bool|int|null, note: array{reason: string|null, set_by: int|null, by: string|null, at: string}|null, value: bool|int, used: int|null, over: bool, extra: int}>
     */
    private function rows(): array
    {
        return $this->rowsRead ??= app(SiteFeatureRows::class)->rows($this->site(), $this->planId(), $this->customerPlanId());
    }

    /** The website, read once per request with its plan and its customer's; an unknown key answers 404. */
    private function site(): Site
    {
        return $this->siteModel ??= Site::query()
            ->where('ulid', $this->siteUlid)
            ->with(['tenant' => fn (BelongsTo $q) => $q->withTrashed()->select(['id', 'ulid', 'plan_id'])])
            ->firstOrFail(['id', 'ulid', 'name', 'tenant_id', 'plan_id']);
    }

    /**
     * The plan the website's features are read from: the one it carries, else (not backfilled yet)
     * its customer's, as Entitlement reads it; null = no plan (every feature at its default).
     */
    private function planId(): ?int
    {
        $planId = $this->site()->plan_id ?? $this->customerPlanId();

        return $planId === null ? null : Cast::int($planId);
    }

    /** The customer's plan, which a feature of the whole customer is read from; null = no plan. */
    private function customerPlanId(): ?int
    {
        $planId = $this->site()->tenant?->plan_id;

        return $planId === null ? null : Cast::int($planId);
    }

    private function member(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    private function authorizeFeature(string $key): void
    {
        abort_unless(app(SitePermissions::class)->canOverrideFeatures($this->member(), $key === '' ? null : $key), 403);
    }
}
