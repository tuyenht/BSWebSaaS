<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Plans;

use App\Modules\Admin\Notifications\UpgradeRequestedNotification;
use App\Modules\Admin\Support\AdminPlane;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Billing\Policies\CustomerBillingPolicy;
use App\Modules\Billing\Support\CustomerBilling;
use App\Modules\Cms\Support\SitePersonName;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Notifications\Messages\SiteNotice;
use App\Modules\Notifications\Support\NotificationPreferences;
use App\Modules\Rbac\Support\MembershipLock;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\PermissionRegistrar;

/**
 * «Nhờ nâng gói»: a member who meets a feature the website's plan does not have asks the people who
 * handle its plan and billing to open it. Any screen calls ask() on the press and askedOn() to draw
 * «Đã nhờ ngày …».
 *
 * Only a feature that is on or off is asked for. Limits (members, storage, AI words…) are not asked for
 * here yet and are refused as unknown: a website may have some already, and no sentence says «more of it».
 *
 * Told are the members of this website, by their roles here, who may read its billing
 * (CustomerBillingPolicy): each through the bell and by mail as they chose (NotificationPreferences).
 * Never the asker, platform staff without a role here, or anyone of another website.
 *
 * One asking per person and feature in EVERY_DAYS days, and PER_DAY per person in 24 hours, on each
 * website. Both are read from the audit rows the askings leave, so nothing is counted twice or lost with
 * a cache. The bell notices and the audit row are written in one transaction: an asking is on record exactly
 * when there was somebody to tell. The mails leave after it, and one that fails takes nothing back: whoever
 * takes mail only is then not told, the failure is logged, and the member may ask again after EVERY_DAYS.
 */
final readonly class AskToUpgrade
{
    /** The notice's kind (NotificationKinds). */
    public const string KIND = 'member.upgrade_requested';

    /** The audit code of an asking (AuditCatalog); the limits below are read from these rows. */
    public const string ACTION = 'settings.plan.upgrade_requested';

    public const int EVERY_DAYS = 7;

    public const int PER_DAY = 5;

    /** What the plan page «Gói & mức dùng» asks for; the right to handle the billing does not bring it. */
    private const string PLAN_PAGE = 'settings.manage';

    public function __construct(
        private CurrentSite $site,
        private SupportSession $support,
        private MembershipLock $lock,
        private Entitlement $entitlement,
        private PermissionRegistrar $registrar,
        private SiteTime $time,
    ) {}

    /**
     * Ask for $featureKey. `sent` says whether anybody was told, `say` is the sentence for the member, in
     * the language of the page. Nothing is sent or kept when `sent` is false.
     *
     * @return array{sent: bool, say: string}
     */
    public function ask(User $asker, string $featureKey): array
    {
        $refusal = $this->refusal($asker, $featureKey);
        if ($refusal !== null) {
            return ['sent' => false, 'say' => $refusal];
        }

        return DB::transaction(function () use ($asker, $featureKey): array {
            // the person's askings on this website run one after the other: the second of two presses at
            // once waits here, then finds the first one's row
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['ask-to-upgrade:'.$this->site->id().':'.Cast::int($asker->getKey())]);

            $asked = $this->asked($asker);
            $refusal = $this->tooSoon($asked, $featureKey);
            if ($refusal !== null) {
                return ['sent' => false, 'say' => $refusal];
            }

            $holders = $this->holders($asker);
            $bell = $holders->filter(static fn (User $user): bool => NotificationPreferences::wants($user, self::KIND, 'in_app'));
            $mail = $holders->filter(static fn (User $user): bool => ! $user->hasNoAddress() && NotificationPreferences::wants($user, self::KIND, 'mail'));
            if ($bell->isEmpty() && $mail->isEmpty()) {
                return ['sent' => false, 'say' => self::words('nobody')];
            }

            $facts = $this->facts($asker, $featureKey);
            Notification::send($bell, new SiteNotice(self::KIND, $facts));
            Audit::recordOrFail(self::ACTION, [
                'site_id' => $this->site->id(),
                'actor_id' => $asker->getKey(),
                'actor_label' => $asker->email,
                'auditable_type' => User::class,
                'auditable_id' => $asker->getKey(),
                'meta' => ['feature' => $featureKey],
            ]);
            $readers = $this->openingPlanPage($mail);
            foreach ($mail as $user) {
                (new UpgradeRequestedNotification($facts, $featureKey, $readers->contains($user)))->forCurrentSite()->tellAfterCommit($user);
            }

            return ['sent' => true, 'say' => self::words('sent')];
        });
    }

    /**
     * When $asker last asked for $featureKey on this website (UTC), while it still stands in the way of
     * asking again; null when they may ask.
     */
    public function askedOn(User $asker, string $featureKey): ?CarbonImmutable
    {
        return $this->site->hasId() ? self::lastFor($this->asked($asker), $featureKey) : null;
    }

    /** Why $asker cannot ask for $featureKey here at all, or null. */
    private function refusal(User $asker, string $featureKey): ?string
    {
        // roles are read for the permission team, which must be this website
        if (AdminPlane::isPlatform() || ! $this->site->hasId() || $this->registrar->getPermissionsTeamId() !== $this->site->id()) {
            return self::words('not_member');
        }
        // nobody asks in a member's name
        if ($this->support->active()) {
            return Cast::string(__('admin.support.locked'));
        }
        if ($this->lock->outsideStaff($asker, $this->site->id()) || ! $asker->roles()->exists()) {
            return self::words('not_member');
        }
        // a switch that takes from the customer is nothing to ask for, and a limit is not asked for here yet
        if (! array_key_exists($featureKey, FeatureRegistry::onPlans()) || FeatureRegistry::restricts($featureKey) || PlanFeatureText::isLimit($featureKey)) {
            return self::words('unknown');
        }
        if ($this->entitlement->featureEnabled($featureKey)) {
            return self::words('has', ['feature' => PlanFeatureText::name($featureKey)]);
        }

        $gate = Gate::forUser($asker);
        if (! $gate->allows('view', CustomerBilling::class)) {
            return null;
        }

        // the page is named only to somebody who can open it
        return $gate->allows(self::PLAN_PAGE)
            ? self::words('own', ['page' => Cast::string(__('admin.pu.title'))])
            : self::words('own_no_page');
    }

    /** @param  list<array{feature: string, at: CarbonImmutable}>  $asked */
    private function tooSoon(array $asked, string $featureKey): ?string
    {
        $last = self::lastFor($asked, $featureKey);
        if ($last !== null) {
            return self::words('already', [
                'feature' => PlanFeatureText::name($featureKey),
                'day' => $this->time->day($last, app()->getLocale()),
                'days' => self::EVERY_DAYS,
            ]);
        }

        $dayAgo = now()->subDay();
        $today = array_filter($asked, static fn (array $asking): bool => $asking['at']->greaterThan($dayAgo));

        return count($today) >= self::PER_DAY ? self::words('too_many', ['count' => self::PER_DAY]) : null;
    }

    /**
     * What $asker asked for on this website in the last EVERY_DAYS days, newest first: at most PER_DAY rows
     * for each of those days, found by the person the row is about (audit_logs' auditable index) in the one
     * or two months the period touches.
     *
     * @return list<array{feature: string, at: CarbonImmutable}>
     */
    private function asked(User $asker): array
    {
        $asked = [];
        $rows = AuditLog::query()
            ->where('site_id', $this->site->id())
            ->where('auditable_type', User::class)
            ->where('auditable_id', $asker->getKey())
            ->where('action', self::ACTION)
            ->where('created_at', '>', now()->subDays(self::EVERY_DAYS))
            ->orderByDesc('created_at')
            ->get(['meta', 'created_at']);
        foreach ($rows as $row) {
            $at = $row->getAttribute('created_at');
            if ($at instanceof DateTimeInterface) {
                $asked[] = ['feature' => Cast::string($row->meta['feature'] ?? ''), 'at' => CarbonImmutable::instance($at)];
            }
        }

        return $asked;
    }

    /** @param  list<array{feature: string, at: CarbonImmutable}>  $asked  newest first */
    private static function lastFor(array $asked, string $featureKey): ?CarbonImmutable
    {
        foreach ($asked as $asking) {
            if ($asking['feature'] === $featureKey) {
                return $asking['at'];
            }
        }

        return null;
    }

    /**
     * The members of this website who handle its plan and billing, but $asker. A right without a role here
     * is nobody's: only a role lets a person into the website.
     *
     * @return Collection<int, User>
     */
    private function holders(User $asker): Collection
    {
        return User::query()
            ->holdingPermission(CustomerBillingPolicy::PERMISSION)
            ->whereHas('roles')
            ->whereKeyNot($asker->getKey())
            ->orderBy('id')
            ->get();
    }

    /**
     * Those of $people who can open the plan page here, in one query however many they are; none for nobody.
     *
     * @param  Collection<int, User>  $people
     * @return Collection<int, User>
     */
    private function openingPlanPage(Collection $people): Collection
    {
        return $people->isEmpty() ? $people : User::query()->whereKey($people->modelKeys())->holdingPermission(self::PLAN_PAGE)->get(['id']);
    }

    /**
     * What the notice keeps: who asks, by the rule for every notice (never their e-mail), and the feature's
     * key, both worded for each reader (NoticeWords).
     *
     * @return array{by_platform: bool|null, actor?: string, requester: string, feature_key: string}
     */
    private function facts(User $asker, string $featureKey): array
    {
        return [...SitePersonName::actorFacts($asker, $this->site->id()), 'requester' => Cast::string($asker->ulid), 'feature_key' => $featureKey];
    }

    /** @param  array<string, string|int>  $facts */
    private static function words(string $sentence, array $facts = []): string
    {
        return Cast::string(__('admin.ask_upgrade.'.$sentence, $facts));
    }
}
