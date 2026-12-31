<?php

use App\Modules\Admin\Jobs\EditTextStep;
use App\Modules\Admin\Models\AiPostDraft;
use App\Modules\Admin\Models\AiTextRun;
use App\Modules\Admin\Support\Ai\AiTextJob;
use App\Modules\Admin\Support\Ai\AiTextRuns;
use App\Modules\Admin\Support\Ai\AiTextSource;
use App\Modules\Admin\Support\Ai\AiTextSubject;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\EntryProseBody;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\AiTurns;
use App\Modules\Shared\Ai\AiUsageMeter;
use App\Modules\Shared\Ai\Editing\CallVerdict;
use App\Modules\Shared\Ai\Editing\CheckRequest;
use App\Modules\Shared\Ai\Editing\EditedPassage;
use App\Modules\Shared\Ai\Editing\EditedText;
use App\Modules\Shared\Ai\Editing\EditInstruction;
use App\Modules\Shared\Ai\Editing\EditPlace;
use App\Modules\Shared\Ai\Editing\EditRequest;
use App\Modules\Shared\Ai\Editing\PassageKind;
use App\Modules\Shared\Ai\Editing\TextEditorException;
use App\Modules\Shared\Ai\Editing\TextEditorFailure;
use App\Modules\Shared\Ai\Editing\TextVerdict;
use App\Modules\Shared\Ai\Writing\PostBlock;
use App\Modules\Shared\Ai\Writing\PostBlockKind;
use App\Modules\Shared\Contracts\TextEditor;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Workflow\Actions\InstantiateWorkflow;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/*
 * What AI does in the background to a text that is there already (AiTextRuns, EditTextStep, ai_text_runs): one
 * part per job, charged with the texts it stores and never apart from them; a run is one person's on one
 * website; a job of an older run, or one run twice, stores nothing; a part that fails fails alone. The editor is
 * a fake behind the contract and the jobs are run by hand, in the order they were queued.
 */

/** Answers every passage asked for with «mới N» ($words times); says what it was asked and whether a transaction was open. */
final class AtrEditor implements TextEditor
{
    /** @var list<string> */
    public array $asked = [];

    /** @var list<int> */
    public array $levels = [];

    public ?Closure $during = null;

    public ?Closure $answer = null;

    public int $words = 1;

    public function edit(EditRequest $request, ?AiUsageMeter $meter = null): EditedText
    {
        $this->called($request->instruction->value, $meter);
        if ($this->answer !== null) {
            return ($this->answer)($request);
        }
        $place = $request->instruction->place();
        $kind = $request->instruction === EditInstruction::Headings ? PassageKind::Heading : PassageKind::Text;

        return new EditedText(array_values(array_map(
            fn (int $n): EditedPassage => new EditedPassage($n, $place, $place === EditPlace::Instead ? $request->asked()[$n]->kind : $kind, trim(str_repeat("mới{$n} ", $this->words))),
            array_keys($request->asked()),
        )));
    }

    public function check(CheckRequest $request, ?AiUsageMeter $meter = null): TextVerdict
    {
        $this->called('check', $meter);

        return new TextVerdict([1], [2], CallVerdict::General, 3);
    }

    private function called(string $what, ?AiUsageMeter $meter): void
    {
        $this->asked[] = $what;
        $this->levels[] = DB::transactionLevel();
        $meter?->add(1000, 500);
        if ($this->during !== null) {
            ($this->during)($what);
        }
    }
}

/** An opening of four words, a heading, two paragraphs of three words each. */
const ATR_HTML = '<p>mở bài cũ nhé</p><h2>Mục một</h2><p>đoạn hai cũ</p><p>đoạn ba cũ</p>';

/** @param  list<string>  $can */
function atxrMember(int $site = 1, array $can = ['entries.view', 'entries.create', 'entries.edit.any']): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'editor-atr-'.count($can), $can));
    app(TeamContext::class)->forget();

    return $user;
}

function atxrOn(Closure $do, int $site = 1): mixed
{
    try {
        return app(Tenancy::class)->enter($site, fn (): mixed => $do(app(AiTextRuns::class)));
    } finally {
        app(TeamContext::class)->forget();
    }
}

/** Give or take a feature, seen by whoever reads it anew: for use while a job runs. */
function atxrFeature(bool $on, int $site = 1, string $key = 'ai.write_post'): void
{
    DB::connection('pgsql_admin')->table('site_features')->upsert(
        [['site_id' => $site, 'feature_key' => $key, 'value' => json_encode($on), 'created_at' => now(), 'updated_at' => now()]],
        ['site_id', 'feature_key'], ['value', 'updated_at'],
    );
}

function atxrSwitch(bool $on, int $site = 1, string $key = 'ai.write_post'): void
{
    atxrFeature($on, $site, $key);
    app()->forgetScopedInstances();
}

/** File the post in a new category that the section $key is made of. */
function atxrFile(int $entry, string $key): void
{
    app(Tenancy::class)->enter(1, function () use ($entry, $key): void {
        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        ContentSection::query()->create(['key' => $key, 'label' => 'Mục', 'entry_type' => 'post', 'taxonomy_id' => $category->id, 'permission_prefix' => 'entries', 'sort_order' => 1]);
        Entry::query()->findOrFail($entry)->assignCategories([$category->id]);
    });
}

/** A draft of the panel of the person, for the post, with one paragraph under one heading. */
function atxrDraft(User $user, int $entry): AiPostDraft
{
    return app(Tenancy::class)->enter(1, function () use ($user, $entry): AiPostDraft {
        $draft = new AiPostDraft(['ulid' => (string) Str::ulid(), 'site_id' => 1, 'user_id' => $user->id, 'entry_id' => $entry, 'locale' => 'vi']);
        $draft->put(['status' => 'done', 'step' => 'finish', 'brief' => []]);

        return $draft;
    });
}

/** Start an edit of the whole text of the draft, as its panel holds it. */
function atxrStartDraft(User $user, AiPostDraft $draft, mixed $saw = null): array
{
    $rows = [['heading' => 'Mục một', 'blocks' => [new PostBlock(PostBlockKind::Paragraph, text: 'đoạn hai cũ')]]];

    return atxrOn(fn (AiTextRuns $d): array => $d->start($user, AiTextSubject::draft($draft->id, $draft->ulid, 'vi'), AiTextSource::draft($rows), [new AiTextJob(EditInstruction::Polish)], $saw));
}

/** The jobs queued for the run $id, the newest last. @return list<EditTextStep> */
function atxrQueued(int $id): array
{
    return Queue::pushed(EditTextStep::class)->filter(static fn (EditTextStep $job): bool => $job->runId === $id)->values()->all();
}

function atxrEntry(int $site = 1, string $type = 'post'): int
{
    return app(Tenancy::class)->enter($site, fn (): int => Entry::query()->create(['type' => $type, 'status' => 'draft', 'meta' => []])->id);
}

function atxrJob(EditTextStep $job): void
{
    app()->forgetScopedInstances();
    app()->call([$job, 'handle']);
    app()->forgetScopedInstances();
}

/** Run the jobs queued and not run yet, the ones they queue too, at most $most of them; how many ran. */
function atxrWork(int $most = 50): int
{
    static $done = null;
    $done ??= new WeakMap;
    for ($ran = 0; $ran < $most; $ran++) {
        $next = Queue::pushed(EditTextStep::class)->first(fn (EditTextStep $job): bool => ! isset($done[$job]));
        if ($next === null) {
            break;
        }
        $done[$next] = true;
        atxrJob($next);
    }

    return $ran;
}

/** Start the jobs of $what over the text; the answer of the door. */
function atxrStart(User $user, int $entry, array $what = [EditInstruction::Intro, EditInstruction::Polish], mixed $saw = null, string $html = ATR_HTML, int $site = 1): array
{
    $jobs = array_map(static fn (EditInstruction $one): AiTextJob => new AiTextJob($one, words: $one->needsWords() ? 40 : 0), $what);

    return atxrOn(fn (AiTextRuns $d): array => $d->start($user, AiTextSubject::entry($entry, 'vi'), AiTextSource::written($html), $jobs, $saw), $site);
}

function atxrView(User $user, int $entry, string $kind = 'edit'): ?array
{
    return atxrOn(fn (AiTextRuns $d): ?array => $d->open($user, AiTextSubject::entry($entry, 'vi'), $kind));
}

function atxrTake(User $user, array $view, string $html): array
{
    return atxrOn(fn (AiTextRuns $d): array => $d->take($user, $view['ulid'], $view['run'], AiTextSource::written($html)));
}

function atxrRow(): ?stdClass
{
    return DB::connection('pgsql_admin')->table('ai_text_runs')->orderBy('id')->first();
}

function atxrUsed(): int
{
    return (int) DB::connection('pgsql_admin')->table('ai_usage_monthly')->sum('words_used');
}

/** @return list<string> every call recorded: «task status words error» */
function atxrEvents(): array
{
    return DB::connection('pgsql_admin')->table('ai_usage_events')->orderBy('id')->get()
        ->map(fn (stdClass $e): string => trim("{$e->task} {$e->status} {$e->units_charged} {$e->error_code}"))->all();
}

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    resetAiLedger();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    cache()->flush();
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key', 'bs-ai.rewrite.enabled' => true, 'bs-ai.check.enabled' => true]);
    aiWordsPlan(10_000);
    atxrSwitch(true);
    Queue::fake();
    $this->editor = new AtrEditor;
    app()->instance(TextEditor::class, $this->editor);
    $this->user = atxrMember();
    $this->entry = atxrEntry();
});

it('runs its jobs part by part, charges what it stores, and asks with no transaction open', function (): void {
    $price = atxrOn(fn (AiTextRuns $d): array => $d->price(AiTextSource::written(ATR_HTML), [new AiTextJob(EditInstruction::Intro), new AiTextJob(EditInstruction::Polish)], 'vi'));
    $view = atxrStart($this->user, $this->entry)['run'];
    // 4 words of opening, then 2 + 3 + 3, six AI words each
    expect($price)->toBe(['most' => 72, 'jobs' => ['intro' => 24, 'polish' => 48], 'why' => [], 'too_long' => []])
        ->and($view)->toMatchArray(['status' => 'queued', 'most' => 72, 'words_charged' => 0, 'changes' => []]);
    atxrWork();
    $view = atxrView($this->user, $this->entry);

    expect($view)->toMatchArray(['status' => 'done', 'error' => '', 'words_charged' => 24])
        ->and(array_column($view['jobs'], 'charged', 'key'))->toBe(['intro' => 6, 'polish' => 18])
        ->and(array_map(null, array_column($view['changes'], 'was'), array_column($view['changes'], 'now')))->toBe([['mở bài cũ nhé', 'mới1'], ['Mục một', 'mới2'], ['đoạn hai cũ', 'mới3'], ['đoạn ba cũ', 'mới4']])
        ->and(atxrUsed())->toBe(24)->and(atxrRow()->words_charged)->toBe(24)
        ->and(atxrEvents())->toBe(['rewrite ok 6', 'rewrite ok 18'])
        ->and(array_unique($this->editor->levels))->toBe([0])
        ->and(json_encode($view))->not->toContain('"id"')->not->toContain('site_id');
});

it('never charges more than was held, whatever comes back', function (): void {
    $this->editor->words = 50;
    atxrStart($this->user, $this->entry, [EditInstruction::Intro]);
    atxrWork();

    expect(atxrUsed())->toBe(24)->and(atxrView($this->user, $this->entry)['words_charged'])->toBe(24);
});

it('keeps another website and another person out of a run', function (): void {
    $view = atxrStart($this->user, $this->entry)['run'];
    $other = atxrMember();
    $away = atxrMember(2);
    $press = fn (User $who, int $site): array => atxrOn(fn (AiTextRuns $d): array => $d->stop($who, $view['ulid'], $view['run']), $site);

    expect(atxrView($other, $this->entry))->toBeNull()
        ->and($press($other, 1))->toMatchArray(['ok' => false, 'code' => 'changed', 'run' => null])
        ->and($press($away, 2))->toMatchArray(['ok' => false, 'code' => 'changed', 'run' => null])
        ->and(app(Tenancy::class)->enter(2, fn (): int => AiTextRun::query()->count()))->toBe(0)
        // the database alone, past the model's scope
        ->and(app(Tenancy::class)->enter(2, fn (): int => DB::table('ai_text_runs')->count()))->toBe(0)
        ->and(atxrRow()->status)->toBe('queued');
    expect(fn () => app(Tenancy::class)->enter(2, fn () => DB::table('ai_text_runs')->insert([
        'ulid' => (string) Str::ulid(), 'site_id' => 1, 'user_id' => $away->id, 'locale' => 'vi', 'kind' => 'edit', 'status' => 'done', 'source' => '{}', 'jobs' => '[]', 'expires_at' => now(),
    ])))->toThrow(QueryException::class, 'row-level security');
});

it('starts, stores and charges once for a double press and a job handed out twice', function (): void {
    expect(atxrStart($this->user, $this->entry, [EditInstruction::Intro])['ok'])->toBeTrue()
        ->and(atxrStart($this->user, $this->entry, [EditInstruction::Intro]))->toMatchArray(['ok' => false, 'code' => 'one'])
        ->and(atxrStart($this->user, atxrEntry(), [EditInstruction::Intro])['code'])->toBe('one');
    $job = Queue::pushed(EditTextStep::class)->first();
    // the second worker comes while the first one's call is under way: it finds no slot and is put back
    $this->editor->during = function () use ($job): void {
        $this->editor->during = null;
        app()->call([$job, 'handle']);
    };
    atxrWork();
    atxrJob($job);

    expect($this->editor->asked)->toBe(['intro'])->and(atxrUsed())->toBe(6)
        ->and(count(json_decode(atxrRow()->results, true)))->toBe(1);
});

it('starts over no run but the one the person saw', function (): void {
    atxrStart($this->user, $this->entry, [EditInstruction::Intro]);
    $queued = atxrView($this->user, $this->entry);
    atxrWork();
    $done = atxrView($this->user, $this->entry);

    expect(atxrStart($this->user, $this->entry, [EditInstruction::Intro], AiTextRuns::state($queued)))->toMatchArray(['ok' => false, 'code' => 'changed'])
        ->and(atxrView($this->user, $this->entry)['changes'])->toHaveCount(1);
    $again = atxrStart($this->user, $this->entry, [EditInstruction::Intro], AiTextRuns::state($done));
    expect($again['ok'])->toBeTrue()->and($again['run']['ulid'])->not->toBe($done['ulid'])->and($again['run']['changes'])->toBe([]);
});

it('charges nothing when it is stopped while it waits, and stores and charges what was running', function (): void {
    $view = atxrStart($this->user, $this->entry)['run'];
    $stopped = atxrOn(fn (AiTextRuns $d): array => $d->stop($this->user, $view['ulid'], $view['run']));
    atxrWork();
    expect($stopped['run'])->toMatchArray(['status' => 'stopped'])->and($this->editor->asked)->toBe([])->and(atxrUsed())->toBe(0);

    $run = $stopped['run']['run'];
    atxrOn(fn (AiTextRuns $d): array => $d->again($this->user, $view['ulid'], $run));
    $this->editor->during = fn () => atxrOn(fn (AiTextRuns $d): array => $d->stop($this->user, $view['ulid'], $run + 1));
    atxrWork();
    $now = atxrView($this->user, $this->entry);
    expect($this->editor->asked)->toBe(['intro'])->and(atxrUsed())->toBe(6)
        ->and($now)->toMatchArray(['status' => 'stopped', 'words_charged' => 6])
        ->and(array_column($now['jobs'], 'state', 'key'))->toBe(['intro' => 'done', 'polish' => 'left']);
});

it('lets one job fail alone, free, and runs that job again', function (): void {
    $this->editor->during = fn (string $what) => $what === 'intro' ? throw new TextEditorException(TextEditorFailure::Unusable) : null;
    atxrStart($this->user, $this->entry);
    atxrWork();
    $view = atxrView($this->user, $this->entry);
    expect($view)->toMatchArray(['status' => 'done', 'words_charged' => 18])
        ->and($view['jobs'][0])->toMatchArray(['key' => 'intro', 'state' => 'failed', 'error' => 'answer', 'charged' => 0])
        ->and($view['jobs'][1]['state'])->toBe('done')
        ->and(atxrEvents())->toBe(['rewrite failed 0 unusable', 'rewrite ok 18']);

    $this->editor->during = null;
    expect(atxrOn(fn (AiTextRuns $d): array => $d->again($this->user, $view['ulid'], $view['run'], 'polish'))['code'])->toBe('nothing')
        ->and(atxrOn(fn (AiTextRuns $d): array => $d->again($this->user, $view['ulid'], $view['run'], 'intro'))['ok'])->toBeTrue();
    atxrWork();
    expect(atxrUsed())->toBe(24)->and($this->editor->asked)->toBe(['intro', 'polish', 'intro'])
        ->and(array_column(atxrView($this->user, $this->entry)['jobs'], 'state'))->toBe(['done', 'done']);
});

it('stores and charges no text that could not be put where it belongs', function (): void {
    // a new link: the form would refuse it
    $this->editor->answer = fn (EditRequest $r): EditedText => new EditedText([
        new EditedPassage(3, EditPlace::Instead, PassageKind::Text, '<a href="https://example.com">đoạn</a> hai'),
        new EditedPassage(4, EditPlace::Instead, PassageKind::Text, 'đoạn ba mới'),
    ]);
    atxrStart($this->user, $this->entry, [EditInstruction::Polish], html: '<p>một</p><h2>Mục</h2><p><b>đoạn</b> hai</p><p>đoạn ba</p>');
    atxrWork();

    expect(array_column(atxrView($this->user, $this->entry)['changes'], 'now'))->toBe(['đoạn ba mới'])->and(atxrUsed())->toBe(18);
});

it('stores and charges nothing when its worker is killed before the store, and can be run again', function (): void {
    atxrStart($this->user, $this->entry, [EditInstruction::Intro]);
    $job = Queue::pushed(EditTextStep::class)->first();
    DB::connection('pgsql_admin')->table('ai_text_runs')->update(['status' => 'running', 'step_started_at' => now()]);
    $job->failed(new RuntimeException('killed'));
    $view = atxrView($this->user, $this->entry);
    expect($view)->toMatchArray(['status' => 'failed', 'error' => 'fault', 'words_charged' => 0])->and(atxrUsed())->toBe(0);

    atxrOn(fn (AiTextRuns $d): array => $d->again($this->user, $view['ulid'], $view['run']));
    atxrJob($job);                       // the old job comes back once more
    expect($this->editor->asked)->toBe([]);
    atxrWork(3);
    expect(atxrUsed())->toBe(6)->and(atxrView($this->user, $this->entry)['status'])->toBe('done');
});

it('takes the charge back with the texts when they cannot be stored, and logs none of them', function (): void {
    atxrStart($this->user, $this->entry, [EditInstruction::Intro]);
    $logged = [];
    app('log')->listen(function ($message) use (&$logged): void {
        $logged[] = $message->message.print_r(array_map(fn ($c) => $c instanceof Throwable ? (string) $c : '', $message->context), true);
    });
    DB::connection('pgsql_admin')->statement("alter table ai_text_runs add constraint atr_none check (results::text not like '%mới%')");
    try {
        atxrWork();
    } finally {
        DB::connection('pgsql_admin')->statement('alter table ai_text_runs drop constraint atr_none');
    }

    expect(atxrUsed())->toBe(0)->and(atxrEvents())->toBe(['rewrite failed 0 not_stored'])
        ->and(atxrView($this->user, $this->entry))->toMatchArray(['status' => 'failed', 'error' => 'fault'])
        ->and(implode("\n", $logged))->toContain('SQLSTATE 23514')->not->toContain('mới1')->not->toContain('mở bài cũ');
});

it('asks again before every part who may and whether the website has it', function (string $change, string $code): void {
    $view = atxrStart($this->user, $this->entry)['run'];
    atxrWork(1);
    $admin = DB::connection('pgsql_admin');
    match ($change) {
        'feature' => atxrSwitch(false),
        'service' => config(['bs-ai.rewrite.enabled' => false]),
        'role' => $admin->table('model_has_roles')->where('model_id', $this->user->id)->delete(),
        'trash' => $admin->table('entries')->where('id', $this->entry)->update(['deleted_at' => now()]),
        'suspended' => $admin->table('sites')->where('id', 1)->update(['status' => $change]),
        'schedule' => $admin->table('entries')->where('id', $this->entry)->update(['status' => 'scheduled', 'published_at' => now()->addDay()]),
        'section' => (function (): void {
            config(['tenancy.writes_by_plan' => true]);
            atxrSwitch(true, key: 'sections.news');
            atxrFile($this->entry, 'news');
            atxrSwitch(false, key: 'sections.news');
        })(),
        'legal' => atxrFile($this->entry, LegalDocumentSection::KEY),
        'waiting' => (function () use ($admin): void {
            atxrFile($this->entry, 'posts');
            $admin->table('entries')->where('id', $this->entry)->update(['status' => 'published', 'published_at' => now()->subHour()]);
            app(Tenancy::class)->enter(1, function (): void {
                app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
                EntryDraft::query()->create(['entry_id' => $this->entry, 'workflow_state' => 'pending', 'content' => ['v' => 1, 'locales' => ['vi' => ['title' => 'Bản sửa']]]]);
            });
        })(),
        'category' => $admin->table('member_category_scopes')->insert(['site_id' => 1, 'user_id' => $this->user->id, 'taxonomy_id' => app(Tenancy::class)->enter(1,
            fn (): int => Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0])->id)]),
    };
    app(TeamContext::class)->forget();
    atxrWork();

    expect($this->editor->asked)->toBe(['intro'])->and(atxrRow())->status->toBe('failed')->error_code->toBe($code)
        ->and(atxrUsed())->toBe(6)
        // the take asks the same
        ->and(atxrOn(fn (AiTextRuns $d): array => $d->take($this->user->fresh(), $view['ulid'], atxrRow()->run, AiTextSource::written(ATR_HTML))))->toMatchArray(['ok' => false, 'code' => $code]);
})->with([['feature', 'plan'], ['service', 'off'], ['role', 'right'], ['trash', 'right'], ['suspended', 'site'], ['schedule', 'scheduled_later'], ['section', 'section'], ['legal', 'legal'], ['waiting', 'change_locked'], ['category', 'right']]);

it('starts nothing without the plan, the right or enough words, and takes a page as well as a post', function (): void {
    aiWordsPlan(71);
    expect(atxrStart($this->user, $this->entry)['code'])->toBe('quota');
    aiWordsPlan(10_000);
    expect(atxrStart(atxrMember(can: ['entries.view']), $this->entry)['code'])->toBe('right')
        ->and(atxrStart($this->user, atxrEntry(2))['code'])->toBe('right')
        ->and(atxrStart($this->user, $this->entry, [EditInstruction::Rhythm]))->toMatchArray(['code' => 'nothing', 'job' => 'rhythm'])
        ->and(atxrRow())->toBeNull();
    expect(atxrStart($this->user, atxrEntry(type: 'page'), [EditInstruction::Intro])['ok'])->toBeTrue();
    atxrSwitch(false);
    expect(atxrStart($this->user, $this->entry)['code'])->toBe('plan');
});

it('stops when the words run out between two parts, and goes on once there are more', function (): void {
    $view = atxrStart($this->user, $this->entry)['run'];
    atxrWork(1);
    aiWordsPlan(20);
    atxrWork();
    expect(atxrView($this->user, $this->entry))->toMatchArray(['status' => 'stopped', 'error' => 'quota', 'words_charged' => 6]);
    aiWordsPlan(10_000);
    atxrOn(fn (AiTextRuns $d): array => $d->again($this->user, $view['ulid'], $view['run']));
    atxrWork();
    expect(atxrView($this->user, $this->entry)['status'])->toBe('done')->and(atxrUsed())->toBe(24);
});

it('takes the kept texts only, leaves a passage changed since, finds one that moved, and doubles nothing', function (): void {
    atxrStart($this->user, $this->entry, [EditInstruction::Polish, EditInstruction::Outro]);
    atxrWork();
    $view = atxrView($this->user, $this->entry);
    $used = atxrUsed();
    $keep = fn (string $what, bool $kept): array => atxrOn(fn (AiTextRuns $d): array => $d->keep($this->user, $view['ulid'], $view['run'], $what, $kept));
    expect($keep('1', false)['ok'])->toBeTrue()->and($keep('1', false)['run']['changes'][1]['kept'])->toBeFalse()
        ->and($keep('99', false)['code'])->toBe('nothing');

    // the heading was given back, the last paragraph typed in since, and a new one put above everything
    $form = '<p>thêm</p><p>mở bài cũ nhé</p><h2>Mục một</h2><p>đoạn hai cũ</p><p>đoạn ba tôi sửa</p>';
    $taken = atxrTake($this->user, $view, $form);
    expect($taken['source']->html)->toBe('<p>thêm</p><p>mới1</p><h2>Mục một</h2><p>mới3</p><p>đoạn ba tôi sửa</p>')
        ->and($taken)->toMatchArray(['ok' => true, 'put' => ['0', '2'], 'there' => [], 'left' => [['key' => '3', 'why' => 'changed'], ['key' => '4', 'why' => 'changed']]]);
    $whole = atxrTake($this->user, $view, ATR_HTML);
    $twice = atxrTake($this->user, $view, $whole['source']->html);
    expect($whole['source']->html)->toBe('<p>mới1</p><h2>Mục một</h2><p>mới3</p><p>mới4</p><p>mới4</p>')
        ->and($twice['source']->html)->toBe($whole['source']->html)->and($twice['put'])->toBe([]);

    expect($keep('polish', false)['ok'])->toBeTrue()->and(atxrTake($this->user, $view, ATR_HTML)['put'])->toBe(['4'])
        ->and(atxrUsed())->toBe($used);
});

it('asks the question of a check free of charge, once for a text, and four times a day', function (): void {
    $ask = fn (string $html, mixed $saw = null): array => atxrOn(fn (AiTextRuns $d): array => $d->check($this->user, AiTextSubject::entry($this->entry, 'vi'), AiTextSource::written($html), ['Vì sao?'], saw: $saw));
    expect($ask(ATR_HTML)['ok'])->toBeTrue();
    atxrWork();
    $view = atxrView($this->user, $this->entry, 'check');
    expect($view)->toMatchArray(['status' => 'done', 'words_charged' => 0])
        ->and($view['verdict'])->toMatchArray(['unanswered' => [1], 'call' => 'general'])
        ->and($view['verdict']['strays'][0]['place'])->toBe('1')
        ->and(atxrEvents())->toBe(['rewrite ok 0'])
        ->and($ask(ATR_HTML, $view)['run']['status'])->toBe('done');
    foreach (['a', 'b', 'c', 'd'] as $i => $more) {
        $answer = $ask(ATR_HTML."<p>{$more}</p>", atxrView($this->user, $this->entry, 'check'));
        atxrWork();
        expect($answer['code'])->toBe($i < 3 ? '' : 'repeats');
    }
    expect($this->editor->asked)->toHaveCount(4);
});

it('runs a short job that finds nothing free of charge, three times a day', function (): void {
    $this->editor->answer = fn (EditRequest $r): EditedText => new EditedText([], array_keys($r->asked()));
    for ($i = 0; $i < 3; $i++) {
        expect(atxrStart($this->user, $this->entry, [EditInstruction::Polish], atxrView($this->user, $this->entry))['ok'])->toBeTrue();
        atxrWork();
        expect(atxrView($this->user, $this->entry)['jobs'][0]['state'])->toBe('nothing');
    }
    expect(atxrStart($this->user, $this->entry, [EditInstruction::Polish], atxrView($this->user, $this->entry))['code'])->toBe('repeats')->and(atxrUsed())->toBe(0);
});

it('is settled when nobody comes back, readable for seven days, then deleted; and goes with its text and person', function (): void {
    atxrStart($this->user, $this->entry);
    atxrWork();
    $admin = DB::connection('pgsql_admin');
    expect(atxrUsed())->toBe(24)->and($admin->table('ai_usage_holds')->count())->toBe(0);
    $this->travel(6)->days();
    $this->artisan('ai:purge-drafts')->assertSuccessful();
    expect(atxrView($this->user, $this->entry)['status'])->toBe('done');
    $this->travel(2)->days();
    $this->artisan('ai:purge-drafts')->assertSuccessful();
    expect(atxrRow())->toBeNull()->and(atxrUsed())->toBe(24);
    $this->travelBack();

    foreach (['entries' => $this->entry, 'users' => $this->user->id] as $table => $id) {
        expect(atxrStart($this->user, $table === 'users' ? atxrEntry() : $this->entry, [EditInstruction::Intro])['ok'])->toBeTrue();
        $admin->table($table)->where('id', $id)->delete();
        expect(atxrRow())->toBeNull();
    }
});

it('runs over a draft of the panel by the rights of the post it is for, and only its person\'s', function (): void {
    $draft = atxrDraft($this->user, $this->entry);
    $why = fn (User $who): ?string => atxrOn(fn (AiTextRuns $d): ?string => $d->refusal($who, AiTextSubject::draft($draft->id, $draft->ulid, 'vi')));
    expect($why($this->user))->toBeNull()->and($why(atxrMember()))->toBe('right');
    DB::connection('pgsql_admin')->table('entries')->where('id', $this->entry)->update(['deleted_at' => now()]);
    expect($why($this->user))->toBe('right');
});

it('reads a run in one query beside the rights, however many texts it holds', function (): void {
    $count = function (): int {
        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        atxrView($this->user, $this->entry);
        DB::disableQueryLog();

        return count(array_filter(DB::getQueryLog(), static fn (array $q): bool => str_contains($q['query'], 'ai_text_runs')));
    };
    atxrStart($this->user, $this->entry);
    $few = $count();
    atxrWork();
    expect($few)->toBe(1)->and($count())->toBe(1);
});

it('ends within the time its queue waits for it, longer than its slot lasts', function (): void {
    $job = new EditTextStep(1, 1, 1, 0, 0);
    expect(config('queue.connections.'.$job->connection.'.retry_after'))->toBeGreaterThan($job->timeout)
        ->and($job->timeout)->toBeGreaterThan(max(AiGateway::lockSeconds(AiTask::Rewrite), AiGateway::lockSeconds(AiTask::Check)))
        ->and(config('horizon.environments.production.supervisor-ai.maxProcesses'))->toBe(AiGateway::platform(AiTask::WritePost) + AiGateway::platform(AiTask::Rewrite))
        ->and(serialize($job))->not->toContain('mới');
});

it('neither stores nor charges a text a reader cannot tell from the old one', function (): void {
    $this->editor->answer = fn (EditRequest $r): EditedText => new EditedText([
        new EditedPassage(1, EditPlace::Instead, PassageKind::Text, 'Công ty An & Bình bán sơn nước'),
        new EditedPassage(2, EditPlace::Instead, PassageKind::Text, 'Giá "tốt" cho <b>bạn</b>'),
    ]);
    atxrStart($this->user, $this->entry, [EditInstruction::Polish], html: '<p>Công ty An &amp; Bình bán sơn nước</p><p>Giá&nbsp;&quot;tốt&quot; cho <b>bạn</b></p>');
    atxrWork();

    expect(atxrView($this->user, $this->entry))->toMatchArray(['status' => 'done', 'words_charged' => 0, 'changes' => []])
        ->and(atxrView($this->user, $this->entry)['jobs'][0]['state'])->toBe('nothing')
        ->and(atxrUsed())->toBe(0)->and(atxrEvents())->toBe(['rewrite ok 0']);
});

it('counts every part that finds nothing when it happens, for its own job, and lets a long text be gone over three times', function (string $end): void {
    config(['bs-ai.rewrite.limits.words' => 4]);   // four parts, one passage each
    $this->editor->answer = fn (EditRequest $r): EditedText => new EditedText([], array_keys($r->asked()));
    for ($round = 0; $round < 4; $round++) {
        $run = atxrStart($this->user, $this->entry, [EditInstruction::Polish], atxrView($this->user, $this->entry));
        expect($run['ok'])->toBeTrue();
        // three of the four find nothing: the last is stopped before its turn, or the first fails at the provider
        $this->editor->during = $end === 'stop' ? null : function (): void {
            $this->editor->during = null;
            throw new TextEditorException(TextEditorFailure::Unusable);
        };
        atxrWork($end === 'stop' ? 3 : 4);
        if ($end === 'stop') {
            atxrOn(fn (AiTextRuns $d): array => $d->stop($this->user, $run['run']['ulid'], $run['run']['run']));
            atxrWork();   // the job of the part stopped before its turn does nothing
        }
    }
    $view = atxrView($this->user, $this->entry);

    expect(atxrStart($this->user, $this->entry, [EditInstruction::Polish], $view))->toMatchArray(['ok' => false, 'code' => 'repeats', 'job' => 'polish'])
        // what is left of the run is no repetition
        ->and(atxrOn(fn (AiTextRuns $d): array => $d->again($this->user, $view['ulid'], $view['run']))['ok'])->toBeTrue()
        ->and(atxrUsed())->toBe(0);
    atxrWork();
    // another job over the same text has a count of its own
    expect(atxrStart($this->user, $this->entry, [EditInstruction::Rewrite], atxrView($this->user, $this->entry))['ok'])->toBeTrue();
})->with(['stop', 'fail']);

it('takes one passage after a long text was gone over and found clean', function (): void {
    config(['bs-ai.rewrite.limits.words' => 4]);   // four parts, one passage each
    $this->editor->answer = fn (EditRequest $r): EditedText => new EditedText([], array_keys($r->asked()));
    atxrStart($this->user, $this->entry, [EditInstruction::Polish]);
    atxrWork();
    $view = fn (): ?array => atxrView($this->user, $this->entry);
    expect($view()['jobs'][0]['state'])->toBe('nothing')->and($this->editor->asked)->toHaveCount(4);

    // the long text was one go, not four: two are left, for a text of any size
    for ($i = 0; $i < 2; $i++) {
        expect(atxrStart($this->user, $this->entry, [EditInstruction::Polish], $view(), html: '<p>Một đoạn ngắn thôi</p>')['ok'])->toBeTrue();
        atxrWork();
    }
    expect(atxrStart($this->user, $this->entry, [EditInstruction::Polish], $view(), html: '<p>Một đoạn ngắn thôi</p>')['code'])->toBe('repeats')
        ->and(atxrUsed())->toBe(0);
});

it('leaves the slot to somebody who waits, on another website or on this one, and goes on at once when nobody does', function (int $site): void {
    config(['bs-ai.rewrite.limits.words' => 4]);
    atxrSwitch(true, $site);
    atxrStart($this->user, $this->entry, [EditInstruction::Polish]);
    $mine = (int) atxrRow()->id;
    expect(atxrStart(atxrMember($site), atxrEntry($site), [EditInstruction::Intro], site: $site)['ok'])->toBeTrue();
    $theirs = Queue::pushed(EditTextStep::class)->last();
    $this->editor->during = function () use ($theirs): void {
        $this->editor->during = null;
        app()->call([$theirs, 'handle']);   // their turn comes while mine runs: no slot
    };
    atxrJob(atxrQueued($mine)[0]);
    $back = atxrQueued($theirs->runId);
    expect($back)->toHaveCount(2)->and($back[1]->delay)->toBeGreaterThanOrEqual(8)->toBeLessThanOrEqual(13)
        ->and(atxrQueued($mine)[1]->step)->toBe(1)->and(atxrQueued($mine)[1]->delay)->toBeGreaterThan(13);

    atxrJob($back[1]);                       // they have the slot, and wait no more
    atxrJob(atxrQueued($mine)[1]);
    expect(atxrQueued($mine)[2]->step)->toBe(2)->and(atxrQueued($mine)[2]->delay)->toBeNull()
        ->and($this->editor->asked)->toBe(['polish', 'intro', 'polish']);
})->with(['another website' => 2, 'another person of this one' => 1]);

it('asks once more after the call who may, and then neither stores nor charges', function (string $change, string $code): void {
    if ($change === 'section') {
        config(['tenancy.writes_by_plan' => true]);
        atxrSwitch(true, key: 'sections.news');
        atxrFile($this->entry, 'news');
    }
    atxrStart($this->user, $this->entry);
    $admin = DB::connection('pgsql_admin');
    // while the AI writes: the job asked all of this before its call and may remember it
    $this->editor->during = fn () => match ($change) {
        'plan' => atxrFeature(false),
        'section' => atxrFeature(false, key: 'sections.news'),
        'trash' => $admin->table('entries')->where('id', $this->entry)->update(['deleted_at' => now()]),
        'role' => $admin->table('model_has_roles')->where('model_id', $this->user->id)->delete(),
    };
    atxrWork();

    expect($this->editor->asked)->toBe(['intro'])->and(atxrUsed())->toBe(0)
        ->and(atxrRow())->status->toBe('failed')->error_code->toBe($code)->results->toBe('[]')->words_charged->toBe(0)
        ->and(atxrEvents())->toBe(['rewrite skipped 0 '.$code])
        ->and(DB::connection('pgsql_admin')->table('ai_usage_holds')->count())->toBe(0);
})->with([['plan', 'plan'], ['section', 'section'], ['trash', 'right'], ['role', 'right']]);

it('edits a draft of the panel and keeps it as long as its run', function (): void {
    $draft = atxrDraft($this->user, $this->entry);
    $soon = fn () => DB::connection('pgsql_admin')->table('ai_post_drafts')->where('id', $draft->id)->update(['expires_at' => now()->addHour()]);
    $left = fn (): bool => DB::connection('pgsql_admin')->selectOne('select d.expires_at >= r.expires_at - interval \'1 second\' as kept from ai_text_runs r join ai_post_drafts d on d.id = r.draft_id')->kept;
    $soon();
    expect(atxrStartDraft($this->user, $draft)['ok'])->toBeTrue()->and($left())->toBeTrue();
    $soon();
    atxrWork();
    $view = atxrOn(fn (AiTextRuns $d): ?array => $d->open($this->user, AiTextSubject::draft($draft->id, $draft->ulid, 'vi')));

    expect($left())->toBeTrue()->and($view)->toMatchArray(['status' => 'done', 'words_charged' => 12])
        ->and(array_column($view['changes'], 'now'))->toBe(['mới1', 'mới2']);
});

it('answers changed for a run whose draft was started over: before a part, before a charge, when shown and when taken', function (string $when): void {
    $draft = atxrDraft($this->user, $this->entry);
    $view = atxrStartDraft($this->user, $draft)['run'];
    $new = (string) Str::ulid();
    $over = fn () => DB::connection('pgsql_admin')->table('ai_post_drafts')->where('id', $draft->id)->update(['ulid' => $new]);
    if ($when === 'during') {
        $this->editor->during = $over;
    } elseif ($when === 'waiting') {
        $over();
    }
    atxrWork();
    if ($when === 'landed') {
        $over();
    } else {
        expect(atxrRow())->status->toBe('failed')->error_code->toBe('changed')->results->toBe('[]');
    }
    $shown = atxrOn(fn (AiTextRuns $d): ?array => $d->open($this->user, AiTextSubject::draft($draft->id, $new, 'vi')));

    expect($this->editor->asked)->toHaveCount($when === 'waiting' ? 0 : 1)->and(atxrUsed())->toBe($when === 'landed' ? 12 : 0)
        ->and($shown)->toMatchArray(['status' => 'failed', 'error' => 'changed', 'changes' => []])
        ->and(atxrOn(fn (AiTextRuns $d): array => $d->take($this->user, $view['ulid'], $view['run'], AiTextSource::draft([])))['code'])->toBe('changed')
        ->and(atxrOn(fn (AiTextRuns $d): array => $d->again($this->user, $view['ulid'], $view['run']))['code'])->toBe('changed')
        ->and(atxrStartDraft($this->user, $draft)['code'])->toBe('changed');
    // the new text starts over what was shown of the old one
    $draft->ulid = $new;
    $this->editor->during = null;
    expect(atxrStartDraft($this->user, $draft, AiTextRuns::state($shown))['ok'])->toBeTrue();
})->with(['waiting', 'during', 'landed']);

it('puts a paid ending behind the text it put in itself, and names a text given back since', function (): void {
    atxrStart($this->user, $this->entry, [EditInstruction::Polish, EditInstruction::Outro]);
    atxrWork();
    $view = atxrView($this->user, $this->entry);
    $keep = fn (string $what, bool $kept): array => atxrOn(fn (AiTextRuns $d): array => $d->keep($this->user, $view['ulid'], $view['run'], $what, $kept));
    $keep('outro', false);
    $form = atxrTake($this->user, $view, ATR_HTML)['source']->html;
    expect($form)->toBe('<p>mới1</p><h2>mới2</h2><p>mới3</p><p>mới4</p>');

    $keep('outro', true);
    $keep('0', false);
    $again = atxrTake($this->user, $view, $form);
    expect($again['source']->html)->toBe($form.'<p>mới4</p>')
        ->and($again)->toMatchArray(['put' => ['4'], 'there' => ['0', '1', '2', '3'], 'left' => []]);
});

it('starts what fits, names the passage too long for a call, and has a code for a job of such passages alone', function (): void {
    config(['bs-ai.rewrite.limits.words' => 4]);
    $long = '<p>một hai ba bốn năm</p>';
    expect(atxrStart($this->user, $this->entry, [EditInstruction::Polish], html: $long))->toMatchArray(['ok' => false, 'code' => 'too_long', 'job' => 'polish'])
        ->and(atxrOn(fn (AiTextRuns $d): array => $d->price(AiTextSource::written($long), [new AiTextJob(EditInstruction::Polish)], 'vi')))
        ->toBe(['most' => 0, 'jobs' => ['polish' => 0], 'why' => ['polish' => 'too_long'], 'too_long' => ['polish' => ['0']]]);
    expect(atxrStart($this->user, $this->entry, [EditInstruction::Polish], html: $long.'<p>sáu bảy</p>')['run']['jobs'][0])->toMatchArray(['most' => 12, 'too_long' => ['0']]);
});

it('sees a worker lost during a call once its slot has ended, and runs the part again', function (): void {
    $view = atxrStart($this->user, $this->entry, [EditInstruction::Intro])['run'];
    $since = fn (int $seconds) => DB::connection('pgsql_admin')->table('ai_text_runs')->update(['status' => 'running', 'step_started_at' => now()->subSeconds($seconds)]);
    $again = fn (): array => atxrOn(fn (AiTextRuns $d): array => $d->again($this->user, $view['ulid'], $view['run']));
    $since(AiGateway::lockSeconds(AiTask::Rewrite) - 30);
    expect(atxrView($this->user, $this->entry)['status'])->toBe('running')->and($again()['code'])->toBe('one');
    $since(AiGateway::lockSeconds(AiTask::Rewrite) + 5);
    expect(atxrView($this->user, $this->entry))->toMatchArray(['status' => 'failed', 'error' => 'fault'])
        ->and(atxrView($this->user, $this->entry)['jobs'][0]['state'])->toBe('left')->and($again()['ok'])->toBeTrue();
    atxrWork();
    expect(atxrView($this->user, $this->entry)['status'])->toBe('done')->and(atxrUsed())->toBe(6);
});

it('stores and charges nothing when the words it held are about to run out of time', function (): void {
    atxrStart($this->user, $this->entry, [EditInstruction::Intro]);
    $this->editor->during = fn () => DB::connection('pgsql_admin')->table('ai_usage_holds')->update(['expires_at' => now()->addSeconds(30)]);
    atxrWork();
    expect(atxrRow())->status->toBe('failed')->error_code->toBe('expired')->results->toBe('[]')
        ->and(atxrUsed())->toBe(0);
});

it('asks nothing while the website is paused, and gives up after half an hour without a turn', function (): void {
    $view = atxrStart($this->user, $this->entry, [EditInstruction::Intro])['run'];
    $slot = app(AiGateway::class)->acquire(AiTask::Rewrite, 2, 'other');
    expect($slot)->not->toBeNull();
    $id = (int) atxrRow()->id;
    atxrJob(new EditTextStep(1, $id, 1, 0, now()->subSeconds(EditTextStep::WAIT_SECONDS - 60)->getTimestamp()));
    expect(atxrRow()->status)->toBe('queued');
    atxrJob(new EditTextStep(1, $id, 1, 0, now()->subSeconds(EditTextStep::WAIT_SECONDS + 1)->getTimestamp()));
    expect(atxrRow())->status->toBe('failed')->error_code->toBe('busy');
    $slot->release();

    for ($i = 0; $i < 5; $i++) {
        app(AiGateway::class)->failed(AiTask::Rewrite, 1);
    }
    atxrOn(fn (AiTextRuns $d): array => $d->again($this->user, $view['ulid'], $view['run']));
    atxrJob(Queue::pushed(EditTextStep::class)->last());
    expect(atxrRow())->status->toBe('failed')->error_code->toBe('paused')
        ->and($this->editor->asked)->toBe([])->and(atxrUsed())->toBe(0);
});

it('ends a queued job without a call, a charge or a hold once the provider has reached its daily ceiling', function (): void {
    app()->forgetInstance(TextEditor::class);
    Http::preventStrayRequests();
    Http::fake();
    atxrStart($this->user, $this->entry, [EditInstruction::Intro]);
    DB::connection('pgsql_admin')->table('ai_providers')->insert(['name' => 'Anthropic', 'vendor' => 'anthropic', 'driver' => 'anthropic', 'org_ref' => 'default',
        'data_region' => 'us', 'status' => 'active', 'daily_budget_micro_usd' => 0, 'ulid' => (string) Str::ulid()]);
    app()->forgetScopedInstances();
    atxrWork();

    Http::assertNothingSent();
    $holds = DB::connection('pgsql_admin')->table('ai_usage_holds')->count();
    $failures = RateLimiter::attempts('ai-rewrite-fail:1');
    DB::connection('pgsql_admin')->statement('truncate ai_providers restart identity cascade');
    expect(atxrRow()->status)->toBe('failed')->and(atxrUsed())->toBe(0)->and($holds)->toBe(0)->and($failures)->toBe(0);
});

it('edits the text of a layout in its block', function (): void {
    $page = atxrEntry(type: 'page');
    $blocks = [['id' => 'abcdefgh', 'type' => EntryProseBody::TYPE, 'props' => ['html' => '<p>một hai ba</p>']]];
    $subject = AiTextSubject::entry($page, 'vi');
    $this->editor->answer = fn (EditRequest $r): EditedText => new EditedText([new EditedPassage(array_key_first($r->asked()), EditPlace::Instead, PassageKind::Text, '<p>bốn năm</p>')]);
    expect(atxrOn(fn (AiTextRuns $d): array => $d->start($this->user, $subject, AiTextSource::layout($blocks), [new AiTextJob(EditInstruction::Polish)]))['ok'])->toBeTrue();
    atxrWork();
    $view = atxrView($this->user, $page);
    $taken = atxrOn(fn (AiTextRuns $d): array => $d->take($this->user, $view['ulid'], $view['run'], AiTextSource::layout($blocks)));

    expect($view)->toMatchArray(['status' => 'done', 'words_charged' => 12])->and($view['changes'][0])->toMatchArray(['was' => 'một hai ba', 'now' => 'bốn năm'])
        ->and($taken['put'])->toBe(['0'])->and($taken['source']->blocks[0]['props']['html'])->toBe('<p>bốn năm</p>');
});

it('starts nothing in a language the website has off', function (): void {
    expect(atxrOn(fn (AiTextRuns $d): array => $d->start($this->user, AiTextSubject::entry($this->entry, 'fr'), AiTextSource::written(ATR_HTML), [new AiTextJob(EditInstruction::Intro)]))['code'])->toBe('language')
        ->and(atxrRow())->toBeNull();
});

it('stores and charges a part once when a second worker has it too and it is stopped', function (): void {
    $view = atxrStart($this->user, $this->entry)['run'];
    $id = (int) atxrRow()->id;
    $job = atxrQueued($id)[0];
    $this->editor->during = function () use ($job, $view, $id): void {
        $this->editor->during = fn () => atxrOn(fn (AiTextRuns $d): array => $d->stop($this->user, $view['ulid'], $view['run']));
        // the first worker outlived its locks, and the second one took the same part
        foreach (["job:1:run:{$id}", 'site:1:0', 'slot:0'] as $lock) {
            Cache::lock("ai-rewrite:{$lock}")->forceRelease();
        }
        app()->call([$job, 'handle']);
    };
    atxrJob($job);

    expect($this->editor->asked)->toBe(['intro', 'intro'])->and(atxrUsed())->toBe(6)
        ->and(json_decode(atxrRow()->results, true))->toHaveCount(1)
        ->and(atxrView($this->user, $this->entry))->toMatchArray(['status' => 'stopped', 'words_charged' => 6]);
});

it('gives a website so many calls of a kind a day that charge nothing, over all its texts', function (): void {
    $other = AiTextSubject::entry(atxrEntry(), 'vi');
    $check = fn (mixed $saw = null): array => atxrOn(fn (AiTextRuns $d): array => $d->check($this->user, AiTextSubject::entry($this->entry, 'vi'), AiTextSource::written(ATR_HTML), [$saw === null ? 'Vì sao?' : 'Khi nào?'], saw: $saw));
    $use = fn (string $kind, string $job): mixed => atxrOn(function (AiTextRuns $d) use ($other, $kind, $job): void {
        for ($i = 0; $i < 100; $i++) {
            $d->countFree($other, $kind, $job, 50);
        }
    });

    $use('edit', 'polish');
    expect(atxrStart($this->user, $this->entry))->toMatchArray(['ok' => false, 'code' => 'site_repeats'])
        ->and($check()['ok'])->toBeTrue();
    atxrWork();
    $use('check', '');
    expect($check(atxrView($this->user, $this->entry, 'check')))->toMatchArray(['ok' => false, 'code' => 'site_repeats'])
        ->and(atxrOn(fn (AiTextRuns $d): ?string => $d->tooOften($other, 'check'), 2))->toBeNull();
});

it('lets somebody who waits go before the first part of a new run, and of one run again', function (): void {
    $view = atxrStart($this->user, $this->entry)['run'];
    $id = (int) atxrRow()->id;
    expect(atxrQueued($id)[0]->delay)->toBeNull();
    $stopped = atxrOn(fn (AiTextRuns $d): array => $d->stop($this->user, $view['ulid'], $view['run']))['run'];
    AiTurns::waits(AiTask::Rewrite, 'somebody else');
    atxrOn(fn (AiTextRuns $d): array => $d->again($this->user, $view['ulid'], $stopped['run']));

    expect(atxrQueued($id)[1]->delay)->toBe(AiTurns::SECONDS);
    expect(atxrStart(atxrMember(), atxrEntry())['ok'])->toBeTrue()
        ->and(Queue::pushed(EditTextStep::class))->toHaveCount(3)
        ->and(Queue::pushed(EditTextStep::class)->last()->delay)->toBe(AiTurns::SECONDS);
});

it('takes a text that writes out the code of a character, and is over one text always', function (): void {
    expect(atxrStart($this->user, $this->entry, html: ATR_HTML.'<p>JSON viết \\u0000 cho ký tự rỗng</p>')['ok'])->toBeTrue()
        ->and(fn (): mixed => atxrOn(fn (): int => DB::table('ai_text_runs')->update(['entry_id' => null])))->toThrow(QueryException::class, 'ai_text_runs_one_text_check');
});
