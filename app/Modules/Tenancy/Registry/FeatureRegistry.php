<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Registry;

use Throwable;

/**
 * The code-defined catalog of plan features (design.md §15.2), the peer of ModuleCatalog for the
 * finer-grained grants a plan carries. A feature is a capability or a limit; feature_key is the
 * stable handle plan_features/site_features store, and `default` is what a site with no plan and
 * no override gets: the level a customer with no plan is given. A switch a plan sells defaults off
 * (fail-closed); one every website has always had defaults on (`permalinks.custom`, `seo.indexable`); a
 * limit defaults to 1 website, 500 MB, 1 language, 1 domain, 10 people per website, or to the widest limit
 * where websites have never had a cap (the trial's limits).
 *
 * Adding a capability = adding a row here; no schema change. Nothing enforces a feature until the
 * code that owns it reads Entitlement::featureValue() — this registry only says a feature EXISTS
 * and what it means, so unknown keys can be rejected at write time and defaults resolved at read.
 */
final class FeatureRegistry
{
    /** The widest limit a feature takes: 9 digits, as a plan takes it. */
    public const int LIMIT_MAX = 999_999_999;

    /** The plan switch under which a plan's AI quotas add per website instead of once per customer. */
    public const string AI_PER_WEBSITE = 'ai.quota_per_website';

    /**
     * `scope` says whose the feature is: `site` — one website holds it, so a single website can be
     * given its own value; `tenant` — it belongs to the customer across all their websites, so only
     * the plan sets it. `plans` false marks a feature no plan carries: it keeps its default (a switch
     * off, a limit at its default) until a super_admin sets it for one website (SiteFeatures), and a
     * plan grant for it is never stored or read. `pooled` marks a limit of the whole customer that its
     * websites add up (Entitlement reads one sum over the customer's websites, never one plan) and names
     * the plan switch that says a plan adds its value per website rather than once. `internal` marks a
     * value of a plan that only the sales catalog writes (Billing, through SetPlanFeatures with
     * `internal`): no screen, preview or report lists it (listed(), onPlans()), a hand-written plan table
     * keeps what is stored for it, and no website holds its own. `restricts` marks a switch whose «on» is
     * the restriction (the trial's read-only mode and footer line): turning it on is what takes from the
     * customer, turning it off gives back, so every comparison of more or less reads it the other way
     * (PlanComposition::lost(), the plan-change preview, restricts()). `bought` marks a website's value that
     * holds only what the customer pays for (`*.extra`): the platform writes it from the paid plan
     * (SyncSiteFeatures, through OverrideSiteFeature::platformWrite), a person or an operator command never
     * does (OverrideSiteFeature refuses them, bought_only), and what staff give for free is a key of its own
     * (`*.gift`) that adds to it. Every bought key is born with its gift key and names it (`gift`); a gift
     * key is set by staff alone, never by a plan or the sales catalog (SaveItem refuses it, gift_key;
     * SiteComposition leaves it).
     *
     * @return array<string, array{name: string, kind: 'boolean'|'limit', default: bool|int, scope: 'site'|'tenant', plans?: false, pooled?: string, internal?: true, restricts?: true, bought?: true, gift?: string}>
     */
    public static function all(): array
    {
        return [
            // Whether a site may run the multi-stage editorial workflow (vs the simple gate).
            'workflow.editorial' => ['name' => 'Quy trình biên tập đa cấp', 'kind' => 'boolean', 'default' => false, 'scope' => 'site'],
            // Max websites a tenant may have (soft-deleted ones excluded); 0 = no new website.
            // Checked by ProvisionSite when a website is created, so one already above the limit stays.
            'sites.max' => ['name' => 'Số site tối đa', 'kind' => 'limit', 'default' => 1, 'scope' => 'tenant'],
            // Media storage ceiling in megabytes.
            'media.storage_mb' => ['name' => 'Dung lượng media (MB)', 'kind' => 'limit', 'default' => 500, 'scope' => 'site'],
            // Content languages a site may have enabled, its default included — 2 = Vietnamese plus
            // one foreign language. Checked only when a language is switched on, so a site already
            // above its plan keeps what it has.
            'locales.max' => ['name' => 'Số ngôn ngữ tối đa', 'kind' => 'limit', 'default' => 1, 'scope' => 'site'],
            // Languages bought for one website on top of what locales.max gives it (an add-on sold per
            // website). Added to locales.max, never replacing it, so the website keeps them whatever plan
            // its customer moves to (Entitlement::localeLimit). Only what the customer pays for (`bought`):
            // written by the platform alone (SyncSiteFeatures); no plan grants it, no person sets it.
            'locales.extra' => ['name' => 'Ngôn ngữ mua thêm', 'kind' => 'limit', 'default' => 0, 'scope' => 'site', 'plans' => false, 'bought' => true, 'gift' => 'locales.gift'],
            // Languages staff give one website for free, on top of locales.max and of the ones bought: the
            // three add up (Entitlement::localeLimitOf), so a gift stays when the paid plan stops and never
            // lowers what the customer pays. Set by a super_admin only; no plan grants it.
            'locales.gift' => ['name' => 'Ngôn ngữ tặng thêm', 'kind' => 'limit', 'default' => 0, 'scope' => 'site', 'plans' => false],
            // Customer-owned domains a site may attach. A root domain and its `www` count as one.
            'custom_domains.max' => ['name' => 'Số tên miền riêng tối đa', 'kind' => 'limit', 'default' => 1, 'scope' => 'site'],
            // Whether the site may create its own roles (fork a system role or start blank). The
            // six system roles stay available and locked either way.
            'rbac.custom_roles' => ['name' => 'Nhóm quyền tùy chỉnh', 'kind' => 'boolean', 'default' => false, 'scope' => 'site'],
            // Whether the site's managers may limit a member to some categories. Gates only CHANGING
            // the limits: limits already set keep applying when the feature is off (fail-closed).
            'rbac.category_scopes' => ['name' => 'Giới hạn chuyên mục theo thành viên', 'kind' => 'boolean', 'default' => false, 'scope' => 'site'],
            // People a website may hold: its members (anyone with a role there) plus the invitations
            // still waiting for an answer (SiteHeadcount). Checked when someone is invited and when an
            // invitation is accepted, so a website already above its limit keeps everyone it has.
            'users.max' => ['name' => 'Số người dùng tối đa / website', 'kind' => 'limit', 'default' => 10, 'scope' => 'site'],
            // Mails a website may send in one of its days through the platform's shared outbox before
            // its managers are told to connect their own (at 80% and 100%). Mails of the ordinary kinds
            // (invitations, domain notices) are held back to the next day only past ten times this
            // (config mail.quota.abuse_multiplier); security mails and contact-form notices are never
            // held, and mail through the website's own outbox is counted, never limited (MailQuotaGate).
            // An invitation always leaves through the shared outbox: for it, a value under the default
            // here counts as the default.
            'mail.platform_daily' => ['name' => 'Số thư qua hộp thư chung mỗi ngày', 'kind' => 'limit', 'default' => 30, 'scope' => 'site'],
            // AI words per calendar month (Asia/Ho_Chi_Minh), one pool shared by all the customer's
            // websites (ai_usage_monthly). A plan's value is what one purchased plan brings (owner
            // 07/12/2026: «quota per purchased plan»), so the customer's pool adds up its active websites
            // (Entitlement: a plan with AI_PER_WEBSITE on adds per website, any other plan once) — no
            // website override. «Dịch sang N ngôn ngữ» counts the source words it sends
            // (Admin\Support\Ai\AiWordQuota) and refuses a translation that would take the pool past
            // it, charging nothing. The default is config bs-ai.words_monthly (20,000).
            'ai.words_monthly' => ['name' => 'Số từ AI mỗi tháng', 'kind' => 'limit', 'default' => self::aiWordsDefault(), 'scope' => 'tenant', 'pooled' => self::AI_PER_WEBSITE],
            // Whether a plan's AI quotas count once per active website on it (on) or once per customer
            // however many websites carry it (off: a plan from before the sales catalog, the trial).
            // Written by the catalog when it builds a plan (Billing PlanComposition: on, but off for the
            // free trial); never a website's own value; off by default, the behaviour before the pool.
            self::AI_PER_WEBSITE => ['name' => 'Hạn mức AI tính theo từng website', 'kind' => 'boolean', 'default' => false, 'scope' => 'tenant', 'internal' => true],
            // AI words of the first translation of the website into a language bought for it (feature.lang
            // grants 50 000 a language: the owner's decision of 11/12/2026, canvas ai-quota.js:219). Declared
            // only: no code reads it yet, and a first translation still draws on ai.words_monthly
            // (AiWordQuota) until the one-time allowance is built. Bought for one website, so no plan
            // carries it (PlanComposition leaves it out, as it turns locales.extra into locales.max).
            'ai.translation_first_words' => ['name' => 'Số chữ AI dịch lần đầu', 'kind' => 'limit', 'default' => 0, 'scope' => 'site', 'plans' => false],
            // Whether the website may have posts written by AI from a brief (Admin\Support\Ai\AiPostDrafts): asked
            // when a draft is started, continued and before each of its steps. Off, a draft already written stays
            // readable to the person it belongs to until it is cleared. The words it writes draw on ai.words_monthly.
            'ai.write_post' => ['name' => 'Trợ lý viết bài', 'kind' => 'boolean', 'default' => false, 'scope' => 'site'],
            // Whether the website's «Chuyển hướng» may send a visitor to another website (an https
            // address). Off: the screen does not offer it and the storefront ignores such rows.
            'redirects.external' => ['name' => 'Chuyển hướng sang website khác', 'kind' => 'boolean', 'default' => false, 'scope' => 'site', 'plans' => false],
            // Whether the website may choose how its pages, posts and products get their addresses
            // («Đường dẫn»). Gates only CHANGING the format: what a website stored keeps serving off.
            'permalinks.custom' => ['name' => 'Tự chọn kiểu đường dẫn', 'kind' => 'boolean', 'default' => true, 'scope' => 'site'],
            // Whether the website's tracking may also run from the server: a server copy of page views
            // and clicks, the tools' health and test events, the CRM webhook and offline conversions. A
            // form's lead is sent from the server either way (the page after a form post prints no tags).
            // Off by default; a plan or a super_admin turns it on, so it can be free or sold on top.
            'tracking.server_side' => ['name' => 'Theo dõi gửi từ máy chủ', 'kind' => 'boolean', 'default' => false, 'scope' => 'site'],
            // AI image generations per calendar month, pooled over the customer's websites as the AI words
            // are. Nothing generates or charges an image yet, so 0 by default takes nothing from anyone; a
            // plan built from the sales catalog carries its included images (PlanComposition).
            'ai.images_monthly' => ['name' => 'Số ảnh AI mỗi tháng', 'kind' => 'limit', 'default' => 0, 'scope' => 'tenant', 'pooled' => self::AI_PER_WEBSITE],
            // The features below are sold through the sales catalog (billing-catalog.json) and, all but
            // forms.attachments, the sections.* keys, module.catalog and site.pages_max, declared only: no
            // code reads them yet. Customers from before
            // them keep what they used freely (billing:keep-existing-features writes it for their plans
            // and for websites with no plan) before any code starts checking one.
            // Pages of its own a website may have (the one-page site: 1; the multi-page site: 30): PageCap says
            // which count and refuses a new one over it, while config('tenancy.writes_by_plan') is on (off as shipped).
            'site.pages_max' => ['name' => 'Số trang riêng tối đa', 'kind' => 'limit', 'default' => 1, 'scope' => 'site'],
            // The content sections a website may write in (PlanWrites::SECTIONS says which section each decides): while
            // config('tenancy.writes_by_plan') is on, a website without one keeps and reads its posts, takes
            // them offline and deletes them, and adds, changes and publishes none (Cms SectionWrites). What the
            // website shows is not decided by them yet.
            // Turning one on may do more than that. A section Cms opens by itself with its feature (its listener on
            // SiteFeatureOverridden for a website's own value, its daily command for a plan's; «Văn bản» is one) is
            // created on a website that has the feature and not yet the section: an entry in the admin menu
            // and a public category. Turned off again, what was created stays.
            'sections.news' => ['name' => 'Mục Tin tức', 'kind' => 'boolean', 'default' => false, 'scope' => 'site'],
            'sections.services' => ['name' => 'Mục Dịch vụ', 'kind' => 'boolean', 'default' => false, 'scope' => 'site'],
            'sections.projects' => ['name' => 'Mục Dự án, công trình', 'kind' => 'boolean', 'default' => false, 'scope' => 'site'],
            'sections.jobs' => ['name' => 'Mục Tuyển dụng', 'kind' => 'boolean', 'default' => false, 'scope' => 'site'],
            'sections.documents' => ['name' => 'Mục Thư viện tài liệu', 'kind' => 'boolean', 'default' => false, 'scope' => 'site'],
            // The «Văn bản» section (Cms LegalDocumentSection): off, it is hidden from the admin menu and its
            // documents' facts take no new write, while every post and its facts stay stored. New, so no
            // customer used it before and billing:keep-existing-features keeps nothing for it.
            'sections.legal_documents' => ['name' => 'Mục Văn bản, quy định', 'kind' => 'boolean', 'default' => false, 'scope' => 'site'],
            // The products module and the contact forms with their inbox, as sold (the modules' own keys in
            // ModuleCatalog still decide what the admin shows). Products: while config('tenancy.writes_by_plan')
            // is on, a website without them keeps and reads what it has and adds or changes none (PlanWrites).
            'module.catalog' => ['name' => 'Sản phẩm', 'kind' => 'boolean', 'default' => false, 'scope' => 'site'],
            'module.contacts' => ['name' => 'Biểu mẫu và hộp thư khách', 'kind' => 'boolean', 'default' => false, 'scope' => 'site'],
            // The floating contact buttons and support bar.
            'contact.floating' => ['name' => 'Nút liên hệ nổi', 'kind' => 'boolean', 'default' => false, 'scope' => 'site'],
            // The tracking and marketing tool integrations («Tích hợp & theo dõi»).
            'tracking.integrations' => ['name' => 'Tích hợp và theo dõi', 'kind' => 'boolean', 'default' => false, 'scope' => 'site'],
            // Whether a form's file field may take drawings and pictures (the `cad` and `img` kinds). Off, no
            // new such field is added in «Biểu mẫu» (FormFieldTypes::addableFileKinds, read whatever the switch
            // says), and while config('forms.attachments_by_plan') is on, as shipped (FormFieldTypes::fileKinds;
            // off, every website's fields take them, as before the key), one is neither drawn nor collected on
            // the website; one already there is kept as it is. CVs are not
            // under it: the platform's own setting decides them. A website that used the kinds before the
            // key existed, or with no plan when the switch was turned on, keeps them as its own value
            // (billing:keep-existing-features --in-use); one on a plan has the plan's answer.
            'forms.attachments' => ['name' => 'Nhận yêu cầu báo giá kèm tệp', 'kind' => 'boolean', 'default' => false, 'scope' => 'site'],
            // What the free trial («Dùng thử») holds back (read by TrialRules: `seo.indexable`, the page and product
            // caps, the ad day; the form, footer and read-only keys have no reader yet). Only the trial grants them, so each default is what every other website has today — found by search engines, no
            // cap on pages, posts, products or form submissions, no platform ad, no trial notice, nothing
            // read-only — and a plan or website that holds none of them keeps that answer with nothing written.
            // Whether search engines may find the website. Off: every page says noindex and there is no
            // sitemap, with the website's own «Cho Google tìm thấy website» left as it is (SiteSeo).
            'seo.indexable' => ['name' => 'Cho công cụ tìm kiếm tìm thấy website', 'kind' => 'boolean', 'default' => true, 'scope' => 'site'],
            // Pages and posts a website may hold, its products, and the form submissions it takes in a month.
            'trial.entries_max' => ['name' => 'Số trang và bài viết tối đa', 'kind' => 'limit', 'default' => self::LIMIT_MAX, 'scope' => 'site'],
            'trial.products_max' => ['name' => 'Số sản phẩm tối đa', 'kind' => 'limit', 'default' => self::LIMIT_MAX, 'scope' => 'site'],
            'trial.form_submissions_monthly' => ['name' => 'Số lượt gửi biểu mẫu mỗi tháng', 'kind' => 'limit', 'default' => self::LIMIT_MAX, 'scope' => 'site'],
            // Days from the website's creation before the platform's ad block shows on it; the widest limit means
            // never, so a smaller value is less for the customer, as with every limit. Its reader (TrialRules::adsFrom)
            // takes LIMIT_MAX as «never», never adding it to created_at as days (999.999.999 days overflows a date).
            'trial.ads_after_days' => ['name' => 'Hiện quảng cáo nền tảng sau số ngày', 'kind' => 'limit', 'default' => self::LIMIT_MAX, 'scope' => 'site'],
            // The trial's line in the website's footer, and its advanced settings shown but not saved.
            // Both restrict when on (`restricts`): on is less for the customer, off is what every other website has.
            'trial.footer_notice' => ['name' => 'Dòng báo dùng thử ở chân trang', 'kind' => 'boolean', 'default' => false, 'scope' => 'site', 'restricts' => true],
            'trial.readonly' => ['name' => 'Phần nâng cao chỉ xem, không lưu', 'kind' => 'boolean', 'default' => false, 'scope' => 'site', 'restricts' => true],
        ];
    }

    /**
     * The features screens, previews and reports list: every one but the internal ones (see all()).
     *
     * @return array<string, array{name: string, kind: 'boolean'|'limit', default: bool|int, scope: 'site'|'tenant', plans?: false, pooled?: string, internal?: true, restricts?: true, bought?: true, gift?: string}>
     */
    public static function listed(): array
    {
        return array_filter(self::all(), static fn (array $feature): bool => ($feature['internal'] ?? false) !== true);
    }

    /**
     * The features a plan may carry that staff set: every listed one but those only a website's own
     * value sets (a super_admin's switch or limit for that one website). What the plan screens list,
     * edit and compare. An internal value a plan carries is not among them (see all()).
     *
     * @return array<string, array{name: string, kind: 'boolean'|'limit', default: bool|int, scope: 'site'|'tenant', plans?: false, pooled?: string, internal?: true, restricts?: true, bought?: true, gift?: string}>
     */
    public static function onPlans(): array
    {
        return array_filter(self::listed(), static fn (array $feature): bool => ($feature['plans'] ?? true) !== false);
    }

    /** Whether $key is a feature no plan carries: only a website's own value (set by a super_admin) changes it. */
    public static function siteOnly(string $key): bool
    {
        return self::has($key) && (self::all()[$key]['plans'] ?? true) === false;
    }

    /** Whether $key holds only what the customer pays for (see all(): `bought`): no person or operator command writes it. */
    public static function bought(string $key): bool
    {
        return (self::all()[$key]['bought'] ?? false) === true;
    }

    /**
     * The keys that hold only what the customer pays for (see all(): `bought`), in registry order.
     *
     * @return list<string>
     */
    public static function boughtKeys(): array
    {
        return array_keys(array_filter(self::all(), static fn (array $feature): bool => ($feature['bought'] ?? false) === true));
    }

    /** The key of what staff give for free beside the bought key $key (see all(): `gift`); null when $key is not bought. */
    public static function gift(string $key): ?string
    {
        return self::all()[$key]['gift'] ?? null;
    }

    /** Whether $key is a bought key's gift key (see all(): `gift`): staff set it by hand, no plan or sales item grants it. */
    public static function isGift(string $key): bool
    {
        foreach (self::all() as $feature) {
            if (($feature['gift'] ?? null) === $key) {
                return true;
            }
        }

        return false;
    }

    /** Whether $key is a plan value only the sales catalog writes and no screen lists (see all(): `internal`). */
    public static function internal(string $key): bool
    {
        return (self::all()[$key]['internal'] ?? false) === true;
    }

    /** Whether $key is a switch whose «on» takes from the customer (see all(): `restricts`), so off is the more generous value. */
    public static function restricts(string $key): bool
    {
        return (self::all()[$key]['restricts'] ?? false) === true;
    }

    /**
     * The plan switch of a limit the customer's websites add up (see all(): `pooled`), or null when $key
     * is not such a limit.
     */
    public static function pooled(string $key): ?string
    {
        return self::all()[$key]['pooled'] ?? null;
    }

    public static function has(string $key): bool
    {
        return array_key_exists($key, self::all());
    }

    /**
     * Why $value cannot be stored for $key, or null when it can: the feature must exist, a switch
     * takes true/false, a limit a whole number from 0 to LIMIT_MAX (9 digits).
     *
     * @return 'unknown_feature'|'wrong_kind'|null
     */
    public static function refusal(string $key, bool|int $value): ?string
    {
        $feature = self::all()[$key] ?? null;

        if ($feature === null) {
            return 'unknown_feature';
        }

        // a limit is a whole number of at most 9 digits, as a plan takes it: a wider one overflows what
        // it counts in (megabytes as bytes)
        $ofKind = $feature['kind'] === 'limit' ? is_int($value) && $value >= 0 && $value <= self::LIMIT_MAX : is_bool($value);

        return $ofKind ? null : 'wrong_kind';
    }

    /** The monthly AI words of a website with no plan value and no override (config bs-ai.words_monthly). */
    private static function aiWordsDefault(): int
    {
        try {
            $value = config('bs-ai.words_monthly');
        } catch (Throwable) {
            $value = null; // read with no application booted (a plain unit test): the built-in default
        }

        return is_numeric($value) && (int) $value >= 0 ? (int) $value : 20_000;
    }

    /**
     * A stored value (plan_features / site_features `value`, decoded) read as the kind $key declares: a
     * limit is a number or a numeric string, read as PHP reads it (through a double unless it is a whole
     * number), held within 0…LIMIT_MAX and cut to a whole number, anything else 0; a switch is its truth
     * value. An unknown key reads as a switch. Entitlement and the screens that show a stored value read
     * it through this, so the two never differ.
     */
    public static function read(mixed $value, string $key): bool|int
    {
        if ((self::all()[$key]['kind'] ?? 'boolean') === 'limit') {
            return is_numeric($value) ? (int) max(0, min(self::LIMIT_MAX, $value + 0)) : 0;
        }

        return (bool) $value;
    }

    /** The fail-closed default for a feature, or false for an unknown key. */
    public static function default(string $key): bool|int
    {
        return self::all()[$key]['default'] ?? false;
    }
}
