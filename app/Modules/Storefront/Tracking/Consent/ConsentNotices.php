<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Consent;

use App\Modules\Tenancy\Context\CurrentSite;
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
