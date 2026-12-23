<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Shared\Support\VietnameseFold;

/**
 * What the audit log's action codes mean to a person: each code's plain sentence
 * (`admin.audit.act.<code>`) and the group it is filtered under on the Audit log screen.
 *
 * The groups are a fixed table of codes, not a column written with each row: regrouping later
 * then moves old and new rows together. A group filters with `action IN (…)`, which the btree on
 * `action` serves (a `LIKE 'x.%'` prefix would not, under the database's non-C collation). Stored
 * codes are never renamed; a code missing here reads "Thao tác khác" and belongs to no group.
 * Raw codes never reach the screen.
 */
final class AuditCatalog
{
    /** @var array<string, list<string>> group key => its codes, in the order the filter lists them */
    public const array GROUPS = [
        'sign_in' => [
            'auth.login.succeeded', 'auth.login.failed', 'auth.login.throttled', 'auth.login.captcha_failed',
            'auth.login.platform_denied', 'auth.otp.locked', 'auth.otp.send_failed', 'auth.otp.throttled',
            'auth.password.reset', 'auth.password.forgot_throttled', 'auth.password.reset_send_failed',
            'auth.password.changed', 'auth.session.signed_out', 'auth.2fa.enabled', 'auth.2fa.disabled', 'auth.2fa.recovery_regenerated', 'auth.2fa.moved', 'auth.passkey.added', 'auth.passkey.renamed', 'auth.passkey.removed', 'auth.social.linked', 'auth.social.unlinked', 'auth.social.facebook_deletion',
            'identity.email.changed', 'identity.email.change_locked', 'identity.email.code_throttled', 'identity.email.code_send_failed',
            'identity.email.notice_failed', 'signup.code.send_failed',
        ],
        'members' => [
            'rbac.role.assigned', 'rbac.role.revoked', 'rbac.role.created', 'rbac.role.updated', 'rbac.role.deleted', 'rbac.role.restored', 'rbac.role.purged',
            'rbac.invitation.sent', 'rbac.invitation.accepted', 'rbac.invitation.revoked', 'rbac.invitation.send_failed',
            'cms.category_scopes.changed', 'cms.category_scopes.cleared', 'cms.category_scopes.invited', 'identity.profile.updated',
        ],
        'content' => [
            'entries.status.changed', 'entries.change.applied', 'entries.change.discarded', 'entries.change.folded',
            'entries.revision.restored', 'entries.entry.purged', 'catalog.product.purged',
            'cms.entry.dates_changed', 'cms.entry.section_moved', 'catalog.product.dates_changed', 'catalog.product.status_changed',
            'cms.content_block.created', 'cms.content_block.updated', 'cms.content_block.body_saved',
            'cms.content_block.published', 'cms.content_block.unpublished', 'cms.content_block.duplicated',
            'cms.content_block.deleted', 'forms.lead.erased', 'forms.leads.exported', 'forms.leads.export_finished',
            'forms.lead.trashed', 'forms.lead.restored', 'forms.leads.trash_purged',
            'forms.leads.retention_changed', 'forms.leads.retention_purged', 'forms.leads.spam_purged',
            'forms.lead.file_downloaded', 'forms.lead_files.swept', 'forms.lead_files.reconciled',
            'media.file.replaced',
        ],
        'menus' => [
            'cms.menu.saved', 'cms.menu.assigned', 'cms.menu.followed', 'cms.menu.deleted', 'cms.menu_item.saved', 'cms.menu_item.moved',
            'cms.menu_item.deleted', 'cms.menu_item.restored', 'cms.taxonomy.created', 'cms.taxonomy.updated', 'cms.taxonomy.moved',
            'cms.taxonomy.deleted', 'cms.legal_documents.section_opened',
        ],
        'domains' => [
            'tenancy.domain.attached', 'tenancy.domain.verified', 'tenancy.domain.primary_changed',
            'tenancy.domain.spelling_changed', 'tenancy.domain.https_requested', 'tenancy.domain.taken_over',
            'tenancy.domain.removed', 'tenancy.domain.failing', 'tenancy.domain.expiring', 'tenancy.domain.recovered',
            'tenancy.domain.lost', 'tenancy.domain.wait_expired', 'tenancy.domain.notice_failed', 'tenancy.domain.help_requested',
            'tenancy.domain.pointing_changed',
        ],
        'plans' => [
            'tenancy.customer.plan_changed', 'provisioning.customer.plan_changed',
            'tenancy.plan.created', 'provisioning.plan.created', 'tenancy.plan.updated', 'provisioning.plan.updated',
            'tenancy.plan.duplicated', 'tenancy.plan.reordered',
            'tenancy.plan.features_changed', 'provisioning.plan.features_changed',
            'tenancy.plan.upgrade_invitation_changed', 'provisioning.plan.upgrade_invitation_changed',
            'tenancy.site.feature_overridden', 'provisioning.site.feature_overridden',
            'tenancy.site.feature_override_cleared', 'provisioning.site.feature_override_cleared',
            'provisioning.site.locale_changed', 'provisioning.site.ai_unpaused', 'billing.site.paused_idle', 'billing.site.paused_unpaid', 'billing.site.resumed', 'billing.site.reopened_paid',
        ],
        'new_site' => ['provisioning.site.provisioned', 'provisioning.site.limit_overridden', 'provisioning.site.owner_invite_failed'],
        'support' => ['support.session.issued', 'support.session.entered', 'support.session.ended', 'support.session.notice_failed'],
        'settings' => ['settings.support_access.changed', 'settings.locales.changed', 'settings.locales.default_changed', 'settings.maintenance.on', 'settings.maintenance.off', 'settings.embed_code.on', 'settings.embed_code.off', 'settings.embed_code.changed', 'settings.admin_ip.on', 'settings.admin_ip.off', 'settings.admin_ip.changed', 'settings.integrations.changed', 'settings.integrations.help_requested', 'platform.security.turnstile_login', 'platform.oauth_social.status', 'platform.oauth_social.keys', 'platform.oauth_social.switch', 'platform.oauth_social.disconnected', 'audit.month_deleted', 'audit.months_pruned', 'audit.exported', 'audit.export_finished',
            'cms.redirect.external_added', 'cms.redirect.external_changed', 'cms.redirect.external_trashed', 'cms.redirect.external_restored', 'cms.redirect.external_purged'],
    ];

    /** @var array<string, string>|null code => group key */
    private ?array $groupOf = null;

    public function label(string $code): string
    {
        return $this->groupOf($code) === null ? __('admin.audit.act_other') : __('admin.audit.act.'.$code);
    }

    public function groupOf(string $code): ?string
    {
        if ($this->groupOf === null) {
            $this->groupOf = [];
            foreach (self::GROUPS as $group => $codes) {
                foreach ($codes as $one) {
                    $this->groupOf[$one] = $group;
                }
            }
        }

        return $this->groupOf[$code] ?? null;
    }

    public function groupLabel(string $group): string
    {
        return __('admin.audit.group.'.$group);
    }

    /**
     * @param  list<string>  $groups
     * @return list<string>
     */
    public function codesIn(array $groups): array
    {
        $codes = [];
        foreach ($groups as $group) {
            array_push($codes, ...(self::GROUPS[$group] ?? []));
        }

        return array_values(array_unique($codes));
    }

    /**
     * The codes whose sentence, in the current language, contains $folded (a needle already folded
     * by VietnameseFold::text): typing "trình đơn" finds the menu rows although their codes say "cms.menu".
     *
     * @return list<string>
     */
    public function codesMatching(string $folded): array
    {
        if ($folded === '') {
            return [];
        }

        $codes = [];
        foreach (self::GROUPS as $group) {
            foreach ($group as $code) {
                if (str_contains(VietnameseFold::text($this->label($code)), $folded)) {
                    $codes[] = $code;
                }
            }
        }

        return $codes;
    }
}
