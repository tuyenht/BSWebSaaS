<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Sites;

use App\Modules\Admin\Notifications\NewWebsiteRequestedNotification;
use App\Modules\Admin\Support\AdminPlane;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\CustomerBilling;
use App\Modules\Cms\Support\SitePersonName;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Support\MembershipLock;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\PermissionRegistrar;

/**
 * «Gửi đề nghị cho chủ»: a member who may not order a further website asks the account owner to. By mail
 * only: the owner may have no role on this website, so there is no bell of theirs to ring here.
 *
 * One asking per person in EVERY_DAYS days on each website, read from the audit rows the askings leave. Who
 * may not order here is the page's to say; everything else about who may ask is checked by owner().
 */
final readonly class AskForNewWebsite
{
    /** The audit code of an asking (AuditCatalog); the limit is read from these rows. */
    public const string ACTION = 'settings.new_website.asked';

    public const int EVERY_DAYS = 7;

    public function __construct(
        private CurrentSite $site,
        private SupportSession $support,
        private MembershipLock $lock,
        private PermissionRegistrar $registrar,
    ) {}

    /**
     * The account owner $asker may send the request to; null when they may send none: ordering is off, they
     * are no real member of this website (or staff are signed in as them), or the customer has no other
     * person as owner with a mail address.
     */
    public function owner(User $asker, ?int $ownerId): ?User
    {
        // roles are read for the permission team, which must be this website
        if ($ownerId === null || ! CheckoutSwitch::enabled() || AdminPlane::isPlatform() || ! $this->site->hasId()
            || $this->registrar->getPermissionsTeamId() !== $this->site->id() || $this->support->active()
            || $ownerId === Cast::int($asker->getKey()) || $this->lock->outsideStaff($asker, $this->site->id()) || ! $asker->roles()->exists()) {
            return null;
        }
        $owner = User::query()->find($ownerId);

        return $owner === null || $owner->hasNoAddress() ? null : $owner;
    }

    /** When $asker last asked on this website, while that still stands in the way of asking again. */
    public function askedOn(User $asker): ?CarbonImmutable
    {
        $at = AuditLog::query()
            ->where('site_id', $this->site->id())
            ->where('auditable_type', User::class)
            ->where('auditable_id', $asker->getKey())
            ->where('action', self::ACTION)
            ->where('created_at', '>', now()->subDays(self::EVERY_DAYS))
            ->orderByDesc('created_at')
            ->first(['created_at'])
            ?->getAttribute('created_at');

        return $at instanceof DateTimeInterface ? CarbonImmutable::instance($at) : null;
    }

    /** Send the request; whether it was sent now. The mail leaves once the asking is on record. */
    public function ask(User $asker, ?int $ownerId): bool
    {
        $owner = $this->owner($asker, $ownerId);
        if ($owner === null) {
            return false;
        }

        return DB::transaction(function () use ($asker, $owner): bool {
            // the second of two presses at once waits here, then finds the first one's row
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['ask-new-website:'.$this->site->id().':'.Cast::int($asker->getKey())]);
            if ($this->askedOn($asker) !== null) {
                return false;
            }
            Audit::recordOrFail(self::ACTION, [
                'site_id' => $this->site->id(),
                'actor_id' => $asker->getKey(),
                'actor_label' => $asker->email,
                'auditable_type' => User::class,
                'auditable_id' => $asker->getKey(),
            ]);
            // the mail is sent for no website: the owner's language, this website's when they chose none, is read here
            (new NewWebsiteRequestedNotification(
                SitePersonName::actorFacts($asker, $this->site->id()),
                Cast::string(DB::table('sites')->where('id', $this->site->id())->value('name')),
                $this->opensFor($owner) ? route('admin.websites.new') : null,
            ))->locale($owner->preferredLocale() ?? app()->getLocale())->tellAfterCommit($owner);

            return true;
        });
    }

    /** Whether $owner can order on this website's admin, so that the mail may lead them there. */
    private function opensFor(User $owner): bool
    {
        return $owner->roles()->exists() && Gate::forUser($owner)->allows('pay', CustomerBilling::class);
    }
}
