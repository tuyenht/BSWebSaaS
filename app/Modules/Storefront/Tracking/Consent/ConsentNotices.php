<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Consent;

use App\Modules\Shared\Support\EdgeCachePause;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * The consent banner texts of the website in context (consent_notices, RLS-scoped). publish() keeps
 * a snapshot of a text once per (locale, version); current() is the notice a visitor's choice must
 * answer (RecordConsent checks it). A version names one text for good: publishing it again with the
 * same text changes nothing, with another text is refused — a record would otherwise point at words
 * the visitor never saw.
 */
final class ConsentNotices
{
    /** A locale code as the website's languages hold it (vi, en, zh-Hant…); the table's CHECK. */
    public const string LOCALE = '/\A[a-z]{2,3}(-[A-Za-z0-9]{2,8})?\z/';

    /** A version label the banner settings choose (a date, a counter…); the table's CHECK. */
    public const string VERSION = '/\A[A-Za-z0-9._-]{1,64}\z/';

    /** Longest banner text kept, as JSON. */
    public const int MAX_TEXT = 65536;

    /** The start of every version label of the platform's default words, and of no other. */
    public const string DEFAULT_PREFIX = 'default-';

    /**
     * The named parts of the banner and its «Cài đặt cookie» dialog, each a storefront translation
     * `storefront.cookie.<part>`: what a snapshot of the default words holds, and the parts a
     * website's own published text may replace.
     */
    public const array PARTS = [
        'region', 'title', 'body', 'policy_before', 'policy', 'policy_after', 'reject', 'options', 'accept',
        'settings', 'close', 'intro', 'gpc', 'necessary', 'necessary_desc', 'analytics', 'analytics_desc',
        'ads', 'ads_desc', 'always_on', 'on', 'off', 'reject_all', 'save', 'saved_none',
    ];

    public function __construct(private readonly SiteLocale $locales, private readonly EdgeCachePause $pause) {}

    /**
     * Records the banner text of $locale under $version, once; returns that notice. Needs
     * settings.manage, like every website-wide setting.
     *
     * @param  array<mixed>  $text  the banner as shown, by named part (title, body, button labels…)
     *
     * @throws InvalidArgumentException a malformed locale, version or text, a version already
     *                                  published with another text, or one older than the newest
     */
    public function publish(string $locale, string $version, array $text): ConsentNotice
    {
        abort_unless(Gate::allows('settings.manage'), 403);

        if (preg_match(self::LOCALE, $locale) !== 1 || preg_match(self::VERSION, $version) !== 1) {
            throw new InvalidArgumentException('A consent notice needs a locale code and a version label.');
        }
        if ($text === [] || array_is_list($text)) {
            throw new InvalidArgumentException('A consent notice text is an object of named parts.');
        }
        $json = json_encode($text, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (strlen($json) > self::MAX_TEXT) {
            throw new InvalidArgumentException('A consent notice text is at most '.self::MAX_TEXT.' bytes.');
        }

        $siteId = app(CurrentSite::class)->id();
        DB::insert(
            'insert into consent_notices (site_id, locale, version, text) values (?, ?, ?, ?::jsonb) on conflict (site_id, locale, version) do nothing',
            [$siteId, $locale, $version, $json],
        );

        /** @var ConsentNotice|null $notice */
        $notice = ConsentNotice::query()
            ->select(['id', 'site_id', 'locale', 'version', 'text', 'created_at'])
            ->selectRaw('(text = ?::jsonb) as same_text', [$json])
            ->where('locale', $locale)
            ->where('version', $version)
            ->first();
        if ($notice === null) {
            throw new InvalidArgumentException('The consent notice could not be read back.');
        }
        if (! (bool) $notice->getAttribute('same_text')) {
            throw new InvalidArgumentException("Consent notice version [{$version}] of [{$locale}] already holds another text; publish a new version.");
        }
        $notice->offsetUnset('same_text');
        // only the newest version is current; going back to older words takes a new version label
        if ($this->current($locale)?->id !== $notice->id) {
            throw new InvalidArgumentException("Consent notice version [{$version}] of [{$locale}] is not the newest; publish the words again under a new version.");
        }

        return $notice;
    }

    /**
     * The platform's default words in $locale, by part.
     *
     * @return array<string, string>
     */
    public static function defaultText(string $locale): array
    {
        $text = [];
        foreach (self::PARTS as $part) {
            $text[$part] = (string) __('storefront.cookie.'.$part, [], $locale);
        }

        return $text;
    }

    /** The version label of the platform's default words in $locale. */
    public static function defaultVersion(string $locale): string
    {
        $json = json_encode(self::defaultText($locale), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        return self::DEFAULT_PREFIX.substr(hash('sha256', $json), 0, 12);
    }

    public static function isDefault(string $version): bool
    {
        return str_starts_with($version, self::DEFAULT_PREFIX);
    }

    /**
     * The words a page of $locale shows and the version a choice made on it answers: the website's
     * own newest text, part by part over the default words, or the default words alone while its
     * newest notice is the platform's (or it has none). One query.
     *
     * @return array{version: string, text: array<string, string>}
     */
    public function shown(string $locale): array
    {
        $default = ['version' => self::defaultVersion($locale), 'text' => self::defaultText($locale)];
        if (preg_match(self::LOCALE, $locale) !== 1) {
            return $default;
        }

        /** @var ConsentNotice|null $notice */
        $notice = ConsentNotice::query()
            ->select(['id', 'locale', 'version', 'text'])
            ->where('locale', $locale)
            ->orderByDesc('id')
            ->first();
        if ($notice === null || self::isDefault($notice->version)) {
            return $default;
        }

        $text = $default['text'];
        foreach (self::PARTS as $part) {
            $value = $notice->text[$part] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $text[$part] = $value;
            }
        }

        return ['version' => $notice->version, 'text' => $text];
    }

    /**
     * The notice a visitor's choice of $locale under $version answers, or null when it answers none:
     *  - the current notice when $version is its version;
     *  - the platform's default words, recorded now when they are what the website shows (it has no
     *    notice of $locale, or its newest is an older default) and $locale is one of its public
     *    languages;
     *  - for a withdrawal (nothing granted), any notice of $locale under $version, so a visitor on a
     *    page opened before a newer notice was published can still take their consent back.
     */
    public function answered(string $locale, string $version, bool $withdrawal): ?ConsentNotice
    {
        $current = $this->current($locale);
        if ($current !== null && $current->version === $version) {
            return $current;
        }
        if ($version === self::defaultVersion($locale) && ($current === null || self::isDefault($current->version))) {
            return $this->ensureDefault($locale);
        }
        if (! $withdrawal || $current === null) {
            return null;
        }

        /** @var ConsentNotice|null */
        return ConsentNotice::query()
            ->select(['id', 'site_id', 'locale', 'version', 'created_at'])
            ->where('locale', $locale)
            ->where('version', $version)
            ->first();
    }

    /**
     * Records the platform's default words of $locale as the website's newest notice, once, and
     * returns it; null for a language visitors cannot open on this website. The words come from the
     * translations, never from the request. The page already shows these words, so no cached page
     * is purged for it.
     */
    private function ensureDefault(string $locale): ?ConsentNotice
    {
        if (! $this->locales->isPublic($locale)) {
            return null;
        }
        $version = self::defaultVersion($locale);
        $json = json_encode(self::defaultText($locale), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $this->pause->during(fn () => DB::insert(
            'insert into consent_notices (site_id, locale, version, text) values (?, ?, ?, ?::jsonb) on conflict (site_id, locale, version) do nothing',
            [app(CurrentSite::class)->id(), $locale, $version, $json],
        ));

        $notice = $this->current($locale);

        return $notice?->version === $version ? $notice : null;
    }

    /** The notice of $locale a visitor's choice answers now: the newest published, or null. */
    public function current(string $locale): ?ConsentNotice
    {
        if (preg_match(self::LOCALE, $locale) !== 1) {
            return null;
        }

        /** @var ConsentNotice|null */
        return ConsentNotice::query()
            ->select(['id', 'site_id', 'locale', 'version', 'created_at'])
            ->where('locale', $locale)
            ->orderByDesc('id')
            ->first();
    }
}
