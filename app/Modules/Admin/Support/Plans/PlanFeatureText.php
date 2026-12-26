<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Plans;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Illuminate\Support\Number;

/**
 * How the plan screens (design 30) put a plan feature into words: its name, what it gives, the
 * unit of a limit, the short line of the plan list and the sentence of "Khách dùng gói này sẽ
 * thấy…". The words come from the language files, looked up by the feature; a feature added to
 * FeatureRegistry without words yet shows its registry name and its bare value.
 */
final class PlanFeatureText
{
    /** Feature key → the stem of its words in the language files. */
    private const array STEMS = [
        'workflow.editorial' => 'workflow',
        'sites.max' => 'sites',
        'media.storage_mb' => 'media',
        'locales.max' => 'locales',
        'locales.extra' => 'locales_extra',
        'locales.gift' => 'locales_gift',
        'custom_domains.max' => 'domains',
        'rbac.custom_roles' => 'roles',
        'rbac.category_scopes' => 'scopes',
        'users.max' => 'users',
        'mail.platform_daily' => 'mail',
        'permalinks.custom' => 'permalinks',
        'ai.write_post' => 'write_post',
        'ai.words_monthly' => 'ai_words',
        'ai.translation_first_words' => 'ai_first_words',
        'redirects.external' => 'redirects_external',
        'tracking.server_side' => 'tracking_server',
        'ai.images_monthly' => 'ai_images',
        'site.pages_max' => 'pages',
        'sections.news' => 'sec_news',
        'sections.services' => 'sec_services',
        'sections.projects' => 'sec_projects',
        'sections.jobs' => 'sec_jobs',
        'sections.documents' => 'sec_documents',
        'sections.legal_documents' => 'sec_legal',
        'module.catalog' => 'mod_catalog',
        'module.contacts' => 'mod_contacts',
        'contact.floating' => 'contact_floating',
        'tracking.integrations' => 'integrations',
        'forms.attachments' => 'attachments',
        'seo.indexable' => 'indexable',
        'trial.entries_max' => 'trial_entries',
        'trial.products_max' => 'trial_products',
        'trial.form_submissions_monthly' => 'trial_forms',
        'trial.ads_after_days' => 'trial_ads',
        'trial.footer_notice' => 'trial_footer',
        'trial.readonly' => 'trial_readonly',
    ];

    /**
     * Features the plan list's short line leaves out: the free trial's restrictions, which would read as a
     * perk on every plan card. They still show where the plan screens list every feature as a row.
     */
    private const array NOT_ON_SHORT_LINE = [
        'seo.indexable', 'trial.entries_max', 'trial.products_max', 'trial.form_submissions_monthly',
        'trial.ads_after_days', 'trial.footer_notice', 'trial.readonly',
    ];

    /** The smallest value a limit takes on this screen (a plan always lets a customer have one website in one language). */
    private const array MIN = ['sites.max' => 1, 'locales.max' => 1];

    public static function name(string $key): string
    {
        return self::word($key, 'name') ?? (FeatureRegistry::all()[$key]['name'] ?? $key);
    }

    public static function benefit(string $key): string
    {
        return self::word($key, 'ben') ?? '';
    }

    public static function unit(string $key): string
    {
        return self::word($key, 'unit') ?? '';
    }

    /**
     * Features the design draws outside the feature table ("Giới hạn khác" on board 30, not ported
     * yet): left out of the table, their value still loads and saves untouched with the plan.
     */
    public static function ownCard(string $key): bool
    {
        return in_array($key, ['users.max', 'mail.platform_daily'], true);
    }

    public static function min(string $key): int
    {
        return self::MIN[$key] ?? 0;
    }

    public static function isLimit(string $key): bool
    {
        return (FeatureRegistry::all()[$key]['kind'] ?? 'boolean') === 'limit';
    }

    /** Whether the feature belongs to the customer across their websites (else to each website). */
    public static function wholeCustomer(string $key): bool
    {
        return (FeatureRegistry::all()[$key]['scope'] ?? 'site') === 'tenant';
    }

    /** "Có" / "Không", or a number with its unit. */
    public static function value(string $key, bool|int $value): string
    {
        if (! self::isLimit($key)) {
            return __($value === true ? 'admin.plans_yes' : 'admin.plans_no');
        }

        return self::noLimit($key, (int) $value) ?? trim(self::number((int) $value).' '.self::unit($key));
    }

    /** The plan list's short line for one feature, or null for a switch that is off or a feature left off that line. */
    public static function short(string $key, bool|int $value): ?string
    {
        if (in_array($key, self::NOT_ON_SHORT_LINE, true)) {
            return null;
        }

        if (! self::isLimit($key)) {
            return $value === true ? (self::word($key, 'short') ?? self::name($key)) : null;
        }

        $none = self::noLimit($key, (int) $value);
        if ($none !== null) {
            return self::name($key).': '.$none;
        }

        return self::word($key, 'short', ['n' => self::number((int) $value)]) ?? self::value($key, $value);
    }

    /** What a customer on the plan sees, for "Khách dùng gói này sẽ thấy…". */
    public static function sees(string $key, bool|int $value): string
    {
        if (! self::isLimit($key)) {
            return self::word($key, $value === true ? 'on' : 'off') ?? self::name($key).': '.self::value($key, $value);
        }

        if ((int) $value === 0) {
            $none = self::word($key, 'see_none');
            if ($none !== null) {
                return $none;
            }
        }

        $see = self::noLimit($key, (int) $value) === null ? self::word($key, 'see', ['n' => self::number((int) $value)]) : null;

        return $see ?? self::name($key).': '.self::value($key, $value);
    }

    /** The word for the largest number a limit takes, which stands for having none (a sum may pass it); null for a smaller one. */
    public static function noLimit(string $key, int $value): ?string
    {
        return $value >= FeatureRegistry::LIMIT_MAX ? Cast::string(__($key === 'trial.ads_after_days' ? 'admin.plans_value_never' : 'admin.plans_value_unlimited')) : null;
    }

    public static function number(int $n): string
    {
        return (string) Number::format($n, locale: app()->getLocale());
    }

    /** @param  array<string, string>  $replace */
    private static function word(string $key, string $part, array $replace = []): ?string
    {
        $stem = self::STEMS[$key] ?? null;
        if ($stem === null) {
            return null;
        }

        $line = 'admin.plans_f_'.$stem.'_'.$part;
        $text = __($line, $replace);

        return is_string($text) && $text !== $line ? $text : null;
    }
}
