<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Components\EntryGridComponent;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The language of a public list of posts: it holds only the posts with a version published in the page's
 * language (EntryGridComponent::publishedVersion()), so every card has its title and its link, and what the
 * list skips, counts and says about "more" is counted over those same posts.
 *
 * Two ways to read them, always the same posts. A list walks the newest posts and stops when it is full,
 * which one lookup per post keeps short; but in a language with a handful of versions it would never fill,
 * and would look at every post of the website (3 versions among 200,000 posts: 0.4 s). Those few versions
 * are read first then, and the list is made from their posts (under 1 ms for 3, about 15 ms for 2,000). The
 * choice is a guess about speed alone, so it may be remembered: once per website and language for one
 * request or job. A SCOPED binding.
 */
final class PostsInLanguage
{
    /** The select expression few() rides on, in a read the caller already makes. */
    public const string FEW = 'few_versions';

    /** The most versions read first. */
    private const int MOST = 2000;

    /** Only when the website has more than this many posts for each of those versions. */
    private const int TIMES = 4;

    /** @var array<string, bool> "website|language" => whether its versions are few */
    private array $few = [];

    public function __construct(
        private readonly CurrentSite $site,
        private readonly SiteLocale $locales,
        private readonly PathBuilder $paths,
    ) {}

    /**
     * The language a block of posts is drawn in: the one its caller names, else the page's (every public page
     * and preview sets it as the application's), else the website's default.
     *
     * @param  array<string, mixed>  $props
     */
    public function ofPage(array $props): string
    {
        if (is_string($props['locale'] ?? null)) {
            return $props['locale'];
        }
        $page = app()->getLocale();

        return $this->locales->isEnabled($page) ? $page : $this->locales->default();
    }

    /** The public address of a stored route path in this language; '' without one. */
    public function url(?string $path, string $locale): string
    {
        return $path === null || $path === '' ? '' : $this->paths->publicUrl($path, $locale);
    }

    /**
     * Narrows a query of posts (`entries`) to those published in this language. Asks how many versions there
     * are when no read of the request has told it yet (one small query).
     *
     * @param  Builder<Entry>  $posts
     */
    public function only(Builder $posts, string $locale): void
    {
        if (! $this->few($locale)) {
            $posts->whereHas('translations', static fn (Builder $versions) => EntryGridComponent::publishedVersion($versions)->where('locale', $locale));

            return;
        }

        $versions = EntryGridComponent::publishedVersion(EntryTranslation::query())->where('locale', $locale)->select('entry_id')->toBase();
        /** @var literal-string $sql fixed text with placeholders: the query builder binds every value */
        $sql = $versions->toSql();
        // an array, not a subquery: read first whatever the planner believes, which knows how common a
        // language is over all websites and not on this one
        $posts->whereRaw("entries.id = any (array({$sql}))", $versions->getBindings());
    }

    /**
     * Whether the language is still to be asked about: put column() in the select of a read made before the
     * list's own, and hand its value to learn().
     */
    public function unknown(string $locale): bool
    {
        return $this->site->hasId() && ! isset($this->few[$this->key($locale)]);
    }

    /**
     * Both counts stop at their limit, and the second runs only when the versions are few.
     *
     * @return array{0: literal-string, 1: list<int|string>} the select expression, named FEW, and its bindings
     */
    public function column(string $locale): array
    {
        return [
            '(select v.n <= ? and (select count(*) from (select 1 from entries p where p.site_id = ? and p.type = \'post\' and p.deleted_at is null limit ?) c) > v.n * ?'
            .' from (select count(*) as n from (select 1 from entry_translations t where t.site_id = ? and t.locale = ? limit ?) c) v) as '.self::FEW,
            [self::MOST, $this->site->id(), self::MOST * self::TIMES + 1, self::TIMES, $this->site->id(), $locale, self::MOST + 1],
        ];
    }

    public function learn(string $locale, mixed $few): void
    {
        $this->few[$this->key($locale)] = (bool) $few;
    }

    private function few(string $locale): bool
    {
        if (! $this->site->hasId()) {
            return false;   // no website: the caller reads no row
        }
        if ($this->unknown($locale)) {
            [$sql, $bindings] = $this->column($locale);
            $this->learn($locale, DB::query()->selectRaw($sql, $bindings)->value(self::FEW));
        }

        return $this->few[$this->key($locale)];
    }

    private function key(string $locale): string
    {
        return $this->site->id().'|'.$locale;
    }
}
