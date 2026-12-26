<?php

declare(strict_types=1);

use App\Modules\Admin\Jobs\LearnSiteVoice;
use App\Modules\Admin\Livewire\Account;
use App\Modules\Admin\Support\Ai\AiSiteVoice;
use App\Modules\Admin\Support\Ai\AiVoiceRuns;
use App\Modules\Admin\Support\Ai\AiVoiceSamples;
use App\Modules\Admin\Support\Ai\AiVoiceScreen;
use App\Modules\Admin\Support\Settings\DeleteWebsiteVoice;
use App\Modules\Admin\Support\Settings\LearnWebsiteVoice;
use App\Modules\Admin\Support\Settings\SettingsChangeRejected;
use App\Modules\Admin\Support\Settings\SetWebsiteVoice;
use App\Modules\Admin\Support\Settings\StopWebsiteVoiceLearning;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Notifications\Models\SiteNotification;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\AiUsageMeter;
use App\Modules\Shared\Ai\Writing\PostWriterException;
use App\Modules\Shared\Ai\Writing\PostWriterFailure;
use App\Modules\Shared\Ai\Writing\VoiceManner;
use App\Modules\Shared\Contracts\VoiceLearner;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * Learning a website's manner of writing from posts it names: choices of a closed list, made in the background, once
 * at a time. A run that was stopped, replaced or deleted writes nothing, whenever its answer comes; whatever fails
 * leaves the choices made before in use; and nobody learns from a post they could not open.
 */

/** A learner that keeps what it was asked; $during runs while it is being asked. */
final class SvlLearner implements VoiceLearner
{
    /** @var list<array{texts: list<string>, language: string, open: int}> */
    public array $asked = [];

    public ?Closure $during = null;

    /** @var list<VoiceManner>|PostWriterFailure */
    public array|PostWriterFailure $answer = [VoiceManner::ReaderAnhChi, VoiceManner::SentencesShort];

    public function learn(array $texts, string $language, ?AiUsageMeter $meter = null): array
    {
        $this->asked[] = ['texts' => $texts, 'language' => $language, 'open' => DB::transactionLevel()];
        if ($this->answer === PostWriterFailure::Off) {
            throw new PostWriterException(PostWriterFailure::Off);
        }
        $meter?->add(2_000, 100);
        if ($this->during !== null) {
            ($this->during)();
        }

        return $this->answer instanceof PostWriterFailure ? throw new PostWriterException($this->answer) : $this->answer;
    }
}

/** @param  list<string>  $can */
function svlMember(array $can = ['settings.manage', 'entries.view'], string $role = 'manager-svl', int $site = 1): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, $role, $can));
    app(TeamContext::class)->forget();

    return $user;
}

/**
 * One request, of $user when given: $do in website $site, nothing kept after it. $during a job (another process on a
 * server) what the job holds is left alone, so whatever the job remembers of before it still remembers.
 */
function svlOn(Closure $do, ?User $user = null, int $site = 1, bool $during = false): mixed
{
    try {
        return app(Tenancy::class)->enter($site, static function () use ($do, $user): mixed {
            $user === null ? auth()->logout() : test()->actingAs($user);

            return $do();
        });
    } finally {
        auth()->logout();
        if (! $during) {
            app(TeamContext::class)->forget();
            app()->forgetScopedInstances();
        }
    }
}

/** A post of $words words on website $site; the later one made is the newer. @param  array<string, mixed>  $entry */
function svlPost(string $title, int $words = 700, array $entry = [], int $site = 1, string $locale = 'vi'): string
{
    static $at = 0;
    $at++;

    return svlOn(static function () use ($title, $words, $entry, $locale, $at): string {
        $post = Entry::query()->create(['type' => 'post', 'status' => 'published', 'published_at' => now()->subYear()->addMinutes($at), 'meta' => [], ...$entry]);
        $post->translations()->create(['locale' => $locale, 'title' => $title, 'slug' => 'bai-'.Str::lower((string) Str::ulid()), 'status' => 'published',
            'body' => ['blocks' => [['type' => 'richtext', 'props' => ['paragraphs' => [trim(str_repeat('chữ ', $words))]]]]]]);

        return $post->ulid;
    }, site: $site);
}

/**
 * $many published posts of website 1, titled «Chọn thép u1» and on, each newer than the one before and than any of
 * svlPost(), their words with them: «giá» is a word of their short descriptions alone.
 */
function svlMany(int $many): void
{
    $admin = DB::connection('pgsql_admin');
    $admin->statement("insert into entries (ulid, site_id, type, status, published_at, created_at, updated_at)
        select lpad(g::text, 26, '0'), 1, 'post', 'published', now() - interval '30 days' + g * interval '1 second', now(), now() from generate_series(1, {$many}) g");
    $made = "from entries e where e.site_id = 1 and e.ulid like '0000000000%'";
    $admin->statement("insert into entry_translations (entry_id, site_id, locale, title, slug, status, created_at, updated_at)
        select e.id, 1, 'vi', 'Chọn thép u' || e.ulid::bigint, 'u' || e.ulid::bigint, 'published', now(), now() {$made}");
    foreach (["'chon', 1", "'thep', 1", "'u' || e.ulid::bigint, 1", "'gia', 3"] as $word) {
        $admin->statement("insert into entry_search_words (site_id, locale, entry_id, word, weight) select 1, 'vi', e.id, {$word} {$made}");
    }
    $admin->statement('analyze entries, entry_translations, entry_taxonomies, entry_search_words');   // as on a server
}

/** Another person's save of website 1, on a connection of its own, that holds the settings lock until it is rolled back. */
function svlRival(): Connection
{
    config(['database.connections.svl_rival' => config('database.connections.pgsql_admin')]);
    $rival = DB::connection('svl_rival');
    $rival->beginTransaction();
    $rival->select('select id from sites where id = 1 for no key update');

    return $rival;
}

/** @return array<string, mixed>|null the stored row, as it lies in the table */
function svlRow(int $site = 1): ?array
{
    $value = DB::connection('pgsql_admin')->table('site_settings')->where(['site_id' => $site, 'group_name' => AiSiteVoice::GROUP, 'key' => AiSiteVoice::KEY])->value('value');

    return $value === null ? null : (array) json_decode((string) $value, true);
}

/** @param  array<string, mixed>  $with */
function svlStore(array $with, int $site = 1): void
{
    svlOn(static fn () => SiteSetting::query()->updateOrCreate(['group_name' => AiSiteVoice::GROUP, 'key' => AiSiteVoice::KEY],
        ['value' => ['on' => true, 'notes' => [], 'from' => [], 'made_at' => null, 'made_by' => null, ...$with]]), site: $site);
}

/** @return array{at: string, posts: int, manner: list<string>} */
function svlOld(): array
{
    return ['at' => '2026-01-02T03:04:05+00:00', 'posts' => 2, 'manner' => [VoiceManner::ListsOften->value]];   // the order a stored value reads back in
}

/** @param  list<string>  $posts */
function svlLearn(User $user, array $posts): string
{
    return svlOn(static fn (): string => app(LearnWebsiteVoice::class)->handle($posts), $user);
}

/** The reason $do was refused for, '' when it was not. */
function svlRefusal(Closure $do): string
{
    try {
        $do();
    } catch (SettingsChangeRejected $e) {
        return $e->reason.($e->post === '' ? '' : ':'.$e->post);
    }

    return '';
}

function svlRun(LearnSiteVoice $job): void
{
    app()->forgetScopedInstances();
    app(TeamContext::class)->forget();
    app()->call([$job, 'handle']);
    app()->forgetScopedInstances();
}

/** The job queued last. */
function svlJob(): LearnSiteVoice
{
    return Queue::pushed(LearnSiteVoice::class)->last();
}

/** @return list<array{string, array<string, mixed>, int}> the notices, oldest first */
function svlTold(): array
{
    return DB::connection('pgsql_admin')->table('site_notifications')->orderBy('id')->get()
        ->map(static fn (object $notice): array => [$notice->kind, (array) json_decode($notice->data, true), (int) $notice->user_id])->all();
}

/** @return list<array{string, array<string, mixed>, int|null}> the audit lines of the voice, oldest first */
function svlLines(): array
{
    return DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'like', 'settings.ai_voice.%')->orderBy('id')->get()
        ->map(static fn (object $line): array => [Str::after($line->action, 'settings.ai_voice.'), (array) json_decode($line->meta ?? '[]', true), $line->actor_id === null ? null : (int) $line->actor_id])->all();
}

/** @return list<array{string, string, int, string|null}> task, status, units and code of every call recorded */
function svlLedger(): array
{
    return DB::connection('pgsql_admin')->table('ai_usage_events')->orderBy('id')->get()
        ->map(static fn (object $event): array => [$event->task, $event->status, (int) $event->units_charged, $event->error_code])->all();
}

/** @return list<int> what every call recorded cost, in micro-USD */
function svlCosts(): array
{
    return DB::connection('pgsql_admin')->table('ai_usage_events')->orderBy('id')->pluck('cost_micro_usd')->map(static fn (mixed $cost): int => (int) $cost)->all();
}

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    resetAiLedger();
    DB::connection('pgsql_admin')->statement('truncate site_notifications, audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    cache()->flush();
    app()->setLocale('vi');
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key', 'bs-ai.write_post.enabled' => true, 'bs-ai.learn_voice.enabled' => true]);
    aiWordsPlan(10_000);
    DB::connection('pgsql_admin')->table('site_features')->upsert(
        [['site_id' => 1, 'feature_key' => 'ai.write_post', 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]],
        ['site_id', 'feature_key'], ['value', 'updated_at'],
    );
    app()->forgetScopedInstances();
    Queue::fake();
    $this->learner = new SvlLearner;
    app()->instance(VoiceLearner::class, $this->learner);
    $this->user = svlMember();
});

it('learns from the posts named, for nothing, and tells the member who started it', function (): void {
    [$one, $two] = [svlPost('Bài một'), svlPost('Bài hai')];
    $run = svlLearn($this->user, [$one, $two]);
    expect(svlRow())->toMatchArray(['on' => true, 'notes' => [], 'from' => [$one, $two]])
        ->and(svlRow()['run'])->toMatchArray(['id' => $run, 'state' => 'learning', 'by' => $this->user->id])
        ->and($this->learner->asked)->toBe([])
        ->and([svlJob()->queue, svlJob()->run])->toBe(['ai', $run]);
    svlRun(svlJob());

    // the beginning of each post alone goes to the AI, in the website's language, with no transaction open
    expect($this->learner->asked)->toBe([['texts' => array_fill(0, 2, trim(str_repeat('chữ ', 400))), 'language' => 'vi', 'open' => 0]])
        ->and(svlRow()['learned'])->toMatchArray(['manner' => ['reader.anh_chi', 'sentences.short'], 'posts' => 2])
        ->and(svlRow())->not->toHaveKey('run')
        ->and(svlOn(fn (): ?array => app(AiSiteVoice::class)->current('vi')))->toBe(['on' => true, 'notes' => [], 'manner' => [VoiceManner::ReaderAnhChi, VoiceManner::SentencesShort]])
        ->and(svlLedger())->toBe([['write_post', 'ok', 0, null]])
        ->and((int) DB::connection('pgsql_admin')->table('ai_usage_holds')->count())->toBe(0)
        ->and(svlLines())->toBe([['learning_started', ['posts' => 2], $this->user->id], ['learned', ['posts' => 2, 'choices' => 2], $this->user->id]])
        ->and(svlTold())->toBe([['system.ai_voice_learned', ['count' => 2], $this->user->id]]);
});

it('gives a text in another language none of the words that are Vietnamese alone', function (): void {
    svlStore(['learned' => ['manner' => ['reader.anh_chi', 'sentences.short'], 'posts' => 1, 'at' => now()->toIso8601String()]]);

    expect(svlOn(fn (): ?array => app(AiSiteVoice::class)->current('en'))['manner'])->toBe([VoiceManner::SentencesShort]);
});

it('refuses posts it cannot learn from before any AI is asked, and counts no start for them', function (Closure $posts, string $reason): void {
    expect(svlRefusal(fn () => svlLearn($this->user, $posts())))->toBe($reason)
        ->and(svlRow())->toBeNull()
        ->and(Queue::pushed(LearnSiteVoice::class))->toBeEmpty()
        ->and(svlOn(fn (): int => app(AiVoiceRuns::class)->left()))->toBe(5);
})->with([
    'none' => [fn (): array => [], 'posts_none'],
    'six' => [fn (): array => array_map(static fn (): string => (string) Str::ulid(), range(1, 6)), 'posts_too_many'],
    'one that is not on the website' => [fn (): array => [svlPost('Bài đủ dài'), svlPost('Bài nháp', entry: ['status' => 'draft'])], 'post_gone'],
    'one of another website' => [fn (): array => [svlPost('Bài của nhà khác', site: 2)], 'post_gone'],
    'one in another language alone' => [fn (): array => [svlPost('English post', locale: 'en')], 'post_gone'],
    'no name of a post' => [fn (): array => ["1' or '1'='1"], 'post_gone'],
    'a list in the place of a name' => [fn (): array => [['a']], 'post_gone'],
    'one too short' => [fn (): array => [svlPost('Bài đủ dài'), svlPost('Bài ngắn', 599)], 'post_short:Bài ngắn'],
]);

it('takes a post of six hundred words', function (): void {
    svlLearn($this->user, [svlPost('Vừa đủ', 600)]);

    expect(svlRow()['run']['state'])->toBe('learning');
});

it('lets nobody without the right start, stop, save, delete or read', function (Closure $act): void {
    $post = svlPost('Bài một');
    $run = svlLearn($this->user, [$post]);
    $writer = svlMember(['entries.view', 'entries.create', 'entries.edit.any'], 'writer-svl');
    $was = svlRow();

    expect(fn () => svlOn(fn () => $act($run, $post), $writer))->toThrow(AuthorizationException::class)
        ->and(fn () => svlOn(fn () => $act($run, $post)))->toThrow(AuthorizationException::class)
        ->and(svlRow())->toBe($was);
})->with([
    'start' => [fn (string $run, string $post) => app(LearnWebsiteVoice::class)->handle([$post])],
    'stop' => [fn (string $run) => app(StopWebsiteVoiceLearning::class)->handle($run)],
    'save' => [fn () => app(SetWebsiteVoice::class)->handle(false, [], [])],
    'delete' => [fn () => app(DeleteWebsiteVoice::class)->handle()],
    'read' => [fn () => app(AiVoiceScreen::class)->state()],
    'look for posts' => [fn () => app(AiVoiceScreen::class)->posts()],
]);

it('learns nothing for a website without the writer or while learning is switched off, which may still delete', function (bool $plan, string $reason): void {
    $post = svlPost('Bài một');
    svlStore(['learned' => svlOld(), 'from' => [$post]]);
    $plan
        ? DB::connection('pgsql_admin')->table('site_features')->where('feature_key', 'ai.write_post')->update(['value' => 'false'])
        : config(['bs-ai.learn_voice.enabled' => false]);
    app()->forgetScopedInstances();
    expect(svlRefusal(fn () => svlLearn($this->user, [$post])))->toBe($reason);
    svlOn(fn () => app(DeleteWebsiteVoice::class)->handle(), $this->user);

    expect(svlRow())->toBeNull();
})->with(['no plan' => [true, 'plan'], 'switched off' => [false, 'off']]);

it('runs one learning at a time for a website, whatever another website does', function (): void {
    $post = svlPost('Bài một');
    svlLearn($this->user, [$post]);
    $was = svlRow();
    expect(svlRefusal(fn () => svlLearn($this->user, [$post])))->toBe('learning')
        ->and(svlRow())->toBe($was)
        ->and(Queue::pushed(LearnSiteVoice::class))->toHaveCount(1)
        ->and(svlOn(fn (): int => app(AiVoiceRuns::class)->left()))->toBe(4)
        ->and(svlOn(fn (): int => app(AiVoiceRuns::class)->left(), site: 2))->toBe(5)
        ->and(svlRow(2))->toBeNull();
});

it('starts nothing and counts nothing while the settings of the website are being saved', function (): void {
    $post = svlPost('Bài một');
    $other = DB::connection('pgsql_admin');
    $other->beginTransaction();
    try {
        $other->select('select id from sites where id = 1 for no key update');
        expect(svlRefusal(fn () => svlLearn($this->user, [$post])))->toBe('busy');
    } finally {
        $other->rollBack();
    }

    expect(svlRow())->toBeNull()
        ->and(Queue::pushed(LearnSiteVoice::class))->toBeEmpty()
        ->and(svlLines())->toBe([])
        ->and(svlOn(fn (): int => app(AiVoiceRuns::class)->left()))->toBe(5);
});

it('leaves no line of a start that was undone', function (): void {
    $post = svlPost('Bài một');
    $seen = [];
    $undone = function () use ($post, &$seen): never {
        app(LearnWebsiteVoice::class)->handle([$post]);
        $seen = [
            DB::table('site_settings')->where(['group_name' => 'ai', 'key' => 'voice'])->count(),
            DB::table('audit_logs')->where('action', 'settings.ai_voice.learning_started')->count(),
        ];
        throw new RuntimeException('undone');
    };

    expect(fn () => svlOn($undone, $this->user))->toThrow(RuntimeException::class, 'undone')
        ->and($seen)->toBe([1, 1])
        ->and(svlRow())->toBeNull()
        ->and(svlLines())->toBe([]);
});

it('starts nothing while the starts of the day cannot be counted', function (): void {
    $post = svlPost('Bài một');
    RateLimiter::shouldReceive('increment')->once()->andThrow(new RuntimeException('cache down'));
    RateLimiter::shouldReceive('attempts')->once()->andThrow(new RuntimeException('cache down'));

    expect(svlRefusal(fn () => svlLearn($this->user, [$post])))->toBe('busy')
        ->and(svlOn(fn (): int => app(AiVoiceRuns::class)->left()))->toBe(0)
        ->and(svlRow())->toBeNull()
        ->and(svlLines())->toBe([])
        ->and(Queue::pushed(LearnSiteVoice::class))->toBeEmpty();
});

it('names the support staff who started a learning for a member', function (): void {
    $staff = User::factory()->create(['name' => 'Staff support']);
    $post = svlPost('Bài một');
    svlOn(function () use ($staff, $post): void {
        request()->setLaravelSession(app('session')->driver());
        app(SupportSession::class)->start($staff, $this->user, 1, 'Kiểm tra', now()->addMinutes(30));
        app(LearnWebsiteVoice::class)->handle([$post]);
    }, $this->user);
    svlRun(svlJob());

    $lines = DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'like', 'settings.ai_voice.%')->orderBy('id')->get();
    expect($lines->pluck('action')->all())->toBe(['settings.ai_voice.learning_started', 'settings.ai_voice.learned'])
        ->and((int) $lines[0]->actor_id)->toBe($this->user->id)
        ->and((int) $lines[0]->impersonator_id)->toBe($staff->id)
        ->and($lines[0]->impersonator_label)->toBe('Staff support');
});

it('gives a manager who may not see the posts none to learn from', function (): void {
    $post = svlPost('Bài một');
    $manager = svlMember(['settings.manage', 'entries.edit.own'], 'settings-svl');
    svlOn(fn () => Entry::query()->where('ulid', $post)->firstOrFail()->forceFill(['author_id' => $manager->id])->save());

    expect(svlOn(fn (): array => app(AiVoiceScreen::class)->posts('bài'), $manager))->toBe(['posts' => [], 'more' => false])
        ->and(svlRefusal(fn () => svlLearn($manager, [$post])))->toBe('post_gone')
        ->and(svlRefusal(fn () => svlOn(fn () => app(SetWebsiteVoice::class)->handle(true, [], [$post]), $manager)))->toBe('post_gone')
        ->and(svlRow())->toBeNull();
});

it('starts five times a day, whatever time zone the website moves to, and gives none back for a stop or a delete', function (): void {
    $zone = static fn (string $tz) => svlOn(static fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'general', 'key' => 'timezone'], ['value' => ['tz' => $tz]]));
    $zone('Asia/Ho_Chi_Minh');
    $this->travelTo('2026-03-10 16:50:00');   // ten minutes before midnight in Vietnam
    $post = svlPost('Bài một');
    foreach (range(1, 5) as $turn) {
        $run = svlLearn($this->user, [$post]);
        svlOn(fn () => $turn % 2 === 0 ? app(DeleteWebsiteVoice::class)->handle() : app(StopWebsiteVoiceLearning::class)->handle($run), $this->user);
    }
    expect(svlOn(fn (): int => app(AiVoiceRuns::class)->left()))->toBe(0)
        ->and(svlRefusal(fn () => svlLearn($this->user, [$post])))->toBe('day_used')
        ->and(svlRow())->not->toHaveKey('run')
        ->and(Queue::pushed(LearnSiteVoice::class))->toHaveCount(5);
    $zone('Pacific/Auckland');   // the next day there already
    expect(svlRefusal(fn () => svlLearn($this->user, [$post])))->toBe('day_used');

    $this->travelTo('2026-03-10 17:01:00');
    svlLearn($this->user, [$post]);
    expect(svlOn(fn (): int => app(AiVoiceRuns::class)->left()))->toBe(4);
});

it('stops the run on the screen alone, and keeps the choices made before', function (): void {
    $post = svlPost('Bài một');
    svlStore(['learned' => svlOld(), 'from' => [$post]]);
    $first = svlLearn($this->user, [$post]);
    $stop = fn (string $run): bool => svlOn(fn (): bool => app(StopWebsiteVoiceLearning::class)->handle($run), $this->user);
    expect($stop($first))->toBeTrue()->and($stop($first))->toBeFalse();
    svlLearn($this->user, [$post]);
    expect($stop($first))->toBeFalse()
        ->and(svlRow()['run']['state'])->toBe('learning')
        ->and(svlRow()['learned'])->toBe(svlOld())
        ->and(svlLines())->toBe([['learning_started', ['posts' => 1], $this->user->id], ['learning_stopped', ['posts' => 1], $this->user->id], ['learning_started', ['posts' => 1], $this->user->id]])
        ->and(svlTold())->toBe([]);
});

it('writes nothing for a run that ended while the AI was asked, and records what the call cost', function (Closure $meanwhile, Closure $left): void {
    $post = svlPost('Bài một');
    svlStore(['learned' => svlOld(), 'from' => [$post]]);
    $run = svlLearn($this->user, [$post]);
    $job = svlJob();
    $seen = null;
    $this->learner->during = function () use ($meanwhile, $run, $post, &$seen): void {
        svlOn(fn () => $meanwhile($run, $post), $this->user, during: true);
        $seen = svlRow();
    };
    svlRun($job);

    expect(svlRow())->toBe($seen)
        ->and($left(svlRow()))->toBeTrue()
        ->and(svlLedger())->toBe([['write_post', 'skipped', 0, 'gone']])
        ->and(svlCosts()[0])->toBeGreaterThan(0)
        ->and(svlTold())->toBe([])
        ->and(array_column(svlLines(), 0))->not->toContain('learned')->not->toContain('learning_failed');
})->with([
    'stopped' => [fn (string $run) => app(StopWebsiteVoiceLearning::class)->handle($run), fn (?array $row): bool => $row['learned'] === svlOld() && ! isset($row['run'])],
    'stopped and started anew' => [function (string $run, string $post): void {
        app(StopWebsiteVoiceLearning::class)->handle($run);
        app(LearnWebsiteVoice::class)->handle([$post]);
    }, fn (?array $row): bool => $row['learned'] === svlOld() && $row['run']['state'] === 'learning'],
    'deleted' => [fn () => app(DeleteWebsiteVoice::class)->handle(), fn (?array $row): bool => $row === null],
    'saved without a source' => [fn () => app(SetWebsiteVoice::class)->handle(true, ['Câu ngắn.'], []), fn (?array $row): bool => ! isset($row['learned']) && ! isset($row['run'])],
]);

it('loses neither what a person saves during the call nor what it learned', function (): void {
    $post = svlPost('Bài một');
    svlLearn($this->user, [$post]);
    $this->learner->during = fn () => svlOn(fn () => app(SetWebsiteVoice::class)->handle(false, ['Câu ngắn.']), $this->user, during: true);
    svlRun(svlJob());

    expect(svlRow())->toMatchArray(['on' => false, 'notes' => ['Câu ngắn.'], 'from' => [$post], 'made_by' => $this->user->id])
        ->and(svlRow()['learned']['posts'])->toBe(1)
        ->and(svlRow())->not->toHaveKey('run')
        // switched off meanwhile: the bell does not say that AI writes so from now on
        ->and(svlTold())->toBe([['system.ai_voice_learned', ['count' => 1, 'sentence' => 'off'], $this->user->id]]);
});

it('says that a manner learned while switched off waits for the switch', function (string $locale, string $told): void {
    app()->setLocale($locale);
    $say = static fn (array $data): string => (new SiteNotification)->forceFill(['kind' => LearnSiteVoice::KIND, 'data' => $data])->summary();

    expect($say(['count' => 3, 'sentence' => 'off']))->toContain($told)->toContain('3')->not->toBe($say(['count' => 3]));
})->with([['vi', 'bật lên'], ['en', 'once you switch it on'], ['ja', 'オン'], ['zh', '开启后']]);

it('asks everything again before the call, and reads no post that may no longer be read', function (Closure $between, string $reason): void {
    [$one, $two] = [svlPost('Bài một'), svlPost('Bài hai')];
    svlStore(['learned' => svlOld(), 'from' => [$one, $two]]);
    svlLearn($this->user, [$one, $two]);
    $between($one, $two, $this->user);
    svlRun(svlJob());

    expect($this->learner->asked)->toBe([])
        ->and(svlLedger())->toBe([])
        ->and(svlRow()['run'])->toMatchArray(['state' => 'failed', 'reason' => $reason, 'post' => $reason === 'post_short' ? $two : ''])
        ->and(svlRow()['learned'])->toBe(svlOld())
        ->and(svlLines())->toBe([['learning_started', ['posts' => 2], $this->user->id], ['learning_failed', ['posts' => 2], $this->user->id]])
        // one who lost the right is told nothing of the settings
        ->and(svlTold())->toBe($reason === 'right' ? [] : [['system.ai_voice_learned', ['sentence' => 'failed'], $this->user->id]]);
})->with([
    'every post taken down' => [fn (string $one, string $two) => svlOn(fn () => Entry::query()->whereIn('ulid', [$one, $two])->get()->each->update(['status' => 'draft'])), 'post_gone'],
    'a post cut short' => [fn (string $one, string $two) => svlOn(fn () => EntryTranslation::query()->where('entry_id', Entry::query()->where('ulid', $two)->value('id'))->firstOrFail()
        ->update(['body' => ['blocks' => [['type' => 'richtext', 'props' => ['paragraphs' => ['Ngắn.']]]]]])), 'post_short'],
    'the right taken away' => [fn (string $one, string $two, User $user) => svlOn(fn () => $user->syncRoles([])), 'right'],
    'the plan closed' => [fn () => DB::connection('pgsql_admin')->table('site_features')->where('feature_key', 'ai.write_post')->update(['value' => 'false']), 'plan'],
    'switched off' => [fn () => config(['bs-ai.learn_voice.enabled' => false]), 'off'],
]);

it('learns from the posts that are left when one was taken down', function (): void {
    [$one, $two] = [svlPost('Bài một'), svlPost('Bài hai')];
    svlLearn($this->user, [$one, $two]);
    svlOn(fn () => Entry::query()->where('ulid', $one)->firstOrFail()->update(['status' => 'draft']));
    svlRun(svlJob());

    expect($this->learner->asked[0]['texts'])->toHaveCount(1)
        ->and(svlRow()['learned']['posts'])->toBe(1)
        ->and(svlRow()['from'])->toBe([$one, $two]);
});

it('keeps nothing of an answer when the right, the plan or the switch went away during the call', function (Closure $lost, string $reason): void {
    svlLearn($this->user, [svlPost('Bài một')]);
    $this->learner->during = fn () => svlOn(fn () => $lost($this->user), during: true);
    svlRun(svlJob());

    expect(svlRow())->not->toHaveKey('learned')
        ->and(svlRow()['run'])->toMatchArray(['state' => 'failed', 'reason' => $reason])
        ->and(svlLedger())->toBe([['write_post', 'skipped', 0, $reason]])
        ->and(svlCosts()[0])->toBeGreaterThan(0)
        ->and(svlTold())->toBe($reason === 'right' ? [] : [['system.ai_voice_learned', ['sentence' => 'failed'], $this->user->id]]);
})->with([
    'the right' => [fn (User $user) => $user->fresh()->syncRoles([]), 'right'],
    'the plan' => [fn () => DB::connection('pgsql_admin')->table('site_features')->where('feature_key', 'ai.write_post')->update(['value' => 'false']), 'plan'],
    'the switch' => [fn () => config(['bs-ai.learn_voice.enabled' => false]), 'off'],
]);

it('records the cost of a call whose choices could not be stored, and stores neither half', function (): void {
    svlLearn($this->user, [svlPost('Bài một')]);
    $admin = DB::connection('pgsql_admin');
    $admin->statement("alter table site_settings add constraint svl_none_learned check (not (group_name = 'ai' and jsonb_exists(value, 'learned')))");
    try {
        svlRun(svlJob());
    } finally {
        $admin->statement('alter table site_settings drop constraint svl_none_learned');
    }

    expect(svlRow())->not->toHaveKey('learned')
        ->and(svlRow()['run'])->toMatchArray(['state' => 'failed', 'reason' => 'fault'])
        ->and(svlLedger())->toBe([['write_post', 'failed', 0, 'not_stored']])
        ->and(svlCosts()[0])->toBeGreaterThan(0)
        ->and((int) $admin->table('ai_usage_holds')->count())->toBe(0)
        ->and(array_column(svlLines(), 0))->toBe(['learning_started', 'learning_failed'])
        ->and(svlTold())->toBe([['system.ai_voice_learned', ['sentence' => 'failed'], $this->user->id]]);
});

it('asks no AI while the settings are held by another save, and is put back', function (): void {
    svlLearn($this->user, [svlPost('Bài một')]);
    $rival = svlRival();
    try {
        svlRun(svlJob());
    } finally {
        $rival->rollBack();
        DB::purge('svl_rival');
    }
    expect($this->learner->asked)->toBe([])
        ->and(svlLedger())->toBe([])
        ->and(svlRow()['run'])->toMatchArray(['state' => 'learning'])->not->toHaveKey('asked')
        ->and(Queue::pushed(LearnSiteVoice::class))->toHaveCount(2)
        ->and(svlJob()->delay)->toBeGreaterThan(0);

    svlRun(svlJob());
    expect(svlRow()['learned']['posts'])->toBe(1)->and(svlLedger())->toBe([['write_post', 'ok', 0, null]]);
});

it('fails a run whose answer finds the settings held by another save, with its cost recorded and its slot free', function (): void {
    svlLearn($this->user, [svlPost('Bài một')]);
    $this->learner->during = fn () => svlOn(function (): void {
        // the server ends that save some seconds after the landing gave up: noting the failure waits for it
        svlRival()->statement("set local idle_in_transaction_session_timeout = '8s'");
    }, during: true);
    try {
        svlRun(svlJob());
    } finally {
        DB::purge('svl_rival');
    }

    expect(svlRow())->not->toHaveKey('learned')
        ->and(svlRow()['run'])->toMatchArray(['state' => 'failed', 'reason' => 'fault'])
        ->and(svlLedger())->toBe([['write_post', 'failed', 0, 'not_stored']])
        ->and(svlCosts()[0])->toBeGreaterThan(0)
        ->and((int) DB::connection('pgsql_admin')->table('ai_usage_holds')->count())->toBe(0)
        ->and(Queue::pushed(LearnSiteVoice::class))->toHaveCount(1)
        ->and(svlTold())->toBe([['system.ai_voice_learned', ['sentence' => 'failed'], $this->user->id]]);
    $slot = app(AiGateway::class)->acquire(AiTask::LearnVoice, 1, 'run:other');
    expect($slot)->not->toBeNull();
    $slot?->release();
});

it('keeps the choices made before when the call gives none, and pauses after repeated faults', function (PostWriterFailure $failure): void {
    $post = svlPost('Bài một');
    svlStore(['learned' => svlOld(), 'from' => [$post]]);
    $this->learner->answer = $failure;
    foreach (range(1, 5) as $turn) {
        svlLearn($this->user, [$post]);
        svlRun(svlJob());
        expect(svlRow()['run'])->toMatchArray(['state' => 'failed', 'reason' => 'answer']);
    }

    expect(svlRow()['learned'])->toBe(svlOld())
        ->and(svlLedger()[0])->toBe(['write_post', 'failed', 0, $failure->value])
        ->and(app(AiGateway::class)->pausedFor(AiTask::LearnVoice, 1))->toBeGreaterThan(0)
        ->and(app(AiGateway::class)->pausedFor(AiTask::WritePost, 1))->toBe(0)
        ->and((int) DB::connection('pgsql_admin')->table('ai_usage_holds')->count())->toBe(0);
})->with([PostWriterFailure::Unusable, PostWriterFailure::Provider]);

it('asks the AI once for a run, however often its job is handed out', function (): void {
    svlLearn($this->user, [svlPost('Bài một')]);
    $job = svlJob();
    svlRun($job);
    $was = svlRow();
    svlRun($job);
    svlOn(fn () => $job->failed());

    expect($this->learner->asked)->toHaveCount(1)
        ->and(svlRow())->toBe($was)
        ->and(svlTold())->toHaveCount(1)
        ->and(array_column(svlLines(), 0))->toBe(['learning_started', 'learned']);
});

it('does not ask again for a run whose worker died during the call', function (): void {
    svlLearn($this->user, [svlPost('Bài một')]);
    svlStore([...svlRow(), 'run' => [...svlRow()['run'], 'asked' => true]]);
    svlRun(svlJob());

    expect($this->learner->asked)->toBe([])
        ->and(svlRow()['run'])->toMatchArray(['state' => 'failed', 'reason' => 'fault']);
});

it('says a run failed when its worker died, whether the queue notices or not', function (): void {
    $post = svlPost('Bài một');
    svlLearn($this->user, [$post]);
    svlJob()->failed(new RuntimeException('killed'));
    expect(svlRow()['run'])->toMatchArray(['state' => 'failed', 'reason' => 'fault'])->and(svlTold())->toHaveCount(1);

    svlLearn($this->user, [$post]);
    $lost = svlJob();
    $this->travel(AiSiteVoice::RUN_SECONDS + 1)->seconds();
    expect(svlOn(fn (): array => app(AiVoiceScreen::class)->state(), $this->user))->toMatchArray(['state' => 'failed', 'reason' => 'fault']);
    $anew = svlLearn($this->user, [$post]);   // it stands in nobody's way
    svlRun($lost);

    expect($this->learner->asked)->toBe([])->and(svlRow()['run'])->toMatchArray(['id' => $anew, 'state' => 'learning']);
});

it('closes a run that ran out of time before its job was handed out, and tells the member once', function (): void {
    svlLearn($this->user, [svlPost('Bài một')]);
    $job = svlJob();
    $this->travel(AiSiteVoice::RUN_SECONDS + 1)->seconds();
    expect(svlRow()['run']['state'])->toBe('learning');
    svlRun($job);
    svlRun($job);
    svlOn(fn () => $job->failed());

    expect($this->learner->asked)->toBe([])
        ->and(svlRow()['run'])->toMatchArray(['state' => 'failed', 'reason' => 'fault'])
        ->and(svlLines())->toBe([['learning_started', ['posts' => 1], $this->user->id], ['learning_failed', ['posts' => 1], $this->user->id]])
        ->and(svlTold())->toBe([['system.ai_voice_learned', ['sentence' => 'failed'], $this->user->id]]);
});

it('stores nothing of a run that ran out of time during its call, and tells the member once', function (): void {
    svlLearn($this->user, [svlPost('Bài một')]);
    $this->learner->during = fn () => svlOn(fn () => $this->travel(AiSiteVoice::RUN_SECONDS + 1)->seconds(), during: true);
    svlRun(svlJob());

    expect(svlRow())->not->toHaveKey('learned')
        ->and(svlRow()['run'])->toMatchArray(['state' => 'failed', 'reason' => 'fault'])
        ->and(svlLedger())->toBe([['write_post', 'skipped', 0, 'gone']])
        ->and(svlTold())->toBe([['system.ai_voice_learned', ['sentence' => 'failed'], $this->user->id]]);
});

it('waits for its turn while every slot is taken, and gives up in the end', function (): void {
    svlLearn($this->user, [svlPost('Bài một')]);
    $slot = app(AiGateway::class)->acquire(AiTask::LearnVoice, 1, 'run:other');
    expect($slot)->not->toBeNull();
    svlRun(svlJob());
    expect(Queue::pushed(LearnSiteVoice::class))->toHaveCount(2)
        ->and(svlJob()->delay)->toBeGreaterThan(0)
        ->and(svlRow()['run']['state'])->toBe('learning');

    $slot?->release();
    $this->travel(LearnSiteVoice::WAIT_SECONDS)->seconds();
    $slot = app(AiGateway::class)->acquire(AiTask::LearnVoice, 1, 'run:other');
    svlRun(svlJob());
    $slot?->release();
    expect(Queue::pushed(LearnSiteVoice::class))->toHaveCount(2)
        ->and($this->learner->asked)->toBe([])
        ->and(svlRow()['run'])->toMatchArray(['state' => 'failed', 'reason' => 'busy']);
});

it('drops what was learned with the last source, and keeps it while one is left', function (): void {
    [$one, $two, $three] = [svlPost('Bài một'), svlPost('Bài hai'), svlPost('Bài ba')];
    svlStore(['learned' => svlOld(), 'from' => [$one, $two]]);
    $save = fn (?array $posts) => svlOn(fn () => app(SetWebsiteVoice::class)->handle(true, ['Câu ngắn.'], $posts), $this->user);
    $save([$one]);
    $save([$three]);
    $save(null);
    expect(svlRow())->toMatchArray(['from' => [$three], 'learned' => svlOld()]);
    $save([]);

    expect(svlRow())->toMatchArray(['from' => [], 'notes' => ['Câu ngắn.']])->not->toHaveKey('learned')
        ->and(Queue::pushed(LearnSiteVoice::class))->toBeEmpty()
        ->and(svlLines()[0])->toBe(['changed', ['on' => true, 'notes' => 1, 'posts' => 1], $this->user->id]);
});

it('saves no source that could not be learned from, and keeps one that was named before and went away', function (): void {
    [$gone, $short] = [svlPost('Bài gỡ xuống'), svlPost('Bài ngắn', 100)];
    svlStore(['from' => [$gone]]);
    svlOn(fn () => Entry::query()->where('ulid', $gone)->firstOrFail()->update(['status' => 'draft']));
    $save = fn (array $posts): string => svlRefusal(fn () => svlOn(fn () => app(SetWebsiteVoice::class)->handle(false, [], $posts), $this->user));

    expect($save([$gone, $short]))->toBe('post_short:Bài ngắn')
        ->and($save([$gone, svlPost('Bài của nhà khác', site: 2)]))->toBe('post_gone')
        ->and($save([$gone]))->toBe('')
        ->and(svlRow())->toMatchArray(['on' => false, 'from' => [$gone]]);
});

it('forgets a learning that failed once other posts are named', function (): void {
    [$one, $two] = [svlPost('Bài một'), svlPost('Bài hai')];
    svlStore(['from' => [$one], 'run' => ['id' => (string) Str::ulid(), 'state' => 'failed', 'at' => now()->toIso8601String(), 'by' => $this->user->id, 'posts' => [$one], 'reason' => 'answer']]);
    svlOn(fn () => app(SetWebsiteVoice::class)->handle(true, ['Câu ngắn.'], [$one]), $this->user);
    expect(svlRow())->toHaveKey('run');
    svlOn(fn () => app(SetWebsiteVoice::class)->handle(true, ['Câu ngắn.'], [$one, $two]), $this->user);

    expect(svlRow())->not->toHaveKey('run');
});

it('tells the screen how the manner stands', function (): void {
    $state = fn (): array => svlOn(fn (): array => app(AiVoiceScreen::class)->state(), $this->user);
    [$one, $short] = [svlPost('Bài một'), svlPost('Bài <b>ngắn</b>', 100)];
    expect($state())->toMatchArray(['state' => 'none', 'message' => '', 'sources' => [], 'learned' => null, 'left' => 5]);

    svlStore(['notes' => ['Câu ngắn.', 'Xưng «chúng tôi».']]);
    expect($state())->toMatchArray(['state' => 'on', 'message' => 'AI đang viết theo 2 ghi chú ở dưới.']);

    svlStore(['on' => false, 'from' => [$one], 'learned' => svlOld()]);
    expect($state()['state'])->toBe('off')->and($state()['learned']['posts'])->toBe(2)->and($state()['learned']['day'])->toContain('2026');

    svlStore(['from' => [$one, $short], 'learned' => svlOld(), 'run' => ['id' => 'R', 'state' => 'failed', 'at' => now()->toIso8601String(), 'by' => $this->user->id, 'posts' => [$one, $short], 'reason' => 'post_short', 'post' => $short]]);
    $failed = $state();
    expect($failed)->toMatchArray(['state' => 'failed', 'reason' => 'post_short', 'post' => 'Bài <b>ngắn</b>',
        'message' => 'Chưa học được: bài «Bài <b>ngắn</b>» quá ngắn để nhận ra giọng văn (dưới 600 chữ). Bỏ bài đó hoặc chọn bài dài hơn rồi bấm Học lại. Văn phong cũ vẫn đang dùng.'])
        ->and(array_column($failed['sources'], 'long'))->toBe([true, false])
        ->and($failed['sources'][0])->toMatchArray(['ulid' => $one, 'title' => 'Bài một', 'words' => 700, 'usable' => true]);

    // while it learns again, AI uses the former style only when that is switched on
    $run = ['id' => 'R', 'state' => 'learning', 'at' => now()->toIso8601String(), 'by' => $this->user->id, 'posts' => [$one]];
    svlStore(['from' => [$one], 'learned' => svlOld(), 'run' => $run]);
    expect($state()['message'])->toContain('AI vẫn dùng văn phong cũ');
    svlStore(['on' => false, 'from' => [$one], 'learned' => svlOld(), 'run' => $run]);
    expect($state())->toMatchArray(['state' => 'learning', 'on' => false])
        ->and($state()['message'])->toContain('AI viết theo giọng mặc định')->not->toContain('văn phong cũ');

    svlOn(fn () => Entry::query()->where('ulid', $one)->firstOrFail()->update(['status' => 'draft']));
    expect($state()['sources'][0])->toBe(['ulid' => $one, 'title' => 'Bài một', 'words' => 0, 'day' => '', 'usable' => false, 'long' => false, 'gone' => 'taken_off']);
});

it('has a sentence for every code in every language', function (string $locale): void {
    app()->setLocale($locale);
    foreach (['off', 'site', 'plan', 'note_too_long', 'notes_too_many', 'note_invalid', 'posts_none', 'posts_too_many', 'post_gone', 'post_short', 'learning', 'day_used', 'busy', 'paused', 'answer', 'right', 'fault'] as $code) {
        expect(AiVoiceScreen::sentence($code, 'Bài'))->not->toContain('admin.voice')->not->toContain('entries.write_ai')->not->toMatch('/:[a-z]/');
    }
    foreach (['started', 'stopped', 'saved', 'deleted'] as $act) {
        expect(AiVoiceScreen::done($act))->not->toContain('admin.voice');
    }
})->with(['vi', 'en', 'ja', 'zh']);

it('looks for posts by the beginning of the words of their title, of this website alone', function (): void {
    [$steel, $paint] = [svlPost('Chọn thép làm nhà xưởng'), svlPost('Chọn sơn', 100)];
    svlPost('Chọn thép của nhà khác', site: 2);
    svlPost('Chọn thép bản nháp', entry: ['status' => 'draft']);
    $find = fn (string $query, array $chosen = []): array => svlOn(fn (): array => app(AiVoiceScreen::class)->posts($query, $chosen), $this->user);

    expect(array_column($find('')['posts'], 'ulid'))->toBe([$paint, $steel])
        ->and(array_column($find('chọn thé')['posts'], 'ulid'))->toBe([$steel])
        ->and($find('không có')['posts'])->toBe([])
        ->and($find('%')['posts'])->toBe([])
        ->and(array_map(static fn (array $post): array => [$post['words'], $post['long'], $post['chosen']], $find('chọn', [$steel])['posts']))->toBe([[100, false, false], [700, true, true]])
        ->and($find('')['more'])->toBeFalse();
    foreach (range(1, AiVoiceSamples::FOUND) as $i) {
        svlPost('Bài thêm '.$i, 5);
    }
    expect($find('')['posts'])->toHaveCount(AiVoiceSamples::FOUND)->and($find('')['more'])->toBeTrue();
});

it('finds the newest post among thousands, by its whole title and by the beginning of a common word', function (): void {
    svlMany(2_500);
    $titles = fn (string $query): array => array_column(svlOn(fn (): array => app(AiVoiceScreen::class)->posts($query), $this->user)['posts'], 'title');
    $newest = array_map(static fn (int $i): string => 'Chọn thép u'.$i, range(2_500, 2_501 - AiVoiceSamples::FOUND));

    expect($titles('Chọn thép u2500'))->toBe(['Chọn thép u2500'])
        ->and($titles('th'))->toBe($newest)
        ->and($titles('thép ch'))->toBe($newest)
        ->and($titles(''))->toBe($newest)
        // a word no post has, and one of the short descriptions alone
        ->and($titles('chọn thép nhôm'))->toBe([])
        ->and($titles('giá'))->toBe([]);
});

it('finds an older post of the member\'s own categories behind any number of newer posts outside them', function (): void {
    [$mine, $foreign] = [svlPost('Thép của tôi'), svlPost('Thép mục khác')];
    [$own, $other] = svlOn(fn (): array => array_map(static fn (): int => Taxonomy::query()->create(['ulid' => (string) Str::ulid(), 'vocabulary' => 'post_cat', 'position' => 0])->id, range(1, 2)));
    svlOn(function () use ($mine, $foreign, $own, $other): void {
        Entry::query()->where('ulid', $mine)->firstOrFail()->assignCategories([$own]);
        Entry::query()->where('ulid', $foreign)->firstOrFail()->assignCategories([$other]);
    });
    svlMany(5_100);
    DB::connection('pgsql_admin')->table('member_category_scopes')->insert(['site_id' => 1, 'user_id' => $this->user->id, 'taxonomy_id' => $own]);
    $found = fn (string $query): array => array_column(svlOn(fn (): array => app(AiVoiceScreen::class)->posts($query), $this->user)['posts'], 'ulid');

    expect($found('th'))->toBe([$mine])->and($found('thép của'))->toBe([$mine])->and($found(''))->toBe([$mine]);
});

it('reads the posts in one statement and counts the words typed in another, however many there are', function (): void {
    $posts = array_map(static fn (int $i): string => svlPost('Bài '.$i), range(1, 5));
    $asked = fn (Closure $do): int => svlOn(function () use ($do): int {
        app(AiVoiceScreen::class)->state();   // rights and settings are remembered from here on
        DB::flushQueryLog();
        DB::enableQueryLog();
        $do(app(AiVoiceScreen::class));
        DB::disableQueryLog();

        return count(array_filter(DB::getQueryLog(), static fn (array $query): bool => preg_match('/entry_(translations|search_words)/', $query['query']) === 1));
    }, $this->user);
    svlStore(['from' => $posts]);

    expect($asked(static fn (AiVoiceScreen $screen) => $screen->state()))->toBe(1)
        ->and($asked(static fn (AiVoiceScreen $screen) => $screen->posts()))->toBe(1)
        ->and($asked(static fn (AiVoiceScreen $screen) => $screen->posts('bài một hai')))->toBe(1)   // no post has them all
        ->and($asked(static fn (AiVoiceScreen $screen) => $screen->posts('bài')))->toBe(2);
});

it('offers the choice of its notice only while the platform has the learning switched on', function (bool $on): void {
    config(['bs-ai.learn_voice.enabled' => $on]);

    svlOn(function () use ($on): void {
        $page = Livewire::test(Account::class)->set('tab', 'prefs');
        $label = __('admin.account.ntf_k_system_ai_voice_learned');
        $on ? $page->assertSee($label) : $page->assertDontSee($label);
        // the switch that is not offered cannot be set by a request made by hand either
        $page->call('setNotification', LearnSiteVoice::KIND, 'in_app', false);
        expect($this->user->fresh()?->preferences['notifications'][LearnSiteVoice::KIND] ?? null)->toBe($on ? ['in_app' => false] : null);
    }, $this->user);
})->with(['on' => true, 'off' => false]);
