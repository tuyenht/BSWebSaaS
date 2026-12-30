<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Errors\SupportChannels;
use App\Modules\Billing\Support\CustomerBilling;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\Gate;

/**
 * The platform switch "upgrade invitation" (owner 29/09; design.md §15.2). OFF by default: a
 * feature outside a website's plan stays hidden, or shows a neutral lock with no offer. ON — once
 * the plans are worth choosing between — the same feature shows locked with its benefit and a way
 * to see the plans.
 *
 * Stored with the other platform-wide settings (`platform_settings`, group `plans`). Read where a
 * locked feature is drawn; a screen showing several asks once and passes the answer down.
 */
final readonly class UpgradeInvitation
{
    private const string GROUP = 'plans';

    public function __construct(private PlatformSettings $settings) {}

    public function isOn(): bool
    {
        return ($this->settings->get(self::GROUP)['upgrade_invitation'] ?? false) === true;
    }

    /**
     * Whether this member may take a higher plan for the website: only who handles its payments
     * (CustomerBillingPolicy, `billing.manage`). Every offer of a plan asks this, whatever else it asks; anyone
     * else is shown no button, and reads whom to ask where the lock invites.
     */
    public static function mayTake(): bool
    {
        return Gate::allows('view', CustomerBilling::class);
    }

    /**
     * Where a lock leads a member it asks to take a higher plan, and the words and the icon its button takes with it:
     * the plans on «Gói & mức dùng» for who may open that screen (`settings.manage`, as its route asks); anyone else
     * writes to the support mailbox, and the button says so («Liên hệ hỗ trợ»). A plan is asked for by writing to or
     * calling the support desk, so with no way to reach it nothing leads there: an empty address, no button.
     *
     * @return array{href: string, label: string, icon: string|null, plans: bool} icon: null = the lock's own
     */
    public static function way(): array
    {
        $support = SupportChannels::all();
        if (Gate::allows('settings.manage')) {
            return [
                'href' => $support['mailto'] === '' && $support['tel'] === '' ? '' : route('admin.settings.plan-usage').'#pu-plans',
                'label' => Cast::string(__('admin.plan_lock.cta')), 'icon' => null, 'plans' => true,
            ];
        }

        return ['href' => $support['mailto'], 'label' => Cast::string(__('admin.pu.contact')), 'icon' => 'ri-customer-service-2', 'plans' => false];
    }

    /** Whether a lock asks this member to take a higher plan: the platform invites to one, and the member may take it. */
    public function asksMember(): bool
    {
        return $this->isOn() && self::mayTake();
    }

    /**
     * Whom to ask for a higher plan, for a member the lock does not ask to take one ($offer: asksMember(), asked
     * once by the screen); null while the platform invites to none.
     */
    public function askLine(bool $offer): ?string
    {
        return ! $offer && $this->isOn() ? Cast::string(__('admin.plan_lock.ask')) : null;
    }

    /**
     * isOn() as SQL, for a screen that reads it inside a statement it runs anyway (no round trip of its own);
     * isOnFrom() reads what it yielded.
     *
     * @return array{0: string, 1: list<string>} the SQL and its bindings
     */
    public static function expression(): array
    {
        return ["select value -> 'upgrade_invitation' = 'true'::jsonb from platform_settings where group_name = ? and key = ?", [self::GROUP, 'config']];
    }

    /** isOn() from what expression() yielded: on only for a stored true. */
    public static function isOnFrom(mixed $stored): bool
    {
        return $stored === true;
    }

    /**
     * The words of a lock: "$key" says only what the plan lacks; "{$key}_up" also offers a higher plan, and is said
     * only to a member the lock asks to take one ($offer: asksMember(), asked once by the screen).
     *
     * @param  array<string, string|int>  $replace
     */
    public static function words(string $key, bool $offer, array $replace = []): string
    {
        return Cast::string(__($offer ? $key.'_up' : $key, $replace));
    }

    public function set(bool $on): void
    {
        $this->settings->put(self::GROUP, 'config', ['upgrade_invitation' => $on] + ($this->settings->get(self::GROUP) ?? []));
    }
}
