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
            'auth.password.changed', 'auth.session.signed_out', 'auth.2fa.enabled', 'auth.2fa.disabled', 'auth.2fa.recovery_regenerated', 'auth.2fa.moved', 'auth.2fa.locked', 'auth.screen_lock.throttled', 'auth.passkey.added', 'auth.passkey.renamed', 'auth.passkey.removed', 'auth.social.linked', 'auth.social.notice_failed', 'auth.social.unlinked', 'auth.social.facebook_deletion',
            'identity.email.changed', 'identity.email.change_locked', 'identity.email.code_throttled', 'identity.email.code_send_failed', 'identity.email.verify_send_failed',
            'identity.email.notice_failed', 'identity.email.reversed', 'identity.email.given_back', 'signup.code.send_failed', 'signup.account.returned',
        ],
        'members' => [
            'rbac.role.assigned', 'rbac.role.revoked', 'rbac.role.created', 'rbac.role.updated', 'rbac.role.deleted', 'rbac.role.restored', 'rbac.role.purged',
            'rbac.invitation.sent', 'rbac.invitation.accepted', 'rbac.invitation.revoked', 'rbac.invitation.send_failed',
            'cms.category_scopes.changed', 'cms.category_scopes.cleared', 'cms.category_scopes.invited', 'identity.profile.updated',
            'rbac.owner.recovered',
        ],
        'platform_staff' => [
            'platform.staff.invited', 'platform.staff.invitation_resent', 'platform.staff.invitation_revoked', 'platform.staff.invitation_send_failed',
            'platform.staff.joined', 'platform.staff.role_changed', 'platform.staff.removed',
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
            'forms.lead.file_downloaded', 'forms.lead.file_deleted', 'forms.lead_files.swept', 'forms.lead_files.reconciled',
            'media.file.replaced', 'import.run.finished',
            'forms.form.saved', 'forms.form.status', 'forms.form.deleted', 'forms.form.delete_failed',
            'cms.page.moved', 'content_pack.applied', 'content_pack.media_applied',
        ],
        'menus' => [
            'cms.menu.saved', 'cms.menu.assigned', 'cms.menu.followed', 'cms.menu.deleted', 'cms.menu_item.saved', 'cms.menu_item.moved',
            'cms.menu_item.deleted', 'cms.menu_item.restored', 'cms.taxonomy.created', 'cms.taxonomy.updated', 'cms.taxonomy.moved',
            'cms.taxonomy.deleted', 'cms.legal_documents.section_opened', 'cms.document_library.section_opened',
            'cms.menu.duplicated', 'cms.menu.draft_saved', 'cms.menu.auto_add', 'cms.menu_item.duplicated', 'cms.menu_item.auto_added', 'cms.tag.created',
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
            'billing.site.suspended', 'billing.site.unsuspended',
            'billing.ai_topup.taken', 'billing.ai_topup.closed',
        ],
        'new_site' => ['provisioning.site.provisioned', 'provisioning.site.limit_overridden', 'provisioning.site.look_copied', 'provisioning.site.owner_invite_failed'],
        'support' => ['support.session.issued', 'support.session.entered', 'support.session.ended', 'support.session.notice_failed'],
        'settings' => ['settings.support_access.changed', 'settings.passkey_first.changed', 'settings.require_authenticator.changed', 'settings.idle_lock.changed', 'settings.locales.changed', 'settings.locales.default_changed', 'settings.maintenance.on', 'settings.maintenance.off', 'settings.maintenance.addresses_changed', 'settings.embed_code.on', 'settings.embed_code.off', 'settings.embed_code.changed', 'settings.admin_ip.on', 'settings.admin_ip.off', 'settings.admin_ip.changed', 'settings.integrations.changed', 'settings.integrations.help_requested', 'settings.integrations.webhook_key_shown', 'settings.integrations.webhook_key_copied', 'settings.integrations.webhook_key_renewed', 'settings.plan.upgrade_requested', 'settings.new_website.asked', 'settings.new_website.services_asked', 'settings.ai_topup.requested', 'settings.consent_policy_page.changed', 'settings.terms_page.changed', 'settings.notice_bar.changed', 'settings.layout_blocks.changed', 'settings.places.changed', 'settings.chrome.changed', 'settings.contact.changed', 'settings.website_refreshed', 'settings.ai_voice.changed', 'settings.ai_voice.deleted', 'settings.ai_voice.learning_started', 'settings.ai_voice.learned', 'settings.ai_voice.learning_stopped', 'settings.ai_voice.learning_failed', 'platform.brand.info_changed', 'platform.brand.look_changed', 'platform.security.turnstile_login', 'platform.security.passkey_first', 'platform.security.sign_in_rules', 'platform.oauth_social.status', 'platform.oauth_social.keys', 'platform.oauth_social.switch', 'platform.oauth_social.disconnected', 'platform.ai_provider.updated', 'platform.ai_provider.status', 'platform.ai_provider.key', 'platform.ai_price.added', 'audit.month_deleted', 'audit.months_pruned', 'audit.exported', 'audit.export_finished', 'activity.exported', 'activity.export_finished',
            'cms.redirect.external_added', 'cms.redirect.external_changed', 'cms.redirect.external_trashed', 'cms.redirect.external_restored', 'cms.redirect.external_purged',
            'settings.content_export.created', 'settings.content_export.finished', 'settings.content_export.failed', 'settings.content_export.downloaded',
            'mcp.connection.allowed', 'mcp.connection.scopes_changed', 'mcp.connection.token_reused', 'mcp.connection.stopped',
            'platform.ai.log_exported', 'platform.ai.log_export_finished', 'platform.ai.unpaused'],
    ];

    /**
     * What a website sees of its own log («Nhật ký hoạt động»): every code shown there, with the
     * details (`meta` keys) that may be read or searched beside it. An allow-list both ways: a code
     * that is not here is never shown to a website, and a detail that is not named is taken off the
     * row before anything reads it. Left out on purpose: the website address a passkey was made for
     * (it may be another website's), raw reasons that are codes rather than words, and the email of the
     * member a support session was opened for, and how many applications stopped with a removed passkey
     * (they may be connected to other websites).
     *
     * @var array<string, list<string>>
     */
    public const array SITE_VISIBLE = [
        'auth.login.succeeded' => ['factor', 'provider'],
        'auth.password.reset' => [],
        'auth.password.changed' => [],
        'auth.session.signed_out' => [],
        'auth.2fa.enabled' => [],
        'auth.2fa.disabled' => [],
        'auth.2fa.recovery_regenerated' => [],
        'auth.2fa.moved' => ['factor'],
        'auth.passkey.added' => ['context'],
        'auth.passkey.renamed' => [],
        'auth.passkey.removed' => [],
        'auth.social.linked' => ['provider'],
        'auth.social.unlinked' => ['provider'],
        'identity.email.changed' => [],
        'rbac.role.assigned' => ['role'],
        'rbac.role.revoked' => ['role'],
        'rbac.role.created' => ['name'],
        'rbac.role.updated' => ['name'],
        'rbac.role.deleted' => ['name'],
        'rbac.role.restored' => ['name'],
        'rbac.role.purged' => ['name'],
        'rbac.owner.recovered' => ['role'],
        'rbac.invitation.sent' => [],
        'rbac.invitation.accepted' => [],
        'rbac.invitation.revoked' => [],
        'cms.category_scopes.changed' => [],
        'cms.category_scopes.cleared' => [],
        'cms.category_scopes.invited' => [],
        'identity.profile.updated' => [],
        'entries.status.changed' => [],
        'entries.change.applied' => [],
        'entries.change.discarded' => [],
        'entries.change.folded' => [],
        'entries.revision.restored' => [],
        'entries.entry.purged' => [],
        'catalog.product.purged' => [],
        'cms.entry.dates_changed' => [],
        'cms.entry.section_moved' => [],
        'catalog.product.dates_changed' => [],
        'catalog.product.status_changed' => [],
        'cms.content_block.created' => ['name'],
        'cms.content_block.updated' => ['name'],
        'cms.content_block.body_saved' => [],
        'cms.content_block.published' => [],
        'cms.content_block.unpublished' => [],
        'cms.content_block.duplicated' => [],
        'cms.content_block.deleted' => ['name'],
        'forms.lead.erased' => [],
        'forms.leads.exported' => [],
        'forms.leads.export_finished' => ['rows', 'complete'],
        'settings.content_export.created' => [],
        'settings.content_export.finished' => [],
        'settings.content_export.failed' => [],
        'settings.content_export.downloaded' => [],
        'forms.lead.trashed' => [],
        'forms.lead.restored' => [],
        'forms.leads.trash_purged' => [],
        'forms.leads.retention_changed' => [],
        'forms.leads.retention_purged' => [],
        'forms.leads.spam_purged' => [],
        'forms.lead.file_downloaded' => [],
        'forms.lead.file_deleted' => [],
        'forms.form.saved' => [],
        'forms.form.status' => [],
        'forms.form.deleted' => [],
        'forms.form.delete_failed' => [],
        'cms.page.moved' => [],
        'content_pack.applied' => [],
        'content_pack.media_applied' => [],
        'media.file.replaced' => ['name'],
        'import.run.finished' => [],
        'cms.menu.saved' => ['name'],
        'cms.menu.assigned' => [],
        'cms.menu.followed' => [],
        'cms.menu.deleted' => ['name'],
        'cms.menu.duplicated' => [],
        'cms.menu.draft_saved' => [],
        'cms.menu.auto_add' => [],
        'cms.menu_item.saved' => [],
        'cms.menu_item.moved' => [],
        'cms.menu_item.deleted' => [],
        'cms.menu_item.restored' => [],
        'cms.menu_item.duplicated' => [],
        'cms.menu_item.auto_added' => [],
        'cms.tag.created' => [],
        'cms.taxonomy.created' => [],
        'cms.taxonomy.updated' => [],
        'cms.taxonomy.moved' => [],
        'cms.taxonomy.deleted' => [],
        'cms.legal_documents.section_opened' => [],
        'cms.document_library.section_opened' => [],
        'tenancy.domain.attached' => ['hostnames'],
        'tenancy.domain.verified' => ['hostname'],
        'tenancy.domain.primary_changed' => ['hostname'],
        'tenancy.domain.spelling_changed' => ['runs'],
        'tenancy.domain.https_requested' => ['hostnames'],
        'tenancy.domain.taken_over' => ['hostname'],
        'tenancy.domain.removed' => ['hostnames'],
        'tenancy.domain.failing' => ['hostname'],
        'tenancy.domain.expiring' => ['hostname'],
        'tenancy.domain.recovered' => ['hostname'],
        'tenancy.domain.lost' => ['hostname'],
        'tenancy.domain.wait_expired' => ['hostname'],
        'tenancy.domain.help_requested' => ['hostname'],
        'tenancy.domain.pointing_changed' => ['hostname'],
        'provisioning.site.provisioned' => ['hostname'],
        'support.session.issued' => ['reason', 'minutes'],
        'support.session.entered' => ['reason', 'minutes'],
        'support.session.ended' => ['why'],
        'settings.support_access.changed' => [],
        'settings.passkey_first.changed' => [],
        'settings.require_authenticator.changed' => [],
        'settings.idle_lock.changed' => [],
        'settings.locales.changed' => [],
        'settings.locales.default_changed' => [],
        'settings.maintenance.on' => [],
        'settings.maintenance.off' => [],
        'settings.maintenance.addresses_changed' => [],
        'settings.embed_code.on' => [],
        'settings.embed_code.off' => [],
        'settings.embed_code.changed' => [],
        'settings.admin_ip.on' => [],
        'settings.admin_ip.off' => [],
        'settings.admin_ip.changed' => [],
        'settings.integrations.changed' => [],
        'settings.integrations.help_requested' => [],
        'settings.integrations.webhook_key_shown' => [],
        'settings.integrations.webhook_key_copied' => [],
        'settings.integrations.webhook_key_renewed' => [],
        'settings.plan.upgrade_requested' => ['feature'],
        'settings.new_website.asked' => [],
        'settings.new_website.services_asked' => ['services'],
        'settings.ai_topup.requested' => [],
        'settings.consent_policy_page.changed' => [],
        'settings.terms_page.changed' => [],
        'settings.notice_bar.changed' => [],
        'settings.layout_blocks.changed' => [],
        'settings.chrome.changed' => [],
        'settings.contact.changed' => [],
        'settings.places.changed' => [],
        'settings.website_refreshed' => [],
        'settings.ai_voice.changed' => [],
        'settings.ai_voice.deleted' => [],
        'settings.ai_voice.learning_started' => [],
        'settings.ai_voice.learned' => [],
        'settings.ai_voice.learning_stopped' => [],
        'settings.ai_voice.learning_failed' => [],
        'activity.exported' => [],
        'activity.export_finished' => ['rows', 'complete'],
        'cms.redirect.external_added' => ['name', 'was'],
        'cms.redirect.external_changed' => ['name', 'was'],
        'cms.redirect.external_trashed' => ['name', 'was'],
        'cms.redirect.external_restored' => ['name', 'was'],
        'cms.redirect.external_purged' => ['name', 'was'],
        'mcp.connection.allowed' => [],
        'mcp.connection.scopes_changed' => [],
        'mcp.connection.token_reused' => [],
        'mcp.connection.stopped' => [],
    ];

    /**
     * The catalogued codes a website never sees, beside the whole group of PLANS (prices, plan notes
     * and the platform's own decisions): what happened inside the platform (mail not sent, limits hit,
     * clean-ups, the platform's own settings) and refused sign-ins, whose only name is whatever
     * a stranger typed into the box. Every catalogued code is in exactly one of the two lists.
     *
     * @var list<string>
     */
    public const array SITE_HIDDEN = [
        'auth.login.failed',
        'auth.login.throttled',
        'auth.login.captcha_failed',
        'auth.login.platform_denied',
        'auth.2fa.locked',
        'auth.screen_lock.throttled',
        'auth.otp.locked',
        'auth.otp.send_failed',
        'auth.otp.throttled',
        'auth.password.forgot_throttled',
        'auth.password.reset_send_failed',
        'auth.social.facebook_deletion',
        // who works for the platform: never a website's business
        'platform.staff.invited',
        'platform.staff.invitation_resent',
        'platform.staff.invitation_revoked',
        'platform.staff.invitation_send_failed',
        'platform.staff.joined',
        'platform.staff.role_changed',
        'platform.staff.removed',
        'auth.social.notice_failed',
        'identity.email.change_locked',
        'identity.email.code_throttled',
        'identity.email.code_send_failed',
        'identity.email.verify_send_failed',
        'identity.email.notice_failed',
        'identity.email.reversed',
        'identity.email.given_back',
        'signup.code.send_failed',
        'signup.account.returned',
        'rbac.invitation.send_failed',
        'forms.lead_files.swept',
        'forms.lead_files.reconciled',
        'tenancy.domain.notice_failed',
        'provisioning.site.limit_overridden',
        'provisioning.site.look_copied',
        'provisioning.site.owner_invite_failed',
        'support.session.notice_failed',
        'platform.brand.info_changed',
        'platform.brand.look_changed',
        'platform.security.turnstile_login',
        'platform.security.passkey_first',
        'platform.security.sign_in_rules',
        'platform.oauth_social.status',
        'platform.oauth_social.keys',
        'platform.oauth_social.switch',
        'platform.oauth_social.disconnected',
        'platform.ai_provider.updated',
        'platform.ai_provider.status',
        'platform.ai_provider.key',
        'platform.ai_price.added',
        'audit.month_deleted',
        'audit.months_pruned',
        'audit.exported',
        'audit.export_finished',
        'platform.ai.log_exported',
        'platform.ai.log_export_finished', 'platform.ai.unpaused',
    ];

    /**
     * Codes the product writes that have no sentence yet, so the console reads them «Thao tác khác», and
     * that no website sees: the platform's own catalogue, prices, payments and invoices, its
     * one-off fills, and notices that could not be sent. A code leaves this list for GROUPS and one of the
     * two lists above when it gets its sentence.
     *
     * @var list<string>
     */
    public const array SITE_HIDDEN_UNNAMED = [
        'tenancy.plan.discarded', 'platform.ai.writing_guide.set', 'platform.ai.writing_guide.cleared', 'platform.picture_sources.keys_set', 'platform.picture_sources.turned_on', 'platform.picture_sources.turned_off', 'content.entry_authors_filled', 'rbac.owner.recovered_notice_failed',
        'auth.2fa.disabled_notice_failed', 'auth.2fa.enabled_notice_failed', 'auth.2fa.moved_notice_failed', 'auth.2fa.passkey_added_notice_failed', 'auth.2fa.passkey_removed_notice_failed', 'auth.2fa.passkey_alone_notice_failed',
        'billing.account.created', 'billing.account.updated', 'billing.ai_costing.set', 'billing.attention_item.resolved', 'billing.catalog_defaults.filled', 'billing.cost.recorded',
        'billing.checkout.attention_resolved', 'billing.checkout.cancelled', 'billing.checkout.expired', 'billing.checkout.opened', 'billing.checkout.paid', 'billing.checkout.replaced', 'billing.checkout.transfer_recorded', 'billing.checkout.withdrawn',
        'billing.discount.cancelled', 'billing.discount.scheduled',
        'billing.invoice.adjustment_requested', 'billing.invoice.buyer_corrected', 'billing.invoice.buyer_unreadable', 'billing.invoice.corrected', 'billing.invoice.failed', 'billing.invoice.issued', 'billing.invoice.lookup_filled', 'billing.invoice.replacement_requested', 'billing.invoice.requested', 'billing.invoice.retried', 'billing.invoice.withdrawn',
        'billing.item.created', 'billing.item.text_approved', 'billing.item.text_saved', 'billing.item.updated', 'billing.plan.composition_saved', 'billing.price.cancelled', 'billing.price.scheduled', 'billing.price_tiers.filled', 'billing.site.back_to_customer_plan', 'billing.site.values_kept',
        'billing.promotion.account_removed', 'billing.promotion.accounts_added', 'billing.promotion.approved', 'billing.promotion.created', 'billing.promotion.recounted', 'billing.promotion.rejected', 'billing.promotion.stopped', 'billing.promotion.submitted', 'billing.promotion.taken_back', 'billing.promotion.updated',
        'billing.seller.set', 'billing.subscription.cancel_at_period_end', 'billing.subscription.changed', 'billing.subscription.changed_now', 'billing.subscription.end_promised', 'billing.subscription.end_withdrawn', 'billing.subscription.ended', 'billing.subscription.expired', 'billing.subscription.expired_unpaid', 'billing.subscription.next_set', 'billing.subscription.past_due', 'billing.subscription.renewal_paid', 'billing.subscription.renewed', 'billing.transfer_account.set',
    ];

    /**
     * Visible codes written on this website because of what someone did on ANOTHER one, with the sentence
     * this website reads instead of the console's (`admin.activity.act.<code>`). The person, address, device and
     * support session on such a row belong to the other website: AuditLogFilter::rows() takes them
     * off before anything can read, filter or search them.
     *
     * @var list<string>
     */
    public const array SITE_DONE_ELSEWHERE = ['tenancy.domain.taken_over'];

    /** The group no website sees at all. */
    public const string PLANS = 'plans';

    /**
     * Visible codes about a person's own account rather than the website: shown only for someone who
     * has a role on the website. Anyone may sign in at a website's address, a member of
     * another customer's website included, and that person must not be named here.
     *
     * @var list<string>
     */
    public const array SITE_MEMBERS_ONLY = [
        'auth.login.succeeded', 'auth.password.reset', 'auth.password.changed', 'auth.session.signed_out',
        'auth.2fa.enabled', 'auth.2fa.disabled', 'auth.2fa.recovery_regenerated', 'auth.2fa.moved',
        'auth.passkey.added', 'auth.passkey.renamed', 'auth.passkey.removed', 'auth.social.linked', 'auth.social.unlinked',
        'identity.email.changed', 'identity.profile.updated',
    ];

    /** @var array<string, string>|null code => group key */
    private ?array $groupOf = null;

    /** The sentence of a code, as the console reads it or ($onSite) as a website does in its own log. */
    public function label(string $code, bool $onSite = false): string
    {
        if ($onSite && in_array($code, self::SITE_DONE_ELSEWHERE, true)) {
            return __('admin.activity.act.'.$code);
        }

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

    /**
     * The groups a website can filter by: those with at least one code it sees.
     *
     * @return list<string>
     */
    public static function siteGroups(): array
    {
        return array_keys(array_filter(self::GROUPS, fn (array $codes): bool => array_intersect($codes, array_keys(self::SITE_VISIBLE)) !== []));
    }

    /**
     * The codes whose rows show a website the detail $key.
     *
     * @return list<string>
     */
    public static function siteCodesShowing(string $key): array
    {
        return array_keys(array_filter(self::SITE_VISIBLE, fn (array $keys): bool => in_array($key, $keys, true)));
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
    public function codesMatching(string $folded, bool $onSite = false): array
    {
        if ($folded === '') {
            return [];
        }

        $codes = [];
        foreach (self::GROUPS as $group) {
            foreach ($group as $code) {
                if (str_contains(VietnameseFold::text($this->label($code, $onSite)), $folded)) {
                    $codes[] = $code;
                }
            }
        }

        return $codes;
    }
}
