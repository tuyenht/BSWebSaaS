<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Admin\Support\GeneralSettingsStore;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Tenancy\Models\SiteProfileTranslation;
use App\Modules\Tenancy\Support\AppLinks;
use App\Modules\Tenancy\Support\MorePhones;
use DateTimeImmutable;
use Illuminate\Support\Facades\Gate;

/**
 * The write of the business's contact details from a screen other than «Thông tin chung»: the main phone number
 * and its name, the other numbers, the email, the street, the short description and the app links. Only what is
 * given changes. A value the «Thông tin chung» screen has too is written through that screen's own store, by its
 * rules, so the two never say different things: while the business has a hotline alone, that is the number both
 * screens show as the main one, and a save keeps it as both, as «Thông tin chung» does (a service number, 1900…,
 * too: it may stay as the main number, never be newly typed as one).
 *
 * Refused as a whole (conflict) when somebody changed any of these values since the caller read them, so a save
 * never undoes another's. Needs settings.manage, whatever screen calls it. Runs in the caller's transaction when
 * there is one: a screen that saves its own settings with these keeps both or neither.
 *
 * Refusals are SettingsChangeRejected, `field` the value's own name ("phone", "phone_label.en",
 * "more_phones.2.number", "more_phones.2.label.vi"…): field_invalid, phone_invalid, number_required,
 * number_invalid, phones_too_many, key_invalid, key_duplicate, label_long, label_is_number (a number typed where
 * its name belongs), text_invalid, text_long, email_invalid, link_invalid, conflict, busy.
 */
final class SetContactDetails
{
    public function __construct(private readonly GeneralSettingsStore $store, private readonly ContactDetails $details) {}

    /**
     * @param  array<string, mixed>  $changes  the changed fields of ContactDetails::read(); a text holds the changed languages only, more_phones the whole new list
     * @param  string  $seen  ContactDetails::fingerprint() of what the caller read
     *
     * @throws SettingsChangeRejected
     */
    public function handle(array $changes, string $seen): void
    {
        Gate::authorize('settings.manage');
        $changes = $this->checked($changes);

        SettingsWrite::run('contact', function () use ($changes, $seen): void {
            $now = $this->details->read();
            if (ContactDetails::fingerprint($now) !== $seen) {
                throw new SettingsChangeRejected('conflict', 'contact');
            }
            $next = $now;
            foreach ($changes as $field => $value) {
                $next[$field] = is_array($value) && $field !== 'more_phones' ? [...Cast::arr($now[$field]), ...$value] : $value;
            }
            $changed = array_filter(array_keys($changes), static fn (string $field): bool => SetSiteChrome::fingerprint([$next[$field]]) !== SetSiteChrome::fingerprint([$now[$field]]));
            if ($changed === []) {
                return;
            }
            if (array_intersect($changed, array_keys(ContactDetails::SHARED)) !== []) {
                $this->saveShared($next);
            }
            $this->saveOwn($next, $changed);
            Audit::record('settings.contact.changed');
        });
    }

    /**
     * The values «Thông tin chung» has too, saved as that screen saves them, every other value of it as it is.
     *
     * @param  array<string, mixed>  $next
     */
    private function saveShared(array $next): void
    {
        ['i18n' => $i18n, 'shared' => $shared] = $this->store->load();
        foreach (ContactDetails::SHARED as $field => $perLanguage) {
            if (! $perLanguage) {
                $shared[$field] = Cast::string($next[$field]);

                continue;
            }
            foreach (Cast::arr($next[$field]) as $locale => $text) {
                $i18n[$locale][$field] = Cast::string($text);
            }
        }
        // the form writes the day as people do, the store takes it as it is stored
        $date = DateTimeImmutable::createFromFormat('!d/m/Y', Cast::string($shared['licenseDate'] ?? null));
        $shared['licenseDate'] = $date === false ? '' : $date->format('Y-m-d');
        $this->store->save($i18n, $shared);
    }

    /**
     * @param  array<string, mixed>  $next
     * @param  array<int, string>  $changed
     */
    private function saveOwn(array $next, array $changed): void
    {
        $profile = SiteProfile::query()->firstOrNew();
        if (in_array('more_phones', $changed, true)) {
            $profile->setAttribute('more_phones', $this->stored(Cast::arr($next['more_phones']), $profile->getAttribute('more_phones')));
        }
        foreach (ContactDetails::APPS as $field => $column) {
            if (in_array($field, $changed, true)) {
                $profile->setAttribute($column, $next[$field] === '' ? null : $next[$field]);
            }
        }
        $profile->save();
        if (in_array('phone_label', $changed, true)) {
            $rows = SiteProfileTranslation::query()->where('site_profile_id', $profile->id)->get()->keyBy('locale');
            foreach (Cast::arr($next['phone_label']) as $locale => $label) {
                $row = $rows->get($locale) ?? new SiteProfileTranslation(['site_profile_id' => $profile->id, 'locale' => $locale]);
                $row->setAttribute('phone_label', $label === '' ? null : $label);
                if ($row->exists || $label !== '') {
                    $row->save();
                }
            }
        }
        $profile->touch();   // who saved and when is read from this row, also when only a name changed
    }

    /**
     * The list as it is stored: no empty name, and a name in a language the website has switched off is kept
     * with its number, so it is there when the language comes back.
     *
     * @param  array<array-key, mixed>  $phones
     * @return list<array{key: string, number: string, label: array<string, string>}>
     */
    private function stored(array $phones, mixed $before): array
    {
        $locales = array_flip($this->store->locales());
        $off = array_map(static fn (array $phone): array => array_diff_key($phone['label'], $locales), array_column(MorePhones::from($before), null, 'key'));

        return array_map(static fn (array $phone): array => [...$phone, 'label' => [...$off[$phone['key']] ?? [], ...$phone['label']]], MorePhones::from($phones));
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     *
     * @throws SettingsChangeRejected
     */
    private function checked(array $changes): array
    {
        $locales = $this->store->locales();
        $out = [];
        foreach ($changes as $field => $value) {
            $out[$field] = match ($field) {
                'phone' => $this->phone($value),
                'email' => $this->email($value),
                'app_store', 'google_play' => $this->link($value, $field),
                'phone_label' => $this->texts($value, $field, $locales, $this->label(...)),
                'address_line', 'description' => $this->texts($value, $field, $locales, $this->text(...)),
                'more_phones' => $this->phones($value, $locales),
                default => throw new SettingsChangeRejected('field_invalid', $field),
            };
        }

        return $out;
    }

    private function phone(mixed $value): string
    {
        $value = is_string($value) ? trim($value) : throw new SettingsChangeRejected('phone_invalid', 'phone');

        return $value === '' || GeneralSettingsStore::isPhone($value) ? $value : throw new SettingsChangeRejected('phone_invalid', 'phone');
    }

    private function email(mixed $value): string
    {
        $value = is_string($value) ? trim($value) : throw new SettingsChangeRejected('email_invalid', 'email');

        return $value === '' || GeneralSettingsStore::isEmail($value) ? $value : throw new SettingsChangeRejected('email_invalid', 'email');
    }

    private function link(mixed $value, string $field): string
    {
        $value = is_string($value) ? trim($value) : throw new SettingsChangeRejected('link_invalid', $field);
        $link = $value === '' ? '' : AppLinks::link($value, $field);

        return $link !== null && strlen($link) <= GeneralSettingsStore::MAX ? $link : throw new SettingsChangeRejected('link_invalid', $field);
    }

    /**
     * @param  list<string>  $locales
     * @param  callable(mixed, string): string  $check
     * @return array<string, string>
     */
    private function texts(mixed $value, string $field, array $locales, callable $check): array
    {
        $out = [];
        foreach (is_array($value) ? $value : throw new SettingsChangeRejected('text_invalid', $field) as $locale => $text) {
            if (! in_array($locale, $locales, true)) {
                throw new SettingsChangeRejected('text_invalid', $field);
            }
            $out[$locale] = $check($text, "{$field}.{$locale}");
        }

        return $out;
    }

    /**
     * Words as somebody types them: '' when there is nothing to see in them. A character that is no text (a
     * control character, or one that turns the direction of the words after it) is refused; a line break is one
     * "\n", and a tab, which comes along with words copied from a table, a space.
     */
    private static function plain(mixed $value, string $field): string
    {
        $value = is_string($value) ? str_replace(["\r\n", "\r", "\u{2028}", "\u{2029}", "\t"], ["\n", "\n", "\n", "\n", ' '], $value) : throw new SettingsChangeRejected('text_invalid', $field);
        if (preg_match('/(?!\n)\p{Cc}|[\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $value) !== 0) {
            throw new SettingsChangeRejected('text_invalid', $field);
        }

        return preg_match('/[\p{L}\p{N}\p{P}\p{S}]/u', $value) === 1 ? trim($value) : '';
    }

    private function text(mixed $value, string $field): string
    {
        $value = self::plain($value, $field);

        return mb_strlen($value) <= GeneralSettingsStore::MAX ? $value : throw new SettingsChangeRejected('text_long', $field);
    }

    private function label(mixed $value, string $field): string
    {
        $value = self::plain($value, $field);
        if (str_contains($value, "\n")) {
            throw new SettingsChangeRejected('text_invalid', $field);
        }
        if (mb_strlen($value) > MorePhones::MAX_LABEL) {
            throw new SettingsChangeRejected('label_long', $field);
        }
        if (preg_match('/\p{L}/u', $value) !== 1 && strlen((string) preg_replace('/\D/', '', $value)) >= 8) {
            throw new SettingsChangeRejected('label_is_number', $field);
        }

        return $value;
    }

    /**
     * @param  list<string>  $locales
     * @return list<array{key: string, number: string, label: array<string, string>}>
     */
    private function phones(mixed $value, array $locales): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new SettingsChangeRejected('field_invalid', 'more_phones');
        }
        if (count($value) > MorePhones::MAX) {
            throw new SettingsChangeRejected('phones_too_many', 'more_phones');
        }
        $out = [];
        $taken = [];
        foreach ($value as $i => $item) {
            $at = "more_phones.{$i}";
            $item = is_array($item) ? $item : throw new SettingsChangeRejected('field_invalid', $at);
            $key = $item['key'] ?? null;
            if (! MorePhones::isKey($key)) {
                throw new SettingsChangeRejected('key_invalid', "{$at}.key");
            }
            if (isset($taken[$key])) {
                throw new SettingsChangeRejected('key_duplicate', "{$at}.key");
            }
            $taken[$key] = true;
            $number = trim(Cast::string($item['number'] ?? null));
            if ($number === '') {
                throw new SettingsChangeRejected('number_required', "{$at}.number");
            }
            if (! MorePhones::isNumber($number)) {
                throw new SettingsChangeRejected('number_invalid', "{$at}.number");
            }
            $out[] = ['key' => $key, 'number' => $number, 'label' => $this->details->inLocales($this->texts($item['label'] ?? [], "{$at}.label", $locales, $this->label(...)))];
        }

        return $out;
    }
}
