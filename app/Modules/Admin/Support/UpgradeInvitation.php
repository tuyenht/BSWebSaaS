<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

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
     * Whether a lock asks this member to take a higher plan: the platform invites to one, and the member may see
     * the plan (`settings.manage`, as PlanOffer). Anyone else reads only what the plan lacks.
     */
    public function asksMember(): bool
    {
        return $this->isOn() && Gate::allows('settings.manage');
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
