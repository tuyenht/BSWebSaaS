<?php

declare(strict_types=1);

use App\Modules\Admin\Jobs\WritePostStep;
use App\Modules\Admin\Livewire\Entries\AiPostWriter;
use App\Modules\Admin\Support\Ai\AiSiteVoice;
use App\Modules\Admin\Support\Ai\AiVoiceSamples;
use App\Modules\Admin\Support\Settings\DeleteWebsiteVoice;
use App\Modules\Admin\Support\Settings\SettingsChangeRejected;
use App\Modules\Admin\Support\Settings\SetWebsiteVoice;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Ai\AiUsageMeter;
use App\Modules\Shared\Ai\Content\PostText;
use App\Modules\Shared\Ai\Writing\PostBlock;
use App\Modules\Shared\Ai\Writing\PostBlockKind;
use App\Modules\Shared\Ai\Writing\PostBrief;
use App\Modules\Shared\Ai\Writing\PostOutline;
use App\Modules\Shared\Ai\Writing\PostOutlineRow;
use App\Modules\Shared\Ai\Writing\PostVoice;
use App\Modules\Shared\Ai\Writing\VoiceManner;
use App\Modules\Shared\Ai\Writing\WrittenFinish;
use App\Modules\Shared\Ai\Writing\WrittenOutline;
use App\Modules\Shared\Ai\Writing\WrittenSection;
use App\Modules\Shared\Contracts\PostWriter;
use App\Modules\Shared\Support\SiteSearchWords;
use App\Modules\Storefront\EdgeCache\PurgeEdgeLine;
use App\Modules\Tenancy\Context\SiteSettings;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The manner of writing the post writer learns: from the website's own posts a person ticks for one post, and from
 * the notes the website keeps for all of them. What is learned from is asked of the server at every step, whatever
 * the browser names; the notes are the staff's, and no public page reads them.
 */

/** A writer that keeps what each step was told of the manner. */
final class AwvWriter implements PostWriter
{
    /** @var list<array{string, PostVoice|null}> */
    public array $told = [];

    /** @param  list<VoiceManner>  $manner  what the outline answers of the manner */
    public function __construct(private readonly array $manner = [VoiceManner::ReaderAnhChi, VoiceManner::SentencesShort]) {}

    public function outline(PostBrief $brief, ?AiUsageMeter $meter = null): WrittenOutline
    {
        $this->told[] = ['outline', $brief->voice];
        $meter?->add(1000, 500);

        return new WrittenOutline(new PostOutline([new PostOutlineRow('Vì sao', 'Vì sao?', [], 30), new PostOutlineRow('Cách chọn', 'Thế nào?', [], 30)]), [], $this->manner);
    }

    public function section(PostBrief $brief, PostOutline $outline, int $index, string $endOfPrevious = '', string $digest = '', string $replaced = '', ?AiUsageMeter $meter = null): WrittenSection
    {
        $this->told[] = ['section', $brief->voice];
        $meter?->add(1000, 500);

        return new WrittenSection([new PostBlock(PostBlockKind::Paragraph, 'Nội dung dòng '.$index)], []);
    }

    public function finish(PostBrief $brief, PostOutline $outline, string $digest, ?AiUsageMeter $meter = null): WrittenFinish
    {
        $this->told[] = ['finish', $brief->voice];

        return new WrittenFinish(['Một', 'Hai', 'Ba'], 'Mô tả ngắn');
    }
}

/** @param  list<string>  $can */
function awvMember(array $can = ['entries.view', 'entries.create', 'entries.edit.any'], string $role = 'editor-awv', int $site = 1): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, $role, $can));
    app(TeamContext::class)->forget();

    return $user;
}

/** One request: $do in website $site, nothing kept after it. */
function awvOn(Closure $do, int $site = 1): mixed
{
    try {
        return app(Tenancy::class)->enter($site, $do);
    } finally {
        app(TeamContext::class)->forget();
        app()->forgetScopedInstances();
    }
}

/** A post on website $site; the later one made is the newer. @param  array<string, mixed>  $entry  @param  array<string, mixed>  $text */
function awvPost(string $title, array $entry = [], array $text = [], ?int $category = null, int $site = 1, string $body = 'Chúng tôi viết câu ngắn.'): string
{
    static $at = 0;
    $at++;

    return awvOn(function () use ($title, $entry, $text, $category, $body, $at): string {
        $post = Entry::query()->create(['type' => 'post', 'status' => 'published', 'published_at' => now()->subYear()->addMinutes($at), 'meta' => [], ...$entry]);
        $post->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => 'bai-'.Str::lower((string) Str::ulid()), 'status' => 'published',
            'body' => ['blocks' => [['type' => 'richtext', 'props' => ['paragraphs' => [$body]]]]], ...$text]);
        if ($category !== null) {
            $post->assignCategories([$category]);
        }

        return $post->ulid;
    }, $site);
}

function awvCategory(?string $section = null, string $prefix = 'entries'): int
{
    return awvOn(function () use ($section, $prefix): int {
        $category = Taxonomy::query()->create(['ulid' => (string) Str::ulid(), 'vocabulary' => 'post_cat', 'position' => 0]);
        if ($section !== null) {
            ContentSection::query()->create(['key' => $section, 'label' => $section, 'entry_type' => 'post', 'taxonomy_id' => $category->id, 'permission_prefix' => $prefix, 'sort_order' => 2]);
        }

        return $category->id;
    });
}

/** @return list<string> the titles offered, in order */
function awvNear(User $user, string $topic = '', array $ticked = [], int $site = 1): array
{
    return awvOn(fn (): array => array_column(app(AiVoiceSamples::class)->near($user, 'vi', $topic, $ticked), 'title'), $site);
}

/** The panel with the brief on screen. */
function awvPanel(User $user, string $title = 'Chọn thép làm nhà xưởng'): Testable
{
    return awvOn(fn (): Testable => Livewire::actingAs($user)
        ->test(AiPostWriter::class, ['ulid' => null, 'locale' => 'vi', 'title' => $title, 'category' => null, 'filled' => []])
        ->call('open'));
}

/** Run the steps queued and not run yet. */
function awvWork(): void
{
    static $done = null;
    $done ??= new WeakMap;
    for ($ran = 0; $ran < 20; $ran++) {
        $next = Queue::pushed(WritePostStep::class)->first(fn (WritePostStep $job): bool => ! isset($done[$job]));
        if ($next === null) {
            return;
        }
        $done[$next] = true;
        app()->forgetScopedInstances();
        app()->call([$next, 'handle']);
        app()->forgetScopedInstances();
    }
}

/** @return array<string, mixed> a column of the stored draft */
function awvStored(string $column): array
{
    return (array) json_decode((string) DB::connection('pgsql_admin')->table('ai_post_drafts')->orderBy('id')->value($column), true);
}

/** @param  list<string>  $notes  @param  list<VoiceManner>  $learned */
function awvSiteVoice(array $notes, bool $on = true, int $site = 1, array $learned = []): void
{
    awvOn(fn () => SiteSetting::query()->updateOrCreate(['group_name' => AiSiteVoice::GROUP, 'key' => AiSiteVoice::KEY], ['value' => ['on' => $on, 'notes' => $notes, 'from' => [], 'made_at' => null, 'made_by' => null,
        ...($learned === [] ? [] : ['learned' => ['manner' => array_column($learned, 'value'), 'posts' => 3, 'at' => now()->toIso8601String()]])]]), $site);
}

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    resetAiLedger();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    cache()->flush();
    app()->setLocale('vi');
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key', 'bs-ai.write_post.enabled' => true]);
    aiWordsPlan(10_000);
    DB::connection('pgsql_admin')->table('site_features')->upsert(
        [['site_id' => 1, 'feature_key' => 'ai.write_post', 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]],
        ['site_id', 'feature_key'], ['value', 'updated_at'],
    );
    app()->forgetScopedInstances();
    Queue::fake();
    $this->writer = new AwvWriter;
    app()->instance(PostWriter::class, $this->writer);
    $this->user = awvMember();
});

it('offers only posts on the website now, in the language of the text', function (): void {
    awvPost('Bài đang đăng');
    awvPost('Bài nháp', ['status' => 'draft']);
    awvPost('Bài hẹn giờ', ['status' => 'scheduled']);
    awvPost('Bài đề ngày mai', ['published_at' => now()->addDay()]);
    awvPost('Bài không ngày', ['published_at' => null]);
    awvPost('Bài hết hạn', ['expires_at' => now()->subMinute()]);
    awvPost('Bài trong thùng rác', ['deleted_at' => now()]);
    awvPost('Bản dịch nháp', text: ['status' => 'draft']);
    awvPost('English post', text: ['locale' => 'en']);
    awvPost('Một trang', ['type' => 'page']);

    expect(awvNear($this->user))->toBe(['Bài đang đăng', 'Bài không ngày'])
        ->and(awvNear(awvMember(['entries.create'], 'writer-awv')))->toBe([]);
});

it('learns from no post dated ahead, though it was named', function (): void {
    [$ahead, $now] = [awvPost('Bài đề ngày mai', ['published_at' => now()->addDay()]), awvPost('Bài đang đăng')];

    expect(awvNear($this->user, 'Bài đề ngày mai', [$ahead]))->toBe(['Bài đang đăng'])
        ->and(awvOn(fn (): array => app(AiVoiceSamples::class)->still($this->user, 'vi', [$ahead, $now])))->toBe([$now])
        ->and(awvOn(fn (): array => app(AiVoiceSamples::class)->texts($this->user, 'vi', [$ahead])))->toBe([]);
});

it('learns from no post in a language that visitors cannot open yet', function (): void {
    $post = awvPost('English post', text: ['locale' => 'en']);
    $locale = static function (bool $public): void {
        DB::connection('pgsql_admin')->table('site_locales')->upsert(
            [['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => $public, 'created_at' => now(), 'updated_at' => now()]],
            ['site_id', 'locale'], ['is_public', 'updated_at'],
        );
        app()->forgetScopedInstances();
    };
    $read = fn (): array => awvOn(fn (): array => [
        array_column(app(AiVoiceSamples::class)->near($this->user, 'en', ''), 'title'),
        app(AiVoiceSamples::class)->still($this->user, 'en', [$post]),
        count(app(AiVoiceSamples::class)->texts($this->user, 'en', [$post])),
    ]);
    $locale(false);
    expect($read())->toBe([[], [], 0]);
    $locale(true);

    expect($read())->toBe([['English post'], [$post], 1]);
});

it('looks for the newest among the posts that may be offered, however many others are newer', function (): void {
    awvPost('Bài thường');
    $legal = awvCategory(LegalDocumentSection::KEY);
    // more than the window holds, all of them newer
    awvOn(function () use ($legal): void {
        $rows = static fn (string $status, int $from): array => array_map(static fn (int $i): array => ['site_id' => 1, 'ulid' => (string) Str::ulid(), 'type' => 'post', 'status' => $status,
            'published_at' => now()->subMinutes($i), 'meta' => '{}', 'created_at' => now(), 'updated_at' => now()], range($from, $from + 200));
        DB::table('entries')->insert([...$rows('draft', 1), ...$rows('published', 300)]);
        DB::statement("insert into entry_taxonomies (site_id, entry_id, taxonomy_id, position) select site_id, id, ?, 0 from entries where site_id = 1 and status = 'published' and published_at > now() - interval '1 day'", [$legal]);
    });

    expect(awvNear($this->user))->toBe(['Bài thường']);
});

it('looks for the newest no further than two thousand posts, along the posts list index', function (): void {
    $legal = awvCategory(LegalDocumentSection::KEY);
    awvPost('Bài thường');
    $closed = static function (int $from, int $to) use ($legal): void {
        awvOn(function () use ($from, $to, $legal): void {
            DB::insert("with made as (
                insert into entries (site_id, ulid, type, status, published_at, meta, created_at, updated_at)
                select 1, 'AWV'||lpad(i::text, 23, '0'), 'post', 'published', now() - i * interval '1 minute', '{}', now(), now() from generate_series(?::int, ?::int) i returning id
            ) insert into entry_taxonomies (site_id, entry_id, taxonomy_id, position) select 1, id, ?, 0 from made", [$from, $to, $legal]);
        });
    };
    $closed(1, 1999);
    expect(awvNear($this->user))->toBe(['Bài thường']);
    $closed(2000, 2000);
    expect(awvNear($this->user))->toBe([])
        // its title still finds it
        ->and(awvNear($this->user, 'Bài thường'))->toBe(['Bài thường']);

    $under = awvOn(function (): array {
        DB::enableQueryLog();
        app(AiVoiceSamples::class)->near($this->user, 'vi', '');
        $query = collect(DB::getQueryLog())->first(static fn (array $query): bool => str_contains($query['query'], 'newest as materialized'));
        DB::disableQueryLog();
        foreach (['seqscan', 'bitmapscan', 'sort'] as $way) {
            DB::statement("SET LOCAL enable_{$way} = off");
        }
        $plan = json_decode((string) array_values((array) DB::selectOne('EXPLAIN (FORMAT JSON) '.$query['query'], $query['bindings']))[0], true);
        $found = [];
        $walk = static function (array $node, string $parent) use (&$walk, &$found): void {
            if (($node['Index Name'] ?? '') === 'entries_post_published_idx') {
                $found[] = [$parent, $node['Scan Direction'] ?? '', str_contains($node['Filter'] ?? '', 'expires_at')];
            }
            // a Result that asks once which website it is reads no row by itself
            $gate = $node['Node Type'] === 'Result' && isset($node['One-Time Filter']) && ! isset($node['Filter']);
            foreach ($node['Plans'] ?? [] as $child) {
                $walk($child, $gate ? $parent : $node['Node Type']);
            }
        };
        $walk($plan[0]['Plan'], '');

        return $found;
    });
    // the limit stands right on the walk: nothing is asked of a post before it is counted
    expect($under)->toBe([['Limit', 'Backward', false]]);
});

it('looks for a word of the topic no further than the two thousand newest posts that hold it', function (): void {
    $legal = awvCategory(LegalDocumentSection::KEY);
    awvPost('Bài thường');
    // newer posts, closed to the member, that hold both words outside their title
    $holding = static function (int $from, int $to, string $words = 'Bài thường') use ($legal): void {
        awvOn(function () use ($from, $to, $words, $legal): void {
            DB::insert("with made as (
                insert into entries (site_id, ulid, type, status, published_at, meta, created_at, updated_at)
                select 1, 'AWH'||lpad(i::text, 23, '0'), 'post', 'published', now() - i * interval '1 minute', '{}', now(), now() from generate_series(?::int, ?::int) i returning id
            ), filed as (insert into entry_taxonomies (site_id, entry_id, taxonomy_id, position) select 1, id, ?, 0 from made)
            insert into entry_search_words (site_id, locale, word, entry_id, weight)
                select 1, 'vi', needle.word, made.id, ? from made cross join jsonb_array_elements_text(?::jsonb) as needle (word)",
                [$from, $to, $legal, SiteSearchWords::SUMMARY, json_encode(SiteSearchWords::sequence($words))]);
        });
    };
    $holding(1, 1999);
    $holding(0, 0, '');   // with it the post is past the newest by date too: only its words lead to it
    expect(awvNear($this->user, 'Bài thường'))->toBe(['Bài thường']);
    $holding(2000, 2000);
    expect(awvNear($this->user, 'Bài thường'))->toBe([]);
});

it('offers no legal document and no post of a section the member may not view', function (): void {
    awvPost('Bài thường');
    awvPost('Nghị định', category: awvCategory(LegalDocumentSection::KEY));
    $hidden = awvCategory('awv-hidden', 'forms');
    awvPost('Bài mục khác', category: $hidden);
    $below = awvOn(fn (): int => Taxonomy::query()->create(['ulid' => (string) Str::ulid(), 'vocabulary' => 'post_cat', 'position' => 0, 'parent_id' => $hidden])->id);
    awvPost('Bài mục con', category: $below);

    expect(awvNear($this->user))->toBe(['Bài thường'])
        ->and(awvNear(awvMember(['entries.view', 'forms.view'], 'reader-awv')))->toEqualCanonicalizing(['Bài thường', 'Bài mục khác', 'Bài mục con']);
});

it('offers no post of a section the plan closes, and learns from none ticked before it closed', function (): void {
    config(['tenancy.writes_by_plan' => true]);
    $plan = static function (bool $open): void {
        DB::connection('pgsql_admin')->table('site_features')->upsert(
            [['site_id' => 1, 'feature_key' => 'sections.news', 'value' => json_encode($open), 'created_at' => now(), 'updated_at' => now()]],
            ['site_id', 'feature_key'], ['value', 'updated_at'],
        );
        cache()->flush();
        app()->forgetScopedInstances();
    };
    $plan(true);
    $news = awvPost('Tin mới', category: awvCategory('news'));
    expect(awvNear($this->user))->toBe(['Tin mới']);
    $plan(false);

    expect(awvNear($this->user, ticked: [$news]))->toBe([])
        ->and(awvOn(fn (): array => app(AiVoiceSamples::class)->texts($this->user, 'vi', [$news])))->toBe([]);
});

it('offers a member limited to some categories only the posts in them, and reads no other for them', function (): void {
    [$mine, $other] = [awvCategory(), awvCategory()];
    $in = awvPost('Bài của tôi', category: $mine);
    $out = awvPost('Bài mục khác', category: $other);
    DB::connection('pgsql_admin')->table('member_category_scopes')->insert(['site_id' => 1, 'user_id' => $this->user->id, 'taxonomy_id' => $mine]);

    expect(awvNear($this->user, ticked: [$out]))->toBe(['Bài của tôi'])
        ->and(awvOn(fn (): array => app(AiVoiceSamples::class)->still($this->user, 'vi', [$out, $in])))->toBe([$in])
        ->and(awvOn(fn (): array => app(AiVoiceSamples::class)->texts($this->user, 'vi', [$out])))->toBe([]);
});

it('finds nothing under the ulid of another website\'s post', function (): void {
    $foreign = awvPost('Bài website khác', site: 2);
    $own = awvPost('Bài của mình');

    expect(awvNear($this->user, 'Bài website khác', [$foreign]))->toBe(['Bài của mình'])
        ->and(awvOn(fn (): array => app(AiVoiceSamples::class)->still($this->user, 'vi', [$foreign, $own])))->toBe([$own])
        ->and(awvOn(fn (): array => app(AiVoiceSamples::class)->texts($this->user, 'vi', [$foreign])))->toBe([]);

    // ticked by hand in the browser: the draft names it nowhere and the writer is given nothing of it
    $panel = awvPanel($this->user);
    awvOn(fn () => $panel->set('form.samples', [$foreign])->call('start', null)->assertSet('step', 'outline'));
    awvWork();
    expect(awvStored('brief'))->not->toHaveKey('samples')
        ->and($this->writer->told[0][1]?->samples)->toBe([]);
});

it('puts the nearest to the topic first and marks only that one, three at most, a ticked one always among them', function (): void {
    $old = awvPost('Tuyển thợ hàn');
    awvPost('Cách chọn thép tấm cho nhà xưởng');
    awvPost('Chọn sơn');
    awvPost('Khai trương');
    awvPost('Lịch nghỉ lễ');
    $near = awvOn(fn (): array => app(AiVoiceSamples::class)->near($this->user, 'vi', 'Chọn thép làm nhà xưởng'));

    expect($near)->toHaveCount(3)
        ->and($near[0]['title'])->toBe('Cách chọn thép tấm cho nhà xưởng')
        ->and(array_column($near, 'near'))->toBe([true, false, false])
        ->and(awvNear($this->user, 'Chọn thép làm nhà xưởng', [$old]))->toHaveCount(3)->toContain('Tuyển thợ hàn')->toContain('Cách chọn thép tấm cho nhà xưởng')
        // one word in common is no nearness
        ->and(awvOn(fn (): bool => app(AiVoiceSamples::class)->near($this->user, 'vi', 'Chọn máy lọc nước')[0]['near']))->toBeFalse();
});

it('reads the posts in one statement without their bodies, and only while the part that shows them is open', function (): void {
    foreach (range(1, 6) as $i) {
        awvPost("Bài số {$i}");
    }
    $asked = static function (Closure $do): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $do();
        DB::disableQueryLog();

        return array_values(array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $sql): bool => str_contains($sql, 'entry_search_words')));
    };
    $panel = null;
    expect($asked(function () use (&$panel): void {
        $panel = awvPanel($this->user);
    }))->toBe([]);
    $panel->assertDontSeeHtml('id="aw-voice"');

    $open = $asked(fn () => awvOn(fn () => $panel->set('more', true)->assertSeeHtml('id="aw-voice"')));
    expect($open)->toHaveCount(1)->and($open[0])->not->toContain('body');
    expect($asked(fn () => awvOn(fn () => $panel->call('choose', 'kind', 'seo')->assertDontSeeHtml('id="aw-voice"'))))->toBe([])
        // another kind brings them back; the panel shut, or its step past, asks for none
        ->and($asked(fn () => awvOn(fn () => $panel->call('choose', 'kind', 'blog')->assertSeeHtml('id="aw-voice"'))))->toHaveCount(1)
        ->and($asked(fn () => awvOn(fn () => $panel->call('shut'))))->toBe([]);
});

it('ticks the nearest by itself, and learns from what is ticked on screen alone', function (): void {
    $near = awvPost('Chọn thép tấm cho nhà xưởng <b>x</b>');
    $other = awvPost('Khai trương');
    $panel = awvPanel($this->user);
    awvOn(fn () => $panel->set('more', true)
        ->assertSet('nearest', $near)->assertSee(__('entries.write_ai.voice_near'))->assertDontSeeHtml('<b>x</b>')
        ->call('toggleSample', $other)->assertSet('form.samples', [$near, $other])
        ->call('toggleSample', $near)->assertSet('form.samples', [$other])
        ->call('start', null)->assertSet('step', 'outline'));

    expect(awvStored('brief')['samples'])->toBe([$other]);
});

it('learns from nothing the person was never shown', function (): void {
    awvPost('Chọn thép tấm cho nhà xưởng');
    $panel = awvPanel($this->user);
    awvOn(fn () => $panel->call('start', null)->assertSet('step', 'outline'));

    expect(awvStored('brief'))->not->toHaveKey('samples');
});

it('sends the posts with the outline alone, 400 words of each, and the manner found in them with the text, for the same price', function (): void {
    $post = awvPost('Chọn thép tấm cho nhà xưởng', body: str_repeat('chữ ', 900));
    $panel = awvPanel($this->user);
    awvOn(fn () => $panel->call('toggleSample', $post)->call('start', null)->assertSet('step', 'outline'));
    awvWork();
    expect($this->writer->told)->toHaveCount(1)
        ->and(PostText::words($this->writer->told[0][1]->samples[0]))->toBe(PostVoice::SAMPLE_WORDS)
        ->and($this->writer->told[0][1]->manner)->toBe([])
        ->and(awvStored('outline_written')['voice'])->toBe(['reader.anh_chi', 'sentences.short'])
        ->and((int) DB::connection('pgsql_admin')->table('ai_post_drafts')->value('words_charged'))->toBe(120);

    awvOn(fn () => $panel->call('poll')->call('write', $panel->get('seen')));
    awvWork();
    $after = array_slice($this->writer->told, 1);
    expect(array_column($after, 0))->toBe(['section', 'section', 'finish']);
    foreach ($after as [, $voice]) {
        expect($voice->samples)->toBe([])->and($voice->manner)->toBe([VoiceManner::ReaderAnhChi, VoiceManner::SentencesShort]);
    }
});

it('goes on with a draft whose stored manner is not one it knows, and tells the writer nothing of it', function (): void {
    $post = awvPost('Chọn thép tấm cho nhà xưởng');
    $panel = awvPanel($this->user);
    awvOn(fn () => $panel->call('toggleSample', $post)->call('start', null)->assertSet('step', 'outline'));
    awvWork();
    DB::connection('pgsql_admin')->table('ai_post_drafts')->update(['outline_written' => json_encode([...awvStored('outline_written'), 'voice' => ['Hay kể chuyện của chị Lan.', 'lists.often']])]);
    awvOn(fn () => $panel->call('poll')->call('write', $panel->get('seen')));
    awvWork();

    $after = array_slice($this->writer->told, 1);
    expect(array_column($after, 0))->toBe(['section', 'section', 'finish']);
    foreach ($after as [, $voice]) {
        expect($voice->manner)->toBe([VoiceManner::ListsOften])->and($voice->payload())->toBe([]);
    }
});

it('leaves out a post that left the website between the start and the step, and writes the outline all the same', function (): void {
    [$gone, $stays] = [awvPost('Bài gỡ xuống', body: 'Bài này đã gỡ.'), awvPost('Bài còn lại')];
    $panel = awvPanel($this->user);
    awvOn(fn () => $panel->call('toggleSample', $gone)->call('toggleSample', $stays)->call('start', null)->assertSet('step', 'outline'));
    expect(awvStored('brief')['samples'])->toBe([$gone, $stays]);
    awvOn(fn () => Entry::query()->where('ulid', $gone)->firstOrFail()->update(['status' => 'draft']));
    awvWork();

    expect($this->writer->told[0][1]->samples)->toBe(['Chúng tôi viết câu ngắn.'])
        ->and(awvStored('outline')['rows'])->toHaveCount(2);
});

it('uses the website\'s notes while they are on, unless the person leaves them out for this post', function (bool $on, bool $pressed, array $told): void {
    awvSiteVoice(['Xưng «chúng tôi».'], $on);
    awvSiteVoice(['Ghi chú của website khác.'], true, 2);
    $panel = awvPanel($this->user);
    awvOn(fn () => $panel->set('more', true)->assertSee('Văn phong của website')
        ->assertSee(__($on ? 'entries.write_ai.voice_site_on' : 'entries.write_ai.voice_site_off')));
    if ($pressed) {
        awvOn(fn () => $panel->call('toggleSiteVoice'));
    }
    awvOn(fn () => $panel->call('start', null)->assertSet('step', 'outline'));
    awvWork();

    expect($this->writer->told[0][1]->siteNotes)->toBe($told);
})->with([
    'on' => [true, false, ['Xưng «chúng tôi».']],
    'on, left out here' => [true, true, []],
    'off' => [false, false, []],
    'off, used here' => [false, true, ['Xưng «chúng tôi».']],
]);

it('uses what the website learned while its manner counts, without notes too', function (bool $on, bool $pressed, array $told): void {
    awvSiteVoice([], $on, learned: [VoiceManner::ReaderBan, VoiceManner::ListsOften]);
    awvSiteVoice([], true, 2, [VoiceManner::ListsSeldom]);
    $panel = awvPanel($this->user);
    awvOn(fn () => $panel->set('more', true)->assertSee('Văn phong của website'));
    if ($pressed) {
        awvOn(fn () => $panel->call('toggleSiteVoice'));
    }
    awvOn(fn () => $panel->call('start', null)->assertSet('step', 'outline'));
    awvWork();

    expect($this->writer->told[0][1]->siteManner)->toBe($told)->and($this->writer->told[0][1]->manner)->toBe([]);
})->with([
    'on' => [true, false, [VoiceManner::ReaderBan, VoiceManner::ListsOften]],
    'on, left out here' => [true, true, []],
    'off' => [false, false, []],
    'off, used here' => [false, true, [VoiceManner::ReaderBan, VoiceManner::ListsOften]],
]);

it('puts the manner of the post\'s own samples before what the website learned', function (): void {
    awvSiteVoice([], learned: [VoiceManner::ReaderBan, VoiceManner::ListsOften]);
    $panel = awvPanel($this->user);
    $sample = awvPost('Khai trương');
    awvOn(fn () => $panel->call('toggleSample', $sample)->call('start', null)->assertSet('step', 'outline'));
    awvWork();
    // while the samples are read, nothing else says how to write
    expect($this->writer->told[0][1]->samples)->toHaveCount(1)->and($this->writer->told[0][1]->siteManner)->toBe([]);
    awvOn(fn () => $panel->call('poll')->call('write', $panel->get('seen')));
    awvWork();

    // the samples settled how the reader is called and how long a sentence is; the rest is the website's
    foreach (array_slice($this->writer->told, 1) as [, $voice]) {
        expect($voice->manner)->toBe([VoiceManner::ReaderAnhChi, VoiceManner::SentencesShort])->and($voice->siteManner)->toBe([VoiceManner::ListsOften]);
    }
    expect(count($this->writer->told))->toBeGreaterThan(1);
});

it('takes a choice of what to learn from at the brief alone, from a signed-in person who may write', function (): void {
    awvSiteVoice(['Xưng «chúng tôi».']);
    $post = awvPost('Khai trương');
    $choice = static fn (Testable $panel): array => [$panel->get('form.samples'), $panel->get('form.site_voice')];

    // the outline is on screen
    $panel = awvPanel($this->user);
    awvOn(fn () => $panel->call('start', null)->assertSet('step', 'outline'));
    $was = $choice($panel);
    awvOn(fn () => $panel->call('toggleSample', $post)->call('toggleSiteVoice'));
    expect($choice($panel))->toBe($was);

    // no plan for the writer: nothing is read either
    DB::connection('pgsql_admin')->table('ai_post_drafts')->delete();
    DB::connection('pgsql_admin')->table('site_features')->where('feature_key', 'ai.write_post')->update(['value' => 'false']);
    $shut = awvPanel($this->user);
    expect($shut->get('refusal'))->not->toBe('');
    DB::flushQueryLog();
    DB::enableQueryLog();
    awvOn(fn () => $shut->call('toggleSample', $post)->call('toggleSiteVoice'));
    DB::disableQueryLog();
    expect($choice($shut))->toBe([null, null])
        ->and(array_filter(DB::getQueryLog(), static fn (array $query): bool => in_array(AiSiteVoice::KEY, $query['bindings'], true)))->toBe([]);

    awvOn(function () use ($shut): void {
        auth()->logout();
        $shut->call('toggleSiteVoice')->assertForbidden();
    });
});

it('draws no chip for a website without notes, and forgets deleted ones at the next step', function (): void {
    $panel = awvPanel($this->user);
    awvOn(fn () => $panel->set('more', true)->assertDontSee('Văn phong của website')->assertDontSeeHtml('id="aw-voice"'));
    awvSiteVoice(['Xưng «chúng tôi».']);
    awvOn(fn () => $panel->call('start', null)->assertSet('step', 'outline'));
    awvOn(fn () => SiteSetting::query()->where('group_name', AiSiteVoice::GROUP)->delete());
    awvWork();

    expect(awvStored('brief')['site_voice'])->toBeTrue()
        ->and($this->writer->told[0][1]->siteNotes)->toBe([]);
});

it('saves and deletes the website\'s notes for who may manage the settings alone, and leaves a line without their words', function (): void {
    $lines = static fn (): array => awvOn(fn (): array => AuditLog::query()->where('action', 'like', 'settings.ai_voice.%')->orderBy('id')->get()
        ->map(static fn (AuditLog $line): array => [$line->action, json_encode($line->getAttributes(), JSON_UNESCAPED_UNICODE)])->all());
    $as = function (User $user, Closure $do): void {
        awvOn(function () use ($user, $do): void {
            $this->actingAs($user);
            $do();
        });
    };
    expect(fn () => $as($this->user, fn () => app(SetWebsiteVoice::class)->handle(true, ['Câu ngắn.'])))->toThrow(AuthorizationException::class)
        ->and(fn () => $as($this->user, fn () => app(DeleteWebsiteVoice::class)->handle()))->toThrow(AuthorizationException::class);

    $manager = awvMember(['settings.manage'], 'manager-awv');
    $as($manager, fn () => app(SetWebsiteVoice::class)->handle(true, [' Câu  ngắn. ', '', 'Câu ngắn.']));
    expect(awvOn(fn (): ?array => app(AiSiteVoice::class)->current('vi')))->toBe(['on' => true, 'notes' => ['Câu ngắn.'], 'manner' => []])
        ->and(awvOn(fn (): ?array => app(AiSiteVoice::class)->current('vi'), 2))->toBeNull();
    $made = awvOn(fn (): array => SiteSetting::query()->where('group_name', 'ai')->firstOrFail()->value);

    $as($manager, fn () => app(SetWebsiteVoice::class)->handle(true, ['Câu ngắn.']));   // the same again
    $as($manager, fn () => app(SetWebsiteVoice::class)->handle(false, ['Câu ngắn.']));
    $off = awvOn(fn (): array => SiteSetting::query()->where('group_name', 'ai')->firstOrFail()->value);
    expect($off['on'])->toBeFalse()->and($off['made_at'])->toBe($made['made_at'])->and($off['made_by'])->toBe($manager->id);

    $as($manager, fn () => app(DeleteWebsiteVoice::class)->handle());
    $as($manager, fn () => app(DeleteWebsiteVoice::class)->handle());   // nothing left to delete
    expect(awvOn(fn (): bool => SiteSetting::query()->where('group_name', 'ai')->exists()))->toBeFalse()
        ->and(array_column($lines(), 0))->toBe(['settings.ai_voice.changed', 'settings.ai_voice.changed', 'settings.ai_voice.deleted'])
        ->and(implode('', array_column($lines(), 1)))->not->toContain('Câu ngắn');
});

it('purges nothing at the edge when the notes are saved, switched off or deleted', function (): void {
    $manager = awvMember(['settings.manage'], 'manager-awv');
    $edge = edgeCacheRecorder();
    awvOn(function () use ($manager): void {
        $this->actingAs($manager);
        app(SetWebsiteVoice::class)->handle(true, ['Câu ngắn.']);
        app(SetWebsiteVoice::class)->handle(false, ['Câu ngắn.']);
    });
    expect(awvOn(fn (): ?array => app(AiSiteVoice::class)->current('vi')))->toBe(['on' => false, 'notes' => ['Câu ngắn.'], 'manner' => []]);
    awvOn(function () use ($manager): void {
        $this->actingAs($manager);
        app(DeleteWebsiteVoice::class)->handle();
    });

    expect(awvOn(fn (): ?array => app(AiSiteVoice::class)->current('vi')))->toBeNull()
        ->and($edge->calls)->toBe([])
        ->and(Queue::pushed(PurgeEdgeLine::class))->toBeEmpty();

    // a settings write a visitor's page reads does ask for one
    awvOn(fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'seo', 'key' => 'config'], ['value' => ['template' => '%tieu-de%']]));
    expect(count($edge->calls) + Queue::pushed(PurgeEdgeLine::class)->count())->toBe(1);
});

it('saves no notes for a website that may not have AI write posts, and deletes them all the same', function (): void {
    awvSiteVoice(['Câu ngắn.']);
    DB::connection('pgsql_admin')->table('site_features')->where('feature_key', 'ai.write_post')->update(['value' => 'false']);
    app()->forgetScopedInstances();
    $manager = awvMember(['settings.manage'], 'manager-awv');
    $caught = null;
    awvOn(function () use ($manager, &$caught): void {
        $this->actingAs($manager);
        try {
            app(SetWebsiteVoice::class)->handle(true, ['Câu dài.']);
        } catch (SettingsChangeRejected $e) {
            $caught = $e->reason;
        }
    });
    expect($caught)->toBe('plan')
        ->and(awvOn(fn (): ?array => app(AiSiteVoice::class)->current('vi')))->toBe(['on' => true, 'notes' => ['Câu ngắn.'], 'manner' => []]);

    awvOn(function () use ($manager): void {
        $this->actingAs($manager);
        app(DeleteWebsiteVoice::class)->handle();
    });
    expect(awvOn(fn (): ?array => app(AiSiteVoice::class)->current('vi')))->toBeNull();
});

it('uses no stored note that holds what a note may not', function (): void {
    awvSiteVoice(['Mời đọc thêm ở https://example.com/a.', 'Câu ngắn.', 'Gọi 0912 345 678.']);
    expect(awvOn(fn (): ?array => app(AiSiteVoice::class)->current('vi')))->toBe(['on' => true, 'notes' => ['Câu ngắn.'], 'manner' => []]);
    awvSiteVoice(['Gọi 0912 345 678.']);

    expect(awvOn(fn (): ?array => app(AiSiteVoice::class)->current('vi')))->toBeNull();
});

it('saves ordinary notes of every language, whatever their words and capitals', function (): void {
    $notes = ['Viết theo giọng Hà Nội.', 'Use the Oxford comma.', 'お子様向けに書く。', '称呼客户先生/女士。'];
    $manager = awvMember(['settings.manage'], 'manager-awv');
    awvOn(function () use ($manager, $notes): void {
        $this->actingAs($manager);
        app(SetWebsiteVoice::class)->handle(true, $notes);
    });

    expect(awvOn(fn (): ?array => app(AiSiteVoice::class)->current('vi')))->toBe(['on' => true, 'notes' => $notes, 'manner' => []]);
});

it('refuses the whole save for a note over the limit, too many of them or one that holds what a note may not', function (array $notes, string $reason): void {
    $manager = awvMember(['settings.manage'], 'manager-awv');
    $caught = null;
    awvOn(function () use ($manager, $notes, &$caught): void {
        $this->actingAs($manager);
        try {
            app(SetWebsiteVoice::class)->handle(true, $notes);
        } catch (SettingsChangeRejected $e) {
            $caught = $e->reason;
        }
    });

    expect($caught)->toBe($reason)
        ->and(awvOn(fn (): ?array => app(AiSiteVoice::class)->current('vi')))->toBeNull();
})->with([
    'too long' => [[str_repeat('a', 121)], 'note_too_long'],
    'too many' => [array_map(static fn (int $i): string => 'câu ngắn '.str_repeat('a', $i), range(1, 11)), 'notes_too_many'],
    'HTML' => [['<b>Câu ngắn</b>'], 'note_invalid'],
    'no text' => [[['a']], 'note_invalid'],
    'a phone number' => [['Câu ngắn.', 'Kết bài: gọi 0912 345 678.'], 'note_invalid'],
    'a price' => [['Nhắc giá thép 15.000 đồng một ký.'], 'note_invalid'],
    'an e-mail' => [['Gửi thư về lienhe@example.com.'], 'note_invalid'],
    'a link' => [['Mời đọc thêm ở https://example.com/a.'], 'note_invalid'],
    'a numbered standard' => [['Đạt chứng nhận ISO 9001.'], 'note_invalid'],
    'an AI service' => [['Viết như ChatGPT.'], 'note_invalid'],
]);

it('keeps the website\'s notes out of what the public website reads its settings through', function (): void {
    awvSiteVoice(['Xưng «chúng tôi».']);

    expect(SiteSettings::READABLE_GROUPS)->not->toContain(AiSiteVoice::GROUP)
        ->and(fn () => awvOn(fn () => app(SiteSettings::class)->value(AiSiteVoice::GROUP, AiSiteVoice::KEY)))->toThrow(LogicException::class);
});
