<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support;

use App\Modules\Cms\Models\Entry;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Theme\Theming\StorefrontSettings;
use Illuminate\Database\Eloquent\Builder;

/**
 * Where the website's privacy-policy links point (the consent bar and its footer link, the consent
 * sentence of a lead form): one page per website, in the visitor's language when that translation is
 * published, else in the site's default language.
 *
 * The page is the one the website chose (site setting SETTING_GROUP.SETTING_KEY, `{"ulid": …}`,
 * written by the admin's SetConsentPolicyPage) while it is still showable (showable(): a published
 * page of this website, not past its end time, with a published translation in one of those two
 * languages); otherwise the page found by its default-language slug (config cms.privacy_page_slugs),
 * itself published and not past its end time. A choice that is gone, unpublished, past its end time
 * (before the sweep takes it down: the storefront already answers 404 for it, RouteResolver), in the
 * trash, a post or another website's (RLS and the site scope never return one) is passed over, never
 * an error. Nothing found → null, and the sentence shows no link.
 *
 * The choice rides the storefront's one settings read (StorefrontSettings); the page is one query plus
 * its translations and their routes, the two loaded only when a page is found; the slug page is looked
 * for only when no chosen page can be shown. Registered scoped: each language is looked up once per
 * request, for the website and the choice it was looked up with.
 */
final class PrivacyPolicyLink
{
    public const string SETTING_GROUP = 'tracking';

    public const string SETTING_KEY = 'consent_policy_page';

    /** @var array<string, string|null> site id, choice and language → the link */
    private array $memo = [];

    /** @var array<string, string|null> the same key → the chosen page's own link, null when visitors cannot open it */
    private array $chosenMemo = [];

    public function __construct(
        private readonly CurrentSite $current,
        private readonly SiteLocale $locales,
        private readonly StorefrontSettings $settings,
    ) {}

    /** The chosen page's ulid as stored, or null when the website has not chosen one. */
    public function chosen(): ?string
    {
        $stored = $this->settings->get(self::SETTING_GROUP, self::SETTING_KEY);
        $ulid = is_array($stored) ? ($stored['ulid'] ?? null) : null;

        return is_string($ulid) && $ulid !== '' ? $ulid : null;
    }

    /**
     * Narrows $query to the pages a privacy link may point at, for a visitor whose language is one of
     * $locales: a published page, not past its end time, with a published translation in one of them.
     * The reader asks it of the chosen page; the writer asks it, in the site's default language (the
     * reader's fallback for every visitor), before it saves a choice, so a choice it accepts is one
     * the reader follows in every language.
     *
     * @param  Builder<Entry>  $query
     * @param  list<string>  $locales
     * @return Builder<Entry>
     */
    public static function showable(Builder $query, array $locales): Builder
    {
        return self::live($query)->whereHas('translations', fn (Builder $query) => $query
            ->whereIn('locale', $locales)
            ->where('status', 'published'));
    }

    /**
     * The link of the footer's copyright line on a page without the consent bar: the page the website
     * chose, and no other, so a website that chose none keeps its footer and reads nothing for it, and
     * a chosen page visitors can no longer open takes its link away (no page is found by its slug here).
     */
    public function chosenUrl(string $locale): ?string
    {
        $chosen = $this->chosen();
        if ($chosen === null || ! $this->current->hasId()) {
            return null;
        }
        $memoKey = $this->current->id().'|'.$chosen.'|'.$locale;
        if (! array_key_exists($memoKey, $this->chosenMemo)) {
            $locales = array_values(array_unique([$locale, $this->locales->default()]));
            $this->chosenMemo[$memoKey] = app(PublishedPageUrl::class)->first(self::showable(Entry::query()->where('ulid', $chosen), $locales), $locales);
        }

        return $this->chosenMemo[$memoKey];
    }

    /**
     * The page the website chose, else the one found by its slug. The choice is read through
     * chosenUrl(), so a consent sentence in the page and the footer below it share one lookup.
     */
    public function url(string $locale): ?string
    {
        if (! $this->current->hasId()) {
            return null;
        }
        $chosen = $this->chosen();
        $memoKey = $this->current->id().'|'.($chosen ?? '').'|'.$locale;
        if (array_key_exists($memoKey, $this->memo)) {
            return $this->memo[$memoKey];
        }

        return $this->memo[$memoKey] = $this->chosenUrl($locale) ?? $this->bySlug($locale);
    }

    /**
     * The page url() points a visitor of $locale at, with what the editor's permission check reads;
     * null when there is none. One query (the choice aside, which rides the settings read).
     */
    public function page(string $locale): ?Entry
    {
        if (! $this->current->hasId()) {
            return null;
        }
        $default = $this->locales->default();

        return $this->candidates(array_values(array_unique([$locale, $default])), $default, $this->chosen())
            ?->select(['id', 'ulid', 'type', 'parent_id', 'author_id'])
            ->orderBy('id')
            ->first();
    }

    /**
     * The pages a privacy link may point at for a visitor whose language is one of $locales, the
     * website's choice first; null when nothing could match.
     *
     * @param  list<string>  $locales
     * @return Builder<Entry>|null
     */
    private function candidates(array $locales, string $default, ?string $chosen): ?Builder
    {
        $slugs = array_values(array_filter(Cast::arr(config('cms.privacy_page_slugs')), is_string(...)));
        if ($slugs === [] && $chosen === null) {
            return null;
        }

        $bySlug = static fn (Builder $query): Builder => self::live($query)->whereHas('translations', fn (Builder $query) => $query
            ->where('locale', $default)
            ->where('status', 'published')
            ->whereIn('slug', $slugs));

        $query = Entry::query();

        if ($chosen === null) {
            $query->where($bySlug);
        } else {
            // the chosen page when it can still be shown in one of the two languages, else the slug page
            $query->where(static fn (Builder $query): Builder => $query
                ->where(static fn (Builder $query): Builder => self::showable($query->where('ulid', $chosen), $locales))
                ->when($slugs !== [], static fn (Builder $query): Builder => $query->orWhere($bySlug)))
                ->orderByRaw('(ulid = ?) desc', [$chosen]);
        }

        return $query;
    }

    private function bySlug(string $locale): ?string
    {
        $default = $this->locales->default();
        $locales = array_values(array_unique([$locale, $default]));

        $pages = $this->candidates($locales, $default, null);

        return $pages === null ? null : app(PublishedPageUrl::class)->first($pages, $locales);
    }

    /**
     * A published page still on the website: its end time («Gỡ khỏi website lúc») not come yet, as
     * RouteResolver serves it.
     *
     * @param  Builder<Entry>  $query
     * @return Builder<Entry>
     */
    private static function live(Builder $query): Builder
    {
        return $query
            ->where('type', 'page')
            ->where('status', 'published')
            ->where(static fn (Builder $query): Builder => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }
}
