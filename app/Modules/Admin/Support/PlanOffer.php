<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Errors\AdminErrorPages;
use App\Modules\Billing\Policies\CustomerBillingPolicy;
use App\Modules\Shared\Support\Cast;

/**
 * What a section outside the website's plan says while the platform invites upgrades
 * (UpgradeInvitation): the section is in a higher plan, what it gives and, for a member who may take
 * one (UpgradeInvitation::mayTake()), «Xem gói nâng cấp» or «Liên hệ hỗ trợ», as every plan lock leads them
 * (UpgradeInvitation::way()). Anyone else reads who handles the website's payments instead. Off: null, the screen
 * keeps its neutral words.
 */
final readonly class PlanOffer
{
    public function __construct(private UpgradeInvitation $invitation) {}

    /**
     * @param  string  $module  the module key (ModuleCatalog)
     * @param  string  $name  the section as the member reads it
     * @return array{title: string, benefit: string, href: string|null, label: string, icon: string|null, ask: string|null}|null
     */
    public function for(string $module, string $name): ?array
    {
        if (! $this->invitation->isOn()) {
            return null;
        }

        $mayTake = UpgradeInvitation::mayTake();
        $way = UpgradeInvitation::way();
        $holders = $mayTake ? [] : AdminErrorPages::rolesHolding(CustomerBillingPolicy::PERMISSION);

        return [
            'title' => Cast::string(__('errors.lock.up_title', ['module' => $name])),
            'benefit' => Cast::string(__(match ($module) {
                'catalog', 'media', 'contacts', 'menus' => 'errors.lock.benefit_'.$module,
                'users' => 'admin.members.plan_up_text',
                default => 'errors.lock.benefit_any',
            })),
            'href' => $mayTake && $way['href'] !== '' ? $way['href'] : null,
            'label' => $way['label'],
            'icon' => $way['icon'],
            'ask' => match (true) {
                $mayTake => null,
                $holders === [] => Cast::string(__('errors.lock.ask_manager')),
                default => Cast::string(__('errors.lock.ask', ['groups' => implode(', ', $holders)])),
            },
        ];
    }
}
