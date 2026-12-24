<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Platform\Promotions;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Livewire\Concerns\PicksPromotionCustomers;
use App\Modules\Admin\Support\Plans\PlanAccess;
use App\Modules\Admin\Support\Promotions\PromotionText;
use App\Modules\Billing\Actions\AddPromotionAccounts;
use App\Modules\Billing\Actions\DecidePromotion;
use App\Modules\Billing\Actions\RemovePromotionAccount;
use App\Modules\Billing\Actions\StopPromotion;
use App\Modules\Billing\Exceptions\PromotionRefused;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\PromotionBoard;
use App\Modules\Billing\Support\PromotionDesk;
use App\Modules\Billing\Support\PromotionNeed;
use App\Modules\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One promotion (boards 3, 5 and 6): what it is, what its state means, the decision while it waits, «Dừng»
 * once it is approved, and its list of customers.
 *
 * The decision passes the submitted_at this page showed when it opened, so one taken back, changed and
 * submitted again meanwhile is refused until the page is loaded again. Who sees the decision buttons is
 * PromotionDesk::standing(); DecidePromotion and the database check it again.
 */
#[Layout('admin::layouts.platform')]
final class Show extends Component
{
    use ConsoleOnly;
    use PicksPromotionCustomers;

    public const int BASIS_MAX = 1000;

    public const int REASON_MAX = 500;

    /** The states an approved promotion can still be stopped from: one past its end is over already. */
    private const array STOPPABLE = ['scheduled', 'running', 'used_up', 'budget_spent'];

    #[Locked]
    public string $ulid = '';

    /** The submission this page showed when it opened, to the microsecond. */
    #[Locked]
    public string $submittedAt = '';

    public string $basis = '';

    public string $reason = '';

    public bool $stopOpen = false;

    /** @var array<string, string> field → why it was refused, in words */
    #[Locked]
    public array $refused = [];

    #[Locked]
    public string $toast = '';

    #[Locked]
    public int $toastSeq = 0;

    public function boot(): void
    {
        abort_unless(auth()->user() instanceof User, 403);
    }

    public function mount(string $promotion): void
    {
        $user = auth()->user();
        if (! $user instanceof User || ! app(BillingAccess::class)->allows($user)) {
            return;
        }
        $row = app(PromotionBoard::class)->one($user, $promotion);
        abort_if($row === null, 404);
        $this->ulid = $row['ulid'];
        $this->submittedAt = $row['submitted_at'] === null ? '' : Catalog::at($row['submitted_at']);
        $handed = session('promotions.toast');
        if (is_string($handed)) {
            $this->say($handed);
        }
    }

    /** @throws AuthorizationException */
    public function updating(string $property, mixed $value): void
    {
        $this->operator();
        $ok = $property === 'stopOpen' ? is_bool($value)
            : in_array($property, ['basis', 'reason', 'customerSearch'], true) && is_string($value) && mb_strlen($value) <= 5000;
        if (! $ok) {
            throw new AuthorizationException;
        }
    }

    public function updated(string $property): void
    {
        unset($this->refused[$property]);
    }

    /** «Duyệt và cho chạy»; what is typed as a reason is kept as the approver's note. */
    public function approve(): void
    {
        $this->act(function (User $actor): void {
            app(DecidePromotion::class)->approve($actor, $this->ulid, $this->shown(), $this->basis, $this->reason);
            $row = app(PromotionBoard::class)->one($actor, $this->ulid);
            $this->say(PromotionText::say(($row['state'] ?? '') === 'over' ? 'toast_approved_over' : 'toast_approved', [
                'name' => $row['name'] ?? '', 'date' => ($row['starts_at'] ?? null) === null ? '' : PromotionText::day($row['starts_at']),
            ]));
        });
    }

    public function reject(): void
    {
        $this->act(function (User $actor): void {
            app(DecidePromotion::class)->reject($actor, $this->ulid, $this->shown(), $this->reason);
            $this->say(PromotionText::say('toast_rejected'));
        });
    }

    public function stop(): void
    {
        $this->act(function (User $actor): void {
            // over since the page was opened: there is nothing left to stop
            if ((app(PromotionBoard::class)->one($actor, $this->ulid)['state'] ?? '') === 'over') {
                throw new PromotionRefused(PromotionRefused::NOT_APPROVED);
            }
            app(StopPromotion::class)->handle($actor, $this->ulid);
            $this->say(PromotionText::say('toast_stopped'));
        });
        $this->stopOpen = false;
    }

    public function addCustomer(string $customer): void
    {
        $this->act(function (User $actor) use ($customer): void {
            app(AddPromotionAccounts::class)->handle($actor, $this->ulid, [$customer]);
            $this->customerSearch = '';
            $this->dispatch('promo-focus', id: 'km-customer-search');
        });
    }

    public function removeCustomer(string $customer): void
    {
        $this->act(function (User $actor) use ($customer): void {
            app(RemovePromotionAccount::class)->handle($actor, $this->ulid, $customer);
            $this->dispatch('promo-focus', id: 'km-customers-h');
        });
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
        if (! $user instanceof User || ! app(BillingAccess::class)->allows($user)) {
            return $this->titled(view('admin::livewire.platform.promotions.show', ['may' => false]), PromotionText::say('title'));
        }
        $desk = app(PromotionDesk::class);
        $row = app(PromotionBoard::class)->one($user, $this->ulid);
        abort_if($row === null, 404);

        $pending = $row['state'] === PromotionDesk::PENDING;
        $standing = $desk->standing($user, $this->ulid);
        $forList = $row['audience'] === PromotionDesk::ACCOUNTS;
        $open = in_array($row['state'], [...self::STOPPABLE, 'over'], true);
        $limited = $row['max_uses'] !== null || $row['budget_vnd'] !== null;
        $list = $forList ? $desk->customers($user, $this->ulid, $this->listTrail === [] ? null : $this->listTrail[array_key_last($this->listTrail)]) : ['rows' => [], 'next' => null, 'total' => 0];
        $this->listNext = $list['next'];
        $found = $forList && $open && $limited ? $this->foundCustomers($user, $this->ulid) : ['rows' => [], 'more' => false];

        return $this->titled(view('admin::livewire.platform.promotions.show', [
            'may' => true,
            'row' => $row,
            'items' => $desk->items($user),
            'need' => $pending ? PromotionNeed::of($row['benefits'], $row['budget_vnd']) : null,
            'decides' => $pending && ($standing['may'] ?? false),
            'ended' => $row['ends_at']?->isPast() ?? false,
            'mine' => $pending && $standing !== null ? $this->mine($standing) : '',
            'creatorGroup' => ($standing['creator'] ?? null) === null ? '' : app(PlanAccess::class)->groupName($standing['creator']),
            'stoppable' => in_array($row['state'], self::STOPPABLE, true),
            'forList' => $forList,
            'list' => $list['rows'],
            'total' => $list['total'],
            'changesList' => $open,
            'addsToList' => $open && $limited,
            'found' => $found['rows'],
            'foundMore' => $found['more'],
        ]), $row['name']);
    }

    private function titled(View $view, string $title): View
    {
        $view->title($title);

        return $view;
    }

    /**
     * «Người tạo và người gửi»: what the member did on this promotion; '' when nothing.
     *
     * @param  array{created: bool, submitted: bool, terms: bool, ...}  $standing
     */
    private function mine(array $standing): string
    {
        $parts = [];
        foreach (['created', 'submitted', 'terms'] as $did) {
            if ($standing[$did]) {
                $parts[] = PromotionText::say('you_'.$did);
            }
        }
        $last = array_pop($parts);

        return $last === null ? '' : ucfirst($parts === [] ? $last : PromotionText::say('you_and', ['first' => implode(', ', $parts), 'last' => $last]));
    }

    /** The submission shown when the page opened; none reads as never, which no submission equals. */
    private function shown(): CarbonImmutable
    {
        return $this->submittedAt === '' ? CarbonImmutable::createFromTimestampUTC(0) : CarbonImmutable::parse($this->submittedAt);
    }

    /**
     * Runs one change for a member who manages billing; what the engine refuses is said at its field.
     *
     * @param  callable(User): void  $change
     */
    private function act(callable $change): void
    {
        $actor = $this->operator();
        $this->refused = [];
        try {
            $change($actor);
        } catch (PromotionRefused $e) {
            $this->refused[match ($e->reason) {
                PromotionRefused::LEGAL_BASIS_REQUIRED => 'basis',
                PromotionRefused::REASON_REQUIRED => 'reason',
                PromotionRefused::TEXT_TOO_LONG => $this->tooLong($actor),
                PromotionRefused::CUSTOMERS_INVALID, PromotionRefused::CUSTOMER_NOT_FOUND, PromotionRefused::CUSTOMER_HAS_USED,
                PromotionRefused::LIST_FIXED, PromotionRefused::LIST_IS_THE_LIMIT, PromotionRefused::FOR_EVERYONE => 'customers',
                default => 'page',
            }] = $e->text();
        }
    }

    /** The field that holds more than it may: the basis is asked for only above the ceiling, and drawn only then. */
    private function tooLong(User $actor): string
    {
        return match (true) {
            mb_strlen(trim($this->reason)) > self::REASON_MAX => 'reason',
            app(PromotionBoard::class)->one($actor, $this->ulid)['over_ceiling'] ?? false => 'basis',
            default => 'page',
        };
    }

    private function say(string $text): void
    {
        $this->toast = $text;
        $this->toastSeq++;
    }

    /** The signed-in member, when they manage billing; anyone else is refused. */
    private function operator(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User && app(BillingAccess::class)->allows($user), 403);

        return $user;
    }
}
