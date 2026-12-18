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
 * the cache for TTL seconds for that member on the website in context only. The key names the website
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
     *
     * @throws InvalidArgumentException a language the website lacks, or a text that is not a notice's words
     */
    public function put(string $locale, array $text): void
    {
        abort_unless(Gate::allows('settings.manage'), 403);

        $key = $this->key($locale);
        if ($key === null || ! $this->locales->isEnabled($locale)) {
            throw new InvalidArgumentException('A cookie notice draft needs one of the website’s languages.');
        }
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

        Cache::put($key, ['site' => $this->site->id(), 'user' => Cast::int(auth()->id()), 'text' => $text], self::TTL);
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

        $key = $this->key($locale);
        $held = $key === null ? null : Cache::get($key);
        if (! is_array($held) || ($held['site'] ?? null) !== $this->site->id() || ($held['user'] ?? null) !== Cast::int(auth()->id()) || ! is_array($held['text'] ?? null)) {
            return null;
        }

        $text = [];
        foreach ($held['text'] as $part => $value) {
            if (in_array($part, ConsentNotices::PARTS, true) && is_string($value)) {
                $text[$part] = $value;
            }
        }

        return $text;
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
