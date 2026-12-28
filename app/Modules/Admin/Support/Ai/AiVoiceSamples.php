<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Admin\Support\Entries\EntrySeoSource;
use App\Modules\Admin\Support\Search\SearchContext;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Ai\Writing\PostVoice;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\SiteSearchWords;
use App\Modules\Shared\Support\WordRange;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Entitlement\PlanWrites;
use App\Modules\Tenancy\Registry\ModuleCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The website's own posts the writer may learn a manner of writing from. Every read asks the same (open()): a
 * post visitors can read now, in the language of the text, no legal document, in a section the plan gives and the
 * member may view, and inside the member's categories when they are limited to some; none for a member who may not
 * see the list of posts, nor in a language visitors cannot open yet. A ulid the browser names that is not such a
 * post, another website's included, is left out without a word.
 *
 * near() is one statement and reads no body. What it weighs is bounded however many posts the website has: among its
 * newest NEWEST posts by date, whatever their state, the first WINDOW on the website in a section open to the member,
 * and for each of the topic's words, among the newest NEWEST posts that hold it anywhere, the first WINDOW with it in
 * their title (entry_search_words: its key gives them in order, the weight is in no index). The language
 * and the member's own categories are asked of these alone. A post past both is not offered unless it is ticked: a
 * website whose newest NEWEST posts are all closed to the member is offered those near the topic alone. Every table
 * names the website besides RLS. Runs in the website's context. Holds no state.
 *
 * search() finds a title as Builder\EntryPicker does, in one statement that counts the words typed and one that reads
 * the posts: those the rarest word names, or, when every word is too common to start from (SearchContext::GATHER) or
 * none is typed, the newest SearchContext::SCAN the member may learn from. What the member may see is asked before that
 * bound, so nobody else's newer posts use it up; a title of common words alone on a post older than those is not
 * found. It reads the bodies of the few posts it gives, to count their words. Going on from the last post shown costs
 * one statement more, which reads that post by the same rules: the bound then counts from it, and one that is no such
 * post any more ends the list.
 *
 * gone() is the one read of posts that may not be learned from: why, for those a website named before, and the title
 * for a member who sees that post in the list of posts or in its Trash.
 *
 * @phpstan-type Choice array{ulid: string, title: string, near: bool}
 * @phpstan-type Post array{ulid: string, title: string, words: int, at: string, text: string}
 * @phpstan-type Gone array{reason: 'taken_off'|'deleted'|'closed'|'unseen', title: string}
 */
final readonly class AiVoiceSamples
{
    /** The most words looked for, of a topic or of what is typed. */
    private const int WORDS = 10;

    private const int WINDOW = 200;

    /** The most posts one search gives. */
    public const int FOUND = 12;

    /** Of near(): the most posts walked for the newest, and the most walked for one word of the topic: an index gives both in order. */
    private const int NEWEST = 2000;

    /** The words of the topic a title must share to be called near it; all of them when the topic has fewer. */
    private const int NEAR = 2;

    /** The post `e` is on the website now, in no category of `closed` (open()). */
    private const string LIVE = "e.type = 'post' and e.status = 'published' and e.deleted_at is null
        and (e.published_at is null or e.published_at <= now()) and (e.expires_at is null or e.expires_at > now())
        and not exists (select 1 from entry_taxonomies filed where filed.site_id = e.site_id and filed.entry_id = e.id
            and filed.position = 0 and filed.taxonomy_id = any (array(select id from closed)))";

    /** The post `e` is in one of the member's own categories. */
    private const string OWN = 'exists (select 1 from entry_taxonomies own where own.site_id = ? and own.entry_id = e.id and own.position = 0 and own.taxonomy_id = any (?::bigint[]))';

    public function __construct(
        private CurrentSite $site,
        private CategoryScopes $scopes,
        private PlanWrites $plan,
        private EntrySeoSource $source,
        private SiteLocale $locales,
    ) {}

    /**
     * The posts to choose from: those ticked first of all, then the nearest to the topic, then the newest. In the
     * order they are drawn: the nearest first, and only that one is marked.
     *
     * @param  list<string>  $ticked  ulids, as the browser names them
     * @param  string|null  $not  the ulid of the post being written
     * @return list<Choice>
     */
    public function near(User $user, string $locale, string $topic, array $ticked = [], ?string $not = null): array
    {
        $open = $this->open($user, $locale);
        if ($open === null) {
            return [];
        }
        $site = $this->site->id();
        $words = array_slice(array_values(array_filter(SiteSearchWords::sequence($topic), static fn (string $word): bool => mb_strlen($word) > 1)), 0, self::WORDS);
        [$named, $names] = self::named('e.ulid', $ticked);
        [$kept, $keptNames] = self::named('k.ulid', $ticked);
        $rows = DB::select(
            $open['with'].', hits as materialized (
                select h.entry_id as id, count(*) as n
                from jsonb_array_elements_text(?::jsonb) as needle (word)
                cross join lateral (
                    select having_it.entry_id from (
                        select w.entry_id, w.weight from entry_search_words w
                        where w.site_id = ? and w.locale = ? and w.word = needle.word collate "C"
                        order by w.entry_id desc limit ?
                    ) having_it where having_it.weight = ?
                    order by having_it.entry_id desc limit ?
                ) h
                group by h.entry_id order by count(*) desc, h.entry_id desc limit ?
            ), newest as materialized (
                select e.id from (
                    select p.id, p.site_id, p.type, p.status, p.deleted_at, p.published_at, p.expires_at from entries p
                    where p.site_id = ? and p.type = \'post\' and p.deleted_at is null
                    order by p.published_at desc nulls last, p.id desc limit ?
                ) e where '.self::LIVE.'
                order by e.published_at desc nulls last, e.id desc limit ?
            )
            select e.ulid, t.title, coalesce(hits.n, 0) as n
            from entries e
            join entry_translations t on t.site_id = e.site_id and t.entry_id = e.id and t.locale = ?
            left join hits on hits.id = e.id
            where e.site_id = ? and e.id = any (array(
                select id from hits union select id from newest union select k.id from entries k where k.site_id = ? and '.$kept.'
            )) and e.ulid <> ? and '.$open['where'].'
            order by case when '.$named.' then 0 else 1 end, coalesce(hits.n, 0) desc, e.published_at desc nulls last, e.id desc limit ?',
            [
                ...$open['closed'], json_encode($words, JSON_THROW_ON_ERROR), $site, $locale, self::NEWEST, SiteSearchWords::TITLE, self::WINDOW, self::WINDOW,
                $site, self::NEWEST, self::WINDOW, $locale, $site, $site, ...$keptNames, $not ?? '', ...$open['own'], ...$names, PostVoice::SAMPLES,
            ],
        );
        $found = array_map(static function (mixed $row): array {
            $row = (array) $row;

            return ['ulid' => Cast::string($row['ulid'] ?? null), 'title' => Cast::string($row['title'] ?? null), 'n' => Cast::int($row['n'] ?? null)];
        }, $rows);
        usort($found, static fn (array $a, array $b): int => $b['n'] <=> $a['n']);
        $least = max(1, min(self::NEAR, count($words)));
        $choices = [];
        foreach ($found as $i => $post) {
            $choices[] = ['ulid' => $post['ulid'], 'title' => $post['title'], 'near' => $i === 0 && $post['n'] >= $least];
        }

        return $choices;
    }

    /**
     * Those of $ulids that may be learned from now, in their order.
     *
     * @param  list<string>  $ulids
     * @return list<string>
     */
    public function still(User $user, string $locale, array $ulids): array
    {
        return array_keys($this->read($user, $locale, $ulids, 'e.ulid'));
    }

    /**
     * The beginning of each of those posts as plain text, PostVoice::SAMPLE_WORDS words of it at most.
     *
     * @param  list<string>  $ulids
     * @return list<string>
     */
    public function texts(User $user, string $locale, array $ulids): array
    {
        $texts = [];
        foreach ($this->read($user, $locale, $ulids, 'e.ulid, t.body') as $row) {
            $body = Cast::arr(json_decode(Cast::string($row['body'] ?? null), true));
            $texts[] = $this->source->read('post', '', '', Cast::arr($body['blocks'] ?? null), PostVoice::SAMPLE_WORDS)->body;
        }

        return array_values(array_filter($texts, static fn (string $text): bool => trim($text) !== ''));
    }

    /**
     * Those of $ulids (AiSiteVoice::SOURCES at most) that may be learned from now, in their order, by ulid: the words
     * of each, headings aside, when it came on the website (UTC, '' when unknown), and its first
     * PostVoice::SAMPLE_WORDS words.
     *
     * @param  list<string>  $ulids
     * @return array<string, Post>
     */
    public function posts(User $user, string $locale, array $ulids): array
    {
        return array_map($this->post(...), $this->read($user, $locale, $ulids, 'e.ulid, t.title, e.published_at, t.body', AiSiteVoice::SOURCES));
    }

    /**
     * Why those of $ulids (AiSiteVoice::SOURCES at most) that may not be learned from may not, by ulid: `unseen`, the
     * member may see no posts at all; `closed`, they may not open it where it is now; `deleted`, also for one this
     * website does not have; else `taken_off`. The title is '' unless the member sees that post in the list of posts, or, deleted, in its Trash.
     *
     * @param  list<string>  $ulids
     * @return array<string, Gone>
     */
    public function gone(User $user, string $locale, array $ulids): array
    {
        [$named, $names] = self::named('e.ulid', $ulids, AiSiteVoice::SOURCES);
        if ($names === []) {
            return [];
        }
        if (! $user->can('entries.view')) {
            return array_fill_keys($names, ['reason' => 'unseen', 'title' => '']);
        }
        $gone = array_fill_keys($names, ['reason' => 'deleted', 'title' => '']);
        $closed = $this->closed($user);
        $own = $this->own($user);
        foreach (DB::select(
            "{$closed['with']} select e.ulid, e.author_id, t.title, case when e.deleted_at is null then 0 else 1 end as deleted,
                case when exists (select 1 from entry_taxonomies filed where filed.site_id = e.site_id and filed.entry_id = e.id
                    and filed.position = 0 and filed.taxonomy_id = any (array(select id from closed)))".($own === [] ? '' : ' or not '.self::OWN)." then 1 else 0 end as shut
            from entries e left join entry_translations t on t.site_id = e.site_id and t.entry_id = e.id and t.locale = ?
            where e.site_id = ? and e.type = 'post' and {$named}",
            [...$closed['bindings'], ...$own, $locale, $this->site->id(), ...$names],
        ) as $row) {
            $row = (array) $row;
            $deleted = Cast::int($row['deleted'] ?? null) === 1;
            $reason = match (true) {
                Cast::int($row['shut'] ?? null) === 1 => 'closed',
                $deleted => 'deleted',
                default => 'taken_off',
            };
            // the Trash: everyone's for who may remove any post, their own for who may remove only theirs
            $seen = $reason !== 'closed' && (! $deleted || $user->can('entries.delete.any')
                || ($user->can('entries.delete.own') && Cast::int($row['author_id'] ?? null) === (int) $user->id));
            $gone[Cast::string($row['ulid'] ?? null)] = ['reason' => $reason, 'title' => $seen ? Cast::string($row['title'] ?? null) : ''];
        }

        return $gone;
    }

    /**
     * The posts to choose from, newest first: FOUND at most, and whether there are more. Each of the first WORDS words
     * of $query has to begin a word of the title. $after, the ulid of the last post shown: those that come after it.
     *
     * @return array{posts: list<Post>, more: bool}
     */
    public function search(User $user, string $locale, string $query, string $after = ''): array
    {
        $none = ['posts' => [], 'more' => false];
        $words = array_slice(SiteSearchWords::sequence($query), 0, self::WORDS);
        $open = $words === [] && trim($query) !== '' ? null : $this->open($user, $locale);
        if ($open === null) {
            return $none;
        }
        $site = $this->site->id();
        [$next, $from] = ['', []];
        if ($after !== '') {
            $last = array_values($this->read($user, $locale, [$after], 'e.ulid, e.id, e.published_at'))[0] ?? null;
            if ($last === null) {
                return $none;
            }
            [$next, $from] = ($last['published_at'] ?? null) === null
                ? [' and e.published_at is null and e.id < ?', [$last['id'] ?? 0]]
                : [' and (e.published_at < ?::timestamptz or (e.published_at = ?::timestamptz and e.id < ?) or e.published_at is null)',
                    [$last['published_at'], $last['published_at'], $last['id'] ?? 0]];
        }
        $counts = $this->counts($words, $site, $locale);
        if ($counts !== [] && min($counts) === 0) {
            return $none;
        }
        [$named, $names] = ['', []];
        if ($counts !== [] && ! SearchContext::walks($counts)) {
            [$range, $values] = WordRange::of('w.word', $words[SearchContext::rarest($counts)]);
            $named = " and e.id = any (array(select w.entry_id from entry_search_words w where w.site_id = ? and w.locale = ? and {$range} and w.weight = ?))";
            $names = [$site, $locale, ...$values, SiteSearchWords::TITLE];
        }
        [$titled, $holds] = ['', []];
        if ($words !== []) {
            // the post's own words are read once, by its id, however many are typed
            $all = [];
            foreach ($words as $word) {
                [$range, $values] = WordRange::of('w.word', $word);
                $all[] = "bool_or({$range})";
                $holds = [...$holds, ...$values];
            }
            $titled = ' where (select '.implode(' and ', $all).' from entry_search_words w where w.site_id = ? and w.entry_id = e.id and w.locale = ? and w.weight = ?)';
            $holds = [...$holds, $site, $locale, SiteSearchWords::TITLE];
        }
        $rows = DB::select(
            "{$open['with']} select e.ulid, e.title, e.published_at, e.body from (
                select e.id, e.ulid, e.published_at, t.title, t.body
                from entries e join entry_translations t on t.site_id = e.site_id and t.entry_id = e.id and t.locale = ?
                where e.site_id = ?{$named}{$next} and {$open['where']}
                order by e.published_at desc nulls last, e.id desc limit ?
            ) e{$titled}
            order by e.published_at desc nulls last, e.id desc limit ?",
            [...$open['closed'], $locale, $site, ...$names, ...$from, ...$open['own'], SearchContext::SCAN, ...$holds, self::FOUND + 1],
        );
        $posts = array_map(fn (mixed $row): array => $this->post((array) $row), array_slice(array_values($rows), 0, self::FOUND));

        return ['posts' => $posts, 'more' => count($rows) > self::FOUND];
    }

    /**
     * How many words of posts begin with each of $words, counted up to SearchContext::GATHER + 1.
     *
     * @param  list<string>  $words
     * @return list<int>
     */
    private function counts(array $words, int $site, string $locale): array
    {
        $select = [];
        $bindings = [];
        foreach ($words as $i => $word) {
            [$count, $values] = SearchContext::entryWordCount($word, $site, [$locale]);
            $select[] = "{$count} as w{$i}";
            $bindings = [...$bindings, ...$values];
        }
        $row = $select === [] ? [] : (array) DB::selectOne('select '.implode(', ', $select), $bindings);

        return array_map(static fn (int $i): int => Cast::int($row["w{$i}"] ?? 0), array_keys($words));
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @return Post
     */
    private function post(array $row): array
    {
        $blocks = Cast::arr(Cast::arr(json_decode(Cast::string($row['body'] ?? null), true))['blocks'] ?? null);
        $whole = $this->source->read('post', '', '', $blocks, PHP_INT_MAX)->body;

        return [
            'ulid' => Cast::string($row['ulid'] ?? null),
            'title' => Cast::string($row['title'] ?? null),
            'words' => trim($whole) === '' ? 0 : AiWordQuota::words([$whole]),
            'at' => Cast::string($row['published_at'] ?? null),
            'text' => $this->source->read('post', '', '', $blocks, PostVoice::SAMPLE_WORDS)->body,
        ];
    }

    /**
     * @param  list<string>  $ulids
     * @param  literal-string  $columns
     * @param  positive-int  $most
     * @return array<string, array<array-key, mixed>> by ulid, in the order asked
     */
    private function read(User $user, string $locale, array $ulids, string $columns, int $most = PostVoice::SAMPLES): array
    {
        [$named, $names] = self::named('e.ulid', $ulids, $most);
        $open = $names === [] ? null : $this->open($user, $locale);
        if ($open === null) {
            return [];
        }
        $found = [];
        foreach (DB::select(
            "{$open['with']} select {$columns} from entries e join entry_translations t on t.site_id = e.site_id and t.entry_id = e.id and t.locale = ?"
                ." where e.site_id = ? and {$named} and {$open['where']}",
            [...$open['closed'], $locale, $this->site->id(), ...$names, ...$open['own']],
        ) as $row) {
            $row = (array) $row;
            $found[Cast::string($row['ulid'] ?? null)] = $row;
        }

        $ordered = [];
        foreach ($names as $ulid) {
            if (isset($found[$ulid])) {
                $ordered[$ulid] = $found[$ulid];
            }
        }

        return $ordered;
    }

    /**
     * What every read asks: `with` names the categories closed to the member (closed()), `where` is the condition on
     * the post `e` and its text `t`; `closed` and `own` are their bindings. Null for a member who may see
     * no list of posts and for a language visitors cannot open. A post in no section is a plain post: `entries.view`
     * answers for it.
     *
     * @return array{with: string, closed: list<int|string>, where: string, own: list<int|string>}|null
     */
    private function open(User $user, string $locale): ?array
    {
        if (! $user->can('entries.view') || ! $this->locales->isPublic($locale)) {
            return null;
        }
        $closed = $this->closed($user);
        $own = $this->own($user);

        return [
            'with' => $closed['with'],
            'closed' => $closed['bindings'],
            'where' => self::LIVE." and t.status = 'published'".($own === [] ? '' : ' and '.self::OWN),
            'own' => $own,
        ];
    }

    /**
     * What OWN is asked with; empty for a member limited to no category.
     *
     * @return list<int|string>
     */
    private function own(User $user): array
    {
        $allowed = $this->scopes->allowedTaxonomyIds($user);

        return $allowed === null ? [] : [$this->site->id(), '{'.implode(',', $allowed).'}'];
    }

    /**
     * The categories closed to the member as `closed`: those of the sections, with what lies under them, the website's
     * tree read once as in SectionResolver::categoriesIn().
     *
     * @return array{with: string, bindings: list<int|string>}
     */
    private function closed(User $user): array
    {
        $prefixes = array_values(array_filter(
            array_unique(array_filter(array_column(ModuleCatalog::all(), 'permission_prefix'), is_string(...))),
            static fn (string $prefix): bool => $user->can($prefix.'.view'),
        ));
        $site = $this->site->id();

        return [
            'with' => 'with recursive tree as materialized (
                    select id, parent_id from taxonomies where site_id = ? and parent_id is not null
                ), closed (id) as (
                    select csc.taxonomy_id from content_sections cs
                        join content_section_categories csc on csc.site_id = cs.site_id and csc.content_section_id = cs.id
                        where cs.site_id = ? and (cs.key::text in (select jsonb_array_elements_text(?::jsonb))
                            or coalesce(nullif(cs.permission_prefix, \'\'), \'entries\') not in (select jsonb_array_elements_text(?::jsonb)))
                    union
                    select below.id from closed join tree below on below.parent_id = closed.id
                        where not exists (select 1 from content_section_categories own where own.site_id = ? and own.taxonomy_id = below.id)
                )',
            'bindings' => [
                $site, $site,
                json_encode([LegalDocumentSection::KEY, ...$this->plan->closedSections()], JSON_THROW_ON_ERROR),
                json_encode($prefixes, JSON_THROW_ON_ERROR),
                $site,
            ],
        ];
    }

    /**
     * «$column is one of $ulids», with the ulids that are any.
     *
     * @param  literal-string  $column
     * @param  list<string>  $ulids
     * @param  positive-int  $most
     * @return array{0: string, 1: list<string>}
     */
    private static function named(string $column, array $ulids, int $most = PostVoice::SAMPLES): array
    {
        $ulids = array_slice(array_values(array_unique(array_filter($ulids, Str::isUlid(...)))), 0, $most);

        return $ulids === [] ? ['false', []] : [$column.' in ('.implode(', ', array_fill(0, count($ulids), '?')).')', $ulids];
    }
}
