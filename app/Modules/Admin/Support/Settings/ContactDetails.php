<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Admin\Support\GeneralSettingsStore;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Tenancy\Models\SiteProfileTranslation;
use App\Modules\Tenancy\Support\MorePhones;

/**
 * The part of «Thông tin chung» that another settings screen may edit in place (the header and footer screen):
 * what it reads into its form here, and hands back to SetContactDetails. Nothing is kept twice: both read and
 * write the business profile, the same values the «Thông tin chung» screen shows.
 *
 * A text that has languages is {locale: words} over the languages the website has, '' where none is written.
 *
 * @phpstan-type Details array{phone: string, phone_label: array<string, string>, more_phones: list<array{key: string, number: string, label: array<string, string>}>, email: string, address_line: array<string, string>, description: array<string, string>, app_store: string, google_play: string}
 */
final class ContactDetails
{
    /** The fields the «Thông tin chung» screen has too, with their place in its store: [its key, per language]. */
    public const array SHARED = ['phone' => false, 'email' => false, 'address_line' => true, 'description' => true];

    /** The links to the business's own app → their columns. */
    public const array APPS = ['app_store' => 'app_store_url', 'google_play' => 'google_play_url'];

    public function __construct(private readonly GeneralSettingsStore $store) {}

    /** @return Details */
    public function read(): array
    {
        $loaded = $this->store->load();
        $profile = SiteProfile::query()->first();
        $labels = $profile === null ? [] : SiteProfileTranslation::query()->where('site_profile_id', $profile->id)->pluck('phone_label', 'locale')->all();
        $texts = static fn (string $field): array => array_map(static fn (array $row): string => $row[$field] ?? '', $loaded['i18n']);

        return [
            'phone' => Cast::string($loaded['shared']['phone'] ?? null),
            'phone_label' => $this->inLocales($labels),
            'more_phones' => array_map(fn (array $phone): array => [...$phone, 'label' => $this->inLocales($phone['label'])], MorePhones::from($profile?->getAttribute('more_phones'))),
            'email' => Cast::string($loaded['shared']['email'] ?? null),
            'address_line' => $texts('address_line'),
            'description' => $texts('description'),
            'app_store' => Cast::string($profile?->getAttribute('app_store_url')),
            'google_play' => Cast::string($profile?->getAttribute('google_play_url')),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $texts  {locale: words}
     * @return array<string, string> one text for each language the website has, '' where none is written
     */
    public function inLocales(array $texts): array
    {
        $out = [];
        foreach ($this->store->locales() as $locale) {
            $out[$locale] = Cast::string($texts[$locale] ?? null);
        }

        return $out;
    }

    /**
     * What a screen keeps to say which values it opened with (SetContactDetails::handle()'s $seen).
     *
     * @param  Details  $details
     */
    public static function fingerprint(array $details): string
    {
        return SetSiteChrome::fingerprint($details);
    }
}
