<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Consent;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * The cookie notice words a member is still editing, for «Xem trước trên website»: one language's own
 * parts (the shape of a notice's text: ConsentNotices::PARTS, a blank part keeps the default), held in
 * the cache for TTL seconds for that member on the website in context only. The admin block keeps with
 * them the published words they were typed over and the number it meant to publish under (held()), so a
 * fresh open can tell the parts the member changed from those a colleague published since. The key names the website
 * and the member, and the value names them again and is checked on the way out, so no other website or
 * member can reach it. Writing and reading need settings.manage, like publishing (ConsentNotices). Never
 * a notice: nothing is recorded, and visitors never see these words (ConsentBanner reads them only for
 * the admin's preview).
 */
final readonly class ConsentNoticeDraft
{
    /** How long a draft is kept after it was last written, in seconds. */
    public const int TTL = 600;

    public function __construct(private CurrentSite $site, private SiteLocale $locales) {}

    /**
     * Keeps $text as the signed-in member's draft of $locale on this website, replacing the one before.
     *
     * @param  array<mixed>  $text  the member's own words, by named part (ConsentNotices::PARTS)
     * @param  array<mixed>|null  $base  the published words $text was typed over, in the same shape (null: not known)
     * @param  string|null  $next  the number the member was to publish $text under, read with $base
     *
     * @throws InvalidArgumentException a language the website lacks, or a text that is not a notice's words
     */
    public function put(string $locale, array $text, ?array $base = null, ?string $next = null): void
    {
        abort_unless(Gate::allows('settings.manage'), 403);

        $key = $this->key($locale);
        if ($key === null || ! $this->locales->isEnabled($locale)) {
            throw new InvalidArgumentException('A cookie notice draft needs one of the website’s languages.');
        }
        self::checkWords($text);
        $held = ['site' => $this->site->id(), 'user' => Cast::int(auth()->id()), 'text' => $text];
        if ($base !== null && $next !== null) {
            self::checkWords($base);
            if (preg_match(ConsentNotices::VERSION, $next) !== 1) {
                throw new InvalidArgumentException('A cookie notice draft names a version label.');
            }
            $held['base'] = $base;
            $held['next'] = $next;
        }

        Cache::put($key, $held, self::TTL);
    }

    /**
     * The signed-in member's draft of $locale on this website, or null when there is none (never
     * written, or older than TTL).
     *
     * @return array<string, string>|null
     */
    public function get(string $locale): ?array
    {
        abort_unless(Gate::allows('settings.manage'), 403);

        $held = $this->read($locale);

        return $held === null ? null : self::words($held['text']);
    }

    /**
     * The signed-in member's draft of $locale on this website with the published words it was typed
     * over and the number it was to be published under; null when there is none, or when it was kept
     * without them (its changed parts cannot be told apart, so it is never written back).
     *
     * @return array{text: array<string, string>, base: array<string, string>, next: string}|null
     */
    public function held(string $locale): ?array
    {
        abort_unless(Gate::allows('settings.manage'), 403);

        $held = $this->read($locale);
        if ($held === null || ! is_array($held['base']) || ! is_string($held['next']) || preg_match(ConsentNotices::VERSION, $held['next']) !== 1) {
            return null;
        }

        return ['text' => self::words($held['text']), 'base' => self::words($held['base']), 'next' => $held['next']];
    }

    /** Drops the signed-in member's draft of $locale on this website (once published, or discarded). */
    public function forget(string $locale): void
    {
        abort_unless(Gate::allows('settings.manage'), 403);

        $key = $this->key($locale);
        if ($key !== null) {
            Cache::forget($key);
        }
    }

    /**
     * The value kept for the signed-in member's draft of $locale on this website, when it names them.
     *
     * @return array{text: array<mixed>, base: mixed, next: mixed}|null
     */
    private function read(string $locale): ?array
    {
        $key = $this->key($locale);
        $held = $key === null ? null : Cache::get($key);
        if (! is_array($held) || ($held['site'] ?? null) !== $this->site->id() || ($held['user'] ?? null) !== Cast::int(auth()->id()) || ! is_array($held['text'] ?? null)) {
            return null;
        }

        return ['text' => $held['text'], 'base' => $held['base'] ?? null, 'next' => $held['next'] ?? null];
    }

    /**
     * @param  array<mixed>  $text
     *
     * @throws InvalidArgumentException not an object of named parts of text, or too long
     */
    private static function checkWords(array $text): void
    {
        if ($text !== [] && array_is_list($text)) {
            throw new InvalidArgumentException('A cookie notice draft is an object of named parts.');
        }
        foreach ($text as $part => $value) {
            if (! in_array($part, ConsentNotices::PARTS, true) || ! is_string($value)) {
                throw new InvalidArgumentException("A cookie notice has no part [{$part}], or its value is not text.");
            }
        }
        if (strlen(json_encode($text, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > ConsentNotices::MAX_TEXT) {
            throw new InvalidArgumentException('A cookie notice text is at most '.ConsentNotices::MAX_TEXT.' bytes.');
        }
    }

    /**
     * The named parts of text in $text, others dropped.
     *
     * @param  array<mixed>  $text
     * @return array<string, string>
     */
    private static function words(array $text): array
    {
        $words = [];
        foreach ($text as $part => $value) {
            if (in_array($part, ConsentNotices::PARTS, true) && is_string($value)) {
                $words[$part] = $value;
            }
        }

        return $words;
    }

    /** The cache key of the signed-in member's draft of $locale on this website; null without either. */
    private function key(string $locale): ?string
    {
        $user = auth()->id();
        if (! $this->site->hasId() || $user === null || preg_match(ConsentNotices::LOCALE, $locale) !== 1) {
            return null;
        }

        return 'consent:notice-draft:'.$this->site->id().':'.Cast::int($user).':'.$locale;
    }
}
