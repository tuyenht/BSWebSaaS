<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Errors\AdminErrorPages;
use App\Modules\Admin\Errors\SupportChannels;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\Gate;

/**
 * What a section outside the website's plan says while the platform invites upgrades
 * (UpgradeInvitation): the section is in a higher plan, what it gives and, for a member who may see
 * the plan (`settings.manage`), «Xem gói nâng cấp» to the support mailbox, as every plan lock asks
 * today. Anyone else reads who can see the plan instead. Off: null, the screen keeps its neutral words.
 */
final readonly class PlanOffer
{
    public function __construct(private UpgradeInvitation $invitation) {}

    /**
     * @param  string  $module  the module key (ModuleCatalog)
     * @param  string  $name  the section as the member reads it
     * @return array{title: string, benefit: string, href: string|null, ask: string|null}|null
     */
    public function for(string $module, string $name): ?array
    {
        if (! $this->invitation->isOn()) {
            return null;
        }

        $maySee = Gate::allows('settings.manage');
        $mailto = SupportChannels::all()['mailto'];
        $holders = $maySee ? [] : AdminErrorPages::rolesHolding('settings.manage');

        return [
            'title' => Cast::string(__('errors.lock.up_title', ['module' => $name])),
            'benefit' => Cast::string(__(match ($module) {
                'catalog', 'media', 'contacts', 'menus' => 'errors.lock.benefit_'.$module,
                'users' => 'admin.members.plan_up_text',
                default => 'errors.lock.benefit_any',
            })),
            'href' => $maySee && $mailto !== '' ? $mailto : null,
            'ask' => match (true) {
                $maySee => null,
                $holders === [] => Cast::string(__('errors.lock.ask_manager')),
                default => Cast::string(__('errors.lock.ask', ['groups' => implode(', ', $holders)])),
            },
        ];
    }
}
