<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Admin\Support\GeneralSettingsStore;

/**
 * Which stored values belong to which settings section: what its "Cập nhật lần cuối" line reads
 * and what "Khôi phục mặc định" clears. A section holds any of
 *   settings     — site_settings rows [group, key]; a reset deletes them, so the defaults apply;
 *   kept         — site_settings rows [group, key] the section shows but a reset leaves as they are;
 *   defaults     — "group.key" of a `settings` row → the value a reset writes into it instead of
 *                  deleting it, where the row exists (one whose mere presence the storefront reads);
 *   profile      — site_profiles columns → the value a reset writes (the column's default);
 *   translations — site_profile_translations columns a reset empties in every language;
 *   keys         — single keys of a site_settings row [group, key, [names]]; a reset removes just those
 *                  names and keeps the rest of the row (the row may hold other screens' values);
 *   brand_keys   — keys the older general.brand setting may still hold for this section (a reset
 *                  removes them, or the storefront would keep showing them).
 *
 * Sections with secrets (email, social sign-in) are not here: a reset must never drop a password a
 * customer cannot see to type back in.
 */
final class SettingsSections
{
    /** @var array<string, array{settings?: list<array{0: string, 1: string}>, kept?: list<array{0: string, 1: string}>, defaults?: array<string, array<string, mixed>>, profile?: array<string, mixed>, translations?: list<string>, keys?: list<array{0: string, 1: string, 2: list<string>}>, brand_keys?: list<string>}> */
    public const array SECTIONS = [
        'general' => [
            'settings' => [['general', 'timezone'], ['general', 'date_format']],
            'profile' => [
                'brand_name' => null, 'legal_name' => null, 'tax_code' => null, 'representative' => null,
                'business_license_no' => null, 'license_issued_at' => null, 'moit_registered' => false, 'moit_url' => null,
                'phone' => null, 'hotline' => null, 'email' => null, 'address_line' => null,
                'province_id' => null, 'province' => null, 'ward_id' => null, 'ward' => null,
                'social_links' => [], 'business_hours' => null,
                'more_phones' => [], 'app_store_url' => null, 'google_play_url' => null,
            ],
            'translations' => ['brand_name', 'legal_name', 'tagline', 'short_description', 'license_text', 'address_line', 'address_label', 'phone_label', 'opening_hours_text'],
            'brand_keys' => GeneralSettingsStore::BRAND_NAP_KEYS,
        ],
        'brand_images' => [
            'profile' => ['logo_media_id' => null, 'logo_dark_media_id' => null, 'favicon_media_id' => null, 'og_image_media_id' => null],
            'brand_keys' => ['logo', 'favicon', 'og_image'],
        ],
        // "Giao diện website": the logo, its dark twin and the favicon (the share image belongs to "seo"), and
        // "Có tìm kiếm" with the phone menu's tone and accent, three keys of the header setting (the rest of the
        // header is other screens'). Without the `search` key the site search is on, its default. The notice bar
        // is switched off (without `on` it is off); its texts are what the customer wrote and stay.
        'appearance' => [
            'keys' => [['storefront', 'header', ['search', 'drawer_tone', 'drawer_accent']], ['storefront', 'notice', ['on']]],
            'profile' => ['logo_media_id' => null, 'logo_dark_media_id' => null, 'favicon_media_id' => null],
            'brand_keys' => ['logo', 'favicon'],
        ],
        'seo' => ['settings' => [['seo', 'config']]],
        // «Khôi phục mặc định» on «Thông tin chung» and «SEO» puts back only the choices that have a real
        // default (time zone and date format; the title pattern, the three switches and the robots lines):
        // the site's name, contact, page titles, descriptions and share image are what the customer wrote
        // about the business, and a reset never erases them.
        'general_region' => ['settings' => [['general', 'timezone'], ['general', 'date_format']]],
        'seo_rules' => ['keys' => [['seo', 'config', ['template', 'indexable', 'sitemap', 'robots', 'ai_bots']]]],
        'floating_contact' => ['settings' => [['storefront', 'floating_contact']]],
        // the ownership codes and the website-wide tracking choices; the tools (site_integrations) hold tokens, so a reset keeps them.
        // The tracking choices go back to their defaults rather than away: a page reads the website's Google tools only where
        // that row exists (Storefront\Tracking\GoogleTag), so deleting it would silence every tag of a tool still switched on.
        // The chosen privacy page (its own row, SetConsentPolicyPage) stays: it is the whole website's, linked in every footer.
        'verification' => [
            'settings' => [['storefront', 'verification'], ['tracking', 'config']],
            'kept' => [['tracking', 'consent_policy_page']],
            'defaults' => ['tracking.config' => ['consent_mode' => 'mode', 'server_side' => false, 'consent_off_at' => null]],
        ],
        // The mode, how products are shown, and the phone menu's products tab (one key of the header setting) saved on the same page.
        'catalog' => ['settings' => [['catalog', 'mode'], ['catalog', 'display']], 'keys' => [['storefront', 'header', ['drawer_products']]]],
        'admin_theme' => ['settings' => [['admin_theme', 'config']]],
    ];

    /** The profile columns that hold a media id (stored by media key in an undo payload). */
    public const array MEDIA_COLUMNS = ['logo_media_id', 'logo_dark_media_id', 'favicon_media_id', 'og_image_media_id'];

    /**
     * @return array{settings: list<array{0: string, 1: string}>, kept: list<array{0: string, 1: string}>, defaults: array<string, array<string, mixed>>, profile: array<string, mixed>, translations: list<string>, keys: list<array{0: string, 1: string, 2: list<string>}>, brand_keys: list<string>}
     *
     * @throws SettingsChangeRejected
     */
    public static function get(string $section): array
    {
        $definition = self::SECTIONS[$section] ?? throw new SettingsChangeRejected('section_invalid', $section);

        return [
            'settings' => $definition['settings'] ?? [],
            'kept' => $definition['kept'] ?? [],
            'defaults' => $definition['defaults'] ?? [],
            'profile' => $definition['profile'] ?? [],
            'translations' => $definition['translations'] ?? [],
            'keys' => $definition['keys'] ?? [],
            'brand_keys' => $definition['brand_keys'] ?? [],
        ];
    }
}
