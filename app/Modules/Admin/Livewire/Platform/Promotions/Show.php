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
use App\Modules\Billing\Actions\SubmitPromotion;
use App\Modules\Billing\Exceptions\PromotionRefused;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\PromotionBoard;
use App\Modules\Billing\Support\PromotionDesk;
use App\Modules\Billing\Support\PromotionNeed;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Registry\PlatformNotificationKinds;
use App\Modules\Rbac\Support\PlatformAccess;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One promotion (boards 3, 5, 6, 13 and 14): what it is, what its state means, the decision while it waits, what
 * can be done in its state («Sửa», «Gửi duyệt», «Sửa danh sách khách», «Dừng chương trình») beside its name, its
 * list of customers, and the uses that stand.
 *
 * The decision passes the submitted_at this page showed when it opened, so one taken back, changed and
 * submitted again meanwhile is refused until the page is loaded again; «Gửi duyệt» passes the updated_at it
 * showed in the same way. Who sees the decision buttons is
 * PromotionDesk::standing(); DecidePromotion and the database check it again.
 */
#[Layout('admin::layouts.platform')]
final class Show extends Component
{
    use ConsoleOnly;
    use PicksPromotionCustomers;

    public const int BASIS_MAX = 1000;

    public const int REASON_MAX = 500;

    /**
     * The states in which the page offers «Dừng chương trình» and changes the list of customers. One whose uses or
     * budget are gone is among them: it runs on when an unpaid order is cancelled and gives its use back.
     */
    private const array CHANGEABLE = ['scheduled', 'running', 'used_up', 'budget_spent'];

    /** The states an approved promotion can be in: only these can have uses. */
    private const array APPROVED = [...self::CHANGEABLE, 'over', 'stopped'];

    #[Locked]
    public string $ulid = '';

    /** The submission this page showed when it opened, to the microsecond. */
    #[Locked]
    public string $submittedAt = '';

    /** The promotion's updated_at when the page opened, to the microsecond. */
    #[Locked]
    public string $readAt = '';

    public string $basis = '';

    public string $reason = '';

    public bool $stopOpen = false;

    /** @var array<string, string> field → why it was refused, in words */
    #[Locked]
    public array $refused = [];

    /** @var list<string> the cursor of each page of the uses passed so far */
    #[Locked]
    public array $usesTrail = [];

    #[Locked]
    public ?string $usesNext = null;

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
        $this->readAt = $row['updated_at'] === null ? '' : Catalog::at($row['updated_at']);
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

    /** «Gửi duyệt» of a draft, as it was when the page opened; whether it waits or runs at once is SubmitPromotion's answer. */
    public function submit(): void
    {
        $this->act(function (User $actor): void {
            app(SubmitPromotion::class)->handle($actor, $this->ulid, self::instant($this->readAt));
            $row = app(PromotionBoard::class)->one($actor, $this->ulid);
            $this->say(PromotionText::sent($row['state'] ?? '', $row['name'] ?? '', $row['starts_at'] ?? null));
        });
    }

    /** «Duyệt và cho chạy»; what is typed as a reason is kept as the approver's note. */
    public function approve(): void
    {
        $this->act(function (User $actor): void {
            app(DecidePromotion::class)->approve($actor, $this->ulid, self::instant($this->submittedAt), $this->basis, $this->reason);
            $row = app(PromotionBoard::class)->one($actor, $this->ulid);
            $over = ($row['state'] ?? '') === 'over';
            $this->say($this->andTold($actor, PromotionText::say($over ? 'toast_approved_over' : 'toast_approved', [
                'name' => $row['name'] ?? '', 'date' => ($row['starts_at'] ?? null) === null ? '' : PromotionText::day($row['starts_at']),
            ])), $over ? 'warn' : 'success');
        });
    }

    public function reject(): void
    {
        $this->act(function (User $actor): void {
            app(DecidePromotion::class)->reject($actor, $this->ulid, self::instant($this->submittedAt), $this->reason);
            $this->say($this->andTold($actor, PromotionText::say('toast_rejected')), 'info');
        });
    }

    public function stop(): void
    {
        $this->act(function (User $actor): void {
            // over since the page was opened: there is nothing left to stop
            if ((app(PromotionBoard::class)->one($actor, $this->ulid)['state'] ?? '') === 'over') {
                $this->say(PromotionText::say('toast_over_already'), 'info');

                return;
            }
            app(StopPromotion::class)->handle($actor, $this->ulid);
            $this->say(PromotionText::say('toast_stopped'), 'info');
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

    /** The next page of the uses. */
    public function nextUses(): void
    {
        $this->operator();
        if ($this->usesNext !== null) {
            $this->usesTrail[] = $this->usesNext;
        }
    }

    public function previousUses(): void
    {
        $this->operator();
        array_pop($this->usesTrail);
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
        $changeable = in_array($row['state'], self::CHANGEABLE, true);
        $limited = $row['max_uses'] !== null || $row['budget_vnd'] !== null;
        $list = $forList ? $desk->customers($user, $this->ulid, $this->listTrail === [] ? null : $this->listTrail[array_key_last($this->listTrail)]) : ['rows' => [], 'next' => null, 'total' => 0];
        $this->listNext = $list['next'];
        $hasUses = in_array($row['state'], self::APPROVED, true);
        $uses = $hasUses ? app(PromotionBoard::class)->uses($user, $this->ulid, $this->usesTrail === [] ? null : $this->usesTrail[array_key_last($this->usesTrail)], standing: true) : ['rows' => [], 'next' => null];
        $this->usesNext = $uses['next'];
        $found = $forList && $changeable && $limited ? $this->foundCustomers($user, $this->ulid) : ['rows' => [], 'more' => false];

        return $this->titled(view('admin::livewire.platform.promotions.show', [
            'may' => true,
            'row' => $row,
            'items' => $desk->items($user),
            'need' => $pending ? PromotionNeed::of($row['benefits'], $row['budget_vnd']) : null,
            'decides' => $pending && ($standing['may'] ?? false),
            'ended' => $row['ends_at']?->isPast() ?? false,
            'mine' => $pending && $standing !== null ? $this->mine($standing) : '',
            'creatorGroup' => ($standing['creator'] ?? null) === null ? '' : app(PlanAccess::class)->groupName($standing['creator']),
            'waits' => $row['state'] === PromotionDesk::DRAFT && PromotionNeed::of($row['benefits'], $row['budget_vnd'])->approval,
            'changeable' => $changeable,
            'hasUses' => $hasUses,
            'uses' => $uses['rows'],
            'forList' => $forList,
            'list' => $list['rows'],
            'total' => $list['total'],
            'addsToList' => $changeable && $limited,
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

    /** An instant the page showed when it opened; none reads as never, which nothing stored equals. */
    private static function instant(string $shown): CarbonImmutable
    {
        return $shown === '' ? CarbonImmutable::createFromTimestampUTC(0) : CarbonImmutable::parse($shown);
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

    /** $text, and that the creator was told: said only when they hold the right to read that notice (RingStaffForPromotion). */
    private function andTold(User $actor, string $text): string
    {
        $creator = app(PromotionDesk::class)->standing($actor, $this->ulid)['creator'] ?? null;
        $right = PlatformNotificationKinds::rightOf('promotion.approved');

        return $creator !== null && $right !== null && app(PlatformAccess::class)->holds($creator, $right)
            ? PromotionText::say('toast_told', ['text' => $text]) : $text;
    }

    private function say(string $text, string $tone = 'success'): void
    {
        $this->toast = $text;
        $this->toastTone = $tone;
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
