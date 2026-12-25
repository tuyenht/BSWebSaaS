<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Admin\Support\Entries\EntrySeoSource;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Ai\Writing\PostVoice;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\SiteSearchWords;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Entitlement\PlanWrites;
use App\Modules\Tenancy\Registry\ModuleCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The website's own posts the writer may learn a manner of writing from. Every read asks the same (open()): a
 * post on the website now and published in the language of the text, no legal document, in a section the plan gives
 * and the member may view, and inside the member's categories when they are limited to some; none for a member who
 * may not see the list of posts. A ulid the browser names that is not such a post, another website's included, is
 * left out without a word.
 *
 * near() is one statement and reads no body. What it weighs is bounded however many posts the website has: the
 * newest WINDOW, and for each of the topic's words the newest WINDOW with that word in their title
 * (entry_search_words). Every table names the website besides RLS. Runs in the website's context. Holds no state.
 *
 * @phpstan-type Choice array{ulid: string, title: string, near: bool}
 */
final readonly class AiVoiceSamples
{
    /** The most of the topic's words looked for. */
    private const int WORDS = 10;

    private const int WINDOW = 200;

    /** The words of the topic a title must share to be called near it; all of them when the topic has fewer. */
    private const int NEAR = 2;

    public function __construct(
        private CurrentSite $site,
        private CategoryScopes $scopes,
        private PlanWrites $plan,
        private EntrySeoSource $source,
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
        $open = $this->open($user);
        if ($open === null) {
            return [];
        }
        $site = $this->site->id();
        $words = array_slice(array_values(array_filter(SiteSearchWords::sequence($topic), static fn (string $word): bool => mb_strlen($word) > 1)), 0, self::WORDS);
        [$named, $names] = self::named('e.ulid', $ticked);
        [$kept, $keptNames] = self::named('k.ulid', $ticked);
        $rows = DB::select(
            'with hits as materialized (
                select h.entry_id as id, count(*) as n
                from jsonb_array_elements_text(?::jsonb) as needle (word)
                cross join lateral (
                    select w.entry_id from entry_search_words w
                    where w.site_id = ? and w.locale = ? and w.word = needle.word collate "C" and w.weight = ?
                    order by w.entry_id desc limit ?
                ) h
                group by h.entry_id order by count(*) desc, h.entry_id desc limit ?
            ), newest as materialized (
                select l.id from entries l where l.site_id = ? and l.type = \'post\' and l.deleted_at is null
                order by l.published_at desc nulls last, l.id desc limit ?
            )
            select e.ulid, t.title, coalesce(hits.n, 0) as n
            from entries e
            join entry_translations t on t.site_id = e.site_id and t.entry_id = e.id and t.locale = ?
            left join hits on hits.id = e.id
            where e.site_id = ? and e.id = any (array(
                select id from hits union select id from newest union select k.id from entries k where k.site_id = ? and '.$kept.'
            )) and e.ulid <> ? and '.$open[0].'
            order by case when '.$named.' then 0 else 1 end, coalesce(hits.n, 0) desc, e.published_at desc nulls last, e.id desc limit ?',
            [
                json_encode($words, JSON_THROW_ON_ERROR), $site, $locale, SiteSearchWords::TITLE, self::WINDOW, self::WINDOW,
                $site, self::WINDOW, $locale, $site, $site, ...$keptNames, $not ?? '', ...$open[1], ...$names, PostVoice::SAMPLES,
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
     * @param  list<string>  $ulids
     * @param  literal-string  $columns
     * @return array<string, array<array-key, mixed>> by ulid, in the order asked
     */
    private function read(User $user, string $locale, array $ulids, string $columns): array
    {
        [$named, $names] = self::named('e.ulid', $ulids);
        $open = $names === [] ? null : $this->open($user);
        if ($open === null) {
            return [];
        }
        $found = [];
        foreach (DB::select(
            "select {$columns} from entries e join entry_translations t on t.site_id = e.site_id and t.entry_id = e.id and t.locale = ?"
                ." where e.site_id = ? and {$named} and {$open[0]}",
            [$locale, $this->site->id(), ...$names, ...$open[1]],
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
     * The condition on the post `e` and its text `t`; null for a member who may see no list of posts. A post in no
     * section is a plain post: `entries.view` answers for it.
     *
     * @return array{0: string, 1: list<int|string>}|null
     */
    private function open(User $user): ?array
    {
        if (! $user->can('entries.view')) {
            return null;
        }
        $prefixes = array_values(array_filter(
            array_unique(array_filter(array_column(ModuleCatalog::all(), 'permission_prefix'), is_string(...))),
            static fn (string $prefix): bool => $user->can($prefix.'.view'),
        ));
        $site = $this->site->id();
        $sql = "e.type = 'post' and e.status = 'published' and e.deleted_at is null and (e.expires_at is null or e.expires_at > now()) and t.status = 'published'"
            // the categories of the sections that are closed to the member, with those under them (SectionResolver::categoriesIn())
            .' and not exists (select 1 from entry_taxonomies filed where filed.site_id = ? and filed.entry_id = e.id and filed.position = 0 and filed.taxonomy_id = any (array(
                with recursive held (id) as (
                    select csc.taxonomy_id from content_sections cs
                        join content_section_categories csc on csc.site_id = cs.site_id and csc.content_section_id = cs.id
                        where cs.site_id = ? and (cs.key::text in (select jsonb_array_elements_text(?::jsonb))
                            or coalesce(nullif(cs.permission_prefix, \'\'), \'entries\') not in (select jsonb_array_elements_text(?::jsonb)))
                    union
                    select c.id from held h join taxonomies c on c.site_id = ? and c.parent_id = h.id
                        where not exists (select 1 from content_section_categories o where o.site_id = c.site_id and o.taxonomy_id = c.id)
                ) select held.id from held)))';
        $bindings = [
            $site, $site,
            json_encode([LegalDocumentSection::KEY, ...$this->plan->closedSections()], JSON_THROW_ON_ERROR),
            json_encode($prefixes, JSON_THROW_ON_ERROR),
            $site,
        ];
        $allowed = $this->scopes->allowedTaxonomyIds($user);
        if ($allowed !== null) {
            $sql .= ' and exists (select 1 from entry_taxonomies own where own.site_id = ? and own.entry_id = e.id and own.position = 0 and own.taxonomy_id = any (?::bigint[]))';
            $bindings = [...$bindings, $site, '{'.implode(',', $allowed).'}'];
        }

        return [$sql, $bindings];
    }

    /**
     * «$column is one of $ulids», with the ulids that are any.
     *
     * @param  literal-string  $column
     * @param  list<string>  $ulids
     * @return array{0: string, 1: list<string>}
     */
    private static function named(string $column, array $ulids): array
    {
        $ulids = array_slice(array_values(array_unique(array_filter($ulids, Str::isUlid(...)))), 0, PostVoice::SAMPLES);

        return $ulids === [] ? ['false', []] : [$column.' in ('.implode(', ', array_fill(0, count($ulids), '?')).')', $ulids];
    }
}
