<?php

use App\Modules\Admin\Jobs\WritePostStep;
use App\Modules\Admin\Models\AiPostDraft;
use App\Modules\Admin\Support\Ai\AiPostDrafts;
use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiSlot;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\AiUsageMeter;
use App\Modules\Shared\Ai\Content\FigureKind;
use App\Modules\Shared\Ai\Content\PostFigure;
use App\Modules\Shared\Ai\Writing\PostAudience;
use App\Modules\Shared\Ai\Writing\PostBlock;
use App\Modules\Shared\Ai\Writing\PostBlockKind;
use App\Modules\Shared\Ai\Writing\PostBrief;
use App\Modules\Shared\Ai\Writing\PostExtra;
use App\Modules\Shared\Ai\Writing\PostKind;
use App\Modules\Shared\Ai\Writing\PostLength;
use App\Modules\Shared\Ai\Writing\PostOutline;
use App\Modules\Shared\Ai\Writing\PostOutlineRow;
use App\Modules\Shared\Ai\Writing\PostTone;
use App\Modules\Shared\Ai\Writing\PostWriterException;
use App\Modules\Shared\Ai\Writing\PostWriterFailure;
use App\Modules\Shared\Ai\Writing\WrittenFinish;
use App\Modules\Shared\Ai\Writing\WrittenOutline;
use App\Modules\Shared\Ai\Writing\WrittenSection;
use App\Modules\Shared\Contracts\PostWriter;
use App\Modules\Storefront\EdgeCache\EdgeCachePurges;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;

/*
 * Posts AI writes in the background (AiPostDrafts, WritePostStep, ai_post_drafts): one step per job, each
 * charged with the text it stores and never apart from it; a draft is one person's on one website; a job of
 * an older run, or one run twice, writes nothing; what stops half way goes on at the first row not written.
 * The writer is a fake behind the contract and the jobs are run by hand, in the order they were queued.
 */

/** Writes «chữ» N times for a row of N words; says what it was asked and in what state the database was. */
final class ApdWriter implements PostWriter
{
    /** @var list<string> */
    public array $asked = [];

    /** @var list<array{previous: string, digest: string, replaced: string}> */
    public array $with = [];

    /** @var list<int> */
    public array $levels = [];

    public ?Closure $during = null;

    public int $times = 1;

    public function outline(PostBrief $brief, ?AiUsageMeter $meter = null): WrittenOutline
    {
        $this->called('outline', $meter);

        return new WrittenOutline(apdOutline(), [new PostFigure(FigureKind::cases()[0], '30%', 1)]);
    }

    public function section(PostBrief $brief, PostOutline $outline, int $index, string $endOfPrevious = '', string $digest = '', string $replaced = '', ?AiUsageMeter $meter = null): WrittenSection
    {
        $this->with[] = ['previous' => $endOfPrevious, 'digest' => $digest, 'replaced' => $replaced];
        $this->called('row '.$index, $meter);

        return new WrittenSection([new PostBlock(PostBlockKind::Paragraph, trim(str_repeat("chữ{$index} ", $outline->rows[$index]->words * $this->times)))], [new PostFigure(FigureKind::cases()[0], 'ISO 9001', 0)]);
    }

    public function finish(PostBrief $brief, PostOutline $outline, string $digest, ?AiUsageMeter $meter = null): WrittenFinish
    {
        $this->called('finish', $meter);

        return new WrittenFinish(['Một', 'Hai', 'Ba'], 'Mô tả ngắn');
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

/** Three rows: the summary stands first and is written last. */
function apdOutline(): PostOutline
{
    return new PostOutline([
        new PostOutlineRow('Tóm tắt', '', [], 20, PostExtra::Summary),
        new PostOutlineRow('Vì sao', 'Vì sao?', ['Độ bền'], 30),
        new PostOutlineRow('Cách chọn', 'Chọn thế nào?', [], 40),
    ]);
}

function apdBrief(string $topic = 'Chọn thép làm nhà xưởng', string $language = 'vi'): PostBrief
{
    return new PostBrief($topic, PostKind::Guide, PostAudience::cases()[0], PostTone::cases()[0], PostLength::Short, $language, extras: [PostExtra::Summary]);
}

/** @param  list<string>  $can */
function apdMember(int $site = 1, array $can = ['entries.view', 'entries.create', 'entries.edit.any'], string $role = 'editor-apd'): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, $role, $can));
    app(TeamContext::class)->forget();

    return $user;
}

/** Run $do with the door of website $site. */
function apdOn(Closure $do, int $site = 1): mixed
{
    try {
        return app(Tenancy::class)->enter($site, fn (): mixed => $do(app(AiPostDrafts::class)));
    } finally {
        app(TeamContext::class)->forget();
    }
}

function apdSwitch(bool $on, int $site = 1): void
{
    apdGive('ai.write_post', $on, $site);
}

/** The platform's own value of a feature or limit for website $site, over its plan's. */
function apdGive(string $key, bool|int $value, int $site = 1): void
{
    DB::connection('pgsql_admin')->table('site_features')->upsert(
        [['site_id' => $site, 'feature_key' => $key, 'value' => json_encode($value), 'created_at' => now(), 'updated_at' => now()]],
        ['site_id', 'feature_key'], ['value', 'updated_at'],
    );
    app()->forgetScopedInstances();
}

/** Run one job as a worker would, with nothing kept from the work before it. */
function apdJob(WritePostStep $job): void
{
    app()->forgetScopedInstances();
    app()->call([$job, 'handle']);
    app()->forgetScopedInstances();
}

/** Run the jobs queued and not run yet, the ones they queue too, at most $most of them; how many ran. */
function apdWork(int $most = 50): int
{
    static $done = null;
    $done ??= new WeakMap;
    for ($ran = 0; $ran < $most; $ran++) {
        $next = Queue::pushed(WritePostStep::class)->first(fn (WritePostStep $job): bool => ! isset($done[$job]));
        if ($next === null) {
            break;
        }
        $done[$next] = true;
        apdJob($next);
    }

    return $ran;
}

function apdRow(): ?stdClass
{
    return DB::connection('pgsql_admin')->table('ai_post_drafts')->orderBy('id')->first();
}

function apdUsed(): int
{
    return (int) DB::connection('pgsql_admin')->table('ai_usage_monthly')->sum('words_used');
}

/** @return list<string> every call recorded: «status words error» */
function apdEvents(): array
{
    return DB::connection('pgsql_admin')->table('ai_usage_events')->orderBy('id')->get()
        ->map(fn (stdClass $e): string => trim("{$e->status} {$e->units_charged} {$e->error_code}"))->all();
}

/** A draft whose outline is there, not written yet. */
function apdOutlined(User $user, ?int $entry = null): array
{
    expect(apdOn(fn (AiPostDrafts $d): array => $d->start($user, apdBrief(), $entry))['ok'])->toBeTrue();
    apdWork();
    $view = apdOn(fn (AiPostDrafts $d): ?array => $d->open($user, $entry, 'vi'));
    expect($view['status'])->toBe('outlined');

    return $view;
}

function apdView(User $user, ?int $entry = null): ?array
{
    return apdOn(fn (AiPostDrafts $d): ?array => $d->open($user, $entry, 'vi'));
}

function apdPost(int $site = 1): int
{
    return app(Tenancy::class)->enter($site, fn (): int => Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => []])->id);
}

/** $user writes the outlined draft $draft from its first row; nothing runs yet. */
function apdWrite(User $user, array $draft): void
{
    expect(apdOn(fn (AiPostDrafts $d): array => $d->write($user, $draft['ulid'], $draft['run']))['ok'])->toBeTrue();
}

/**
 * A draft of $user as it stands in the table, whatever led there.
 *
 * @param  array<string, mixed>  $with
 */
function apdPut(User $user, array $with, int $site = 1): void
{
    app(Tenancy::class)->enter($site, fn () => (new AiPostDraft(['ulid' => (string) Str::ulid(), 'site_id' => $site, 'user_id' => $user->id, 'entry_id' => null, 'locale' => 'vi']))
        ->put(['status' => 'done', 'step' => 'finish', 'brief' => apdBrief()->toStorage(), ...$with]));
}

/** Expired drafts of $user on website $site, each in a language of its own; stored as rows, past the model. */
function apdExpired(User $user, int $count, int $site = 1): void
{
    DB::connection('pgsql_admin')->table('ai_post_drafts')->insert(array_map(fn (int $i): array => [
        'ulid' => (string) Str::ulid(), 'site_id' => $site, 'user_id' => $user->id, 'locale' => 'x'.$i,
        'status' => 'done', 'step' => 'finish', 'brief' => '{}', 'expires_at' => now()->subDay(),
    ], range(1, $count)));
}

/** Words the customer bought that run out in $seconds seconds, with the paid order a lot stands on. */
function apdLot(int $words, int $seconds): void
{
    $admin = DB::connection('pgsql_admin');
    $item = $admin->table('billing_items')->insertGetId(['code' => 'apd.words', 'kind' => 'ai_pack', 'recurrence' => 'once', 'scope' => 'account', 'book' => 'words', 'units' => $words, 'valid_months' => 12]);
    $order = $admin->transaction(function () use ($admin, $item): int {
        $id = $admin->table('billing_checkouts')->insertGetId(['ulid' => (string) Str::ulid(), 'code' => 'APDWORDS01', 'tenant_id' => 1, 'site_id' => null, 'purpose' => 'topup',
            'net_vnd' => 100_000, 'vat_vnd' => 0, 'amount_vnd' => 100_000, 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'self', 'expires_at' => now()->addDays(3)]);
        $admin->table('billing_checkout_lines')->insert(['checkout_id' => $id, 'item_id' => $item, 'label' => 'Gói AI', 'quantity' => 1, 'unit_price_vnd' => 100_000, 'net_vnd' => 100_000, 'tax_code' => 'none', 'vat_rate_bp' => 0]);

        return $id;
    });
    $admin->table('ai_credit_lots')->insert(['ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'checkout_id' => $order, 'book' => 'words', 'units_total' => $words, 'units_left' => $words,
        'expires_at' => now('UTC')->addSeconds($seconds)->format('Y-m-d H:i:s.uP'), 'created_at' => now('UTC')->subDay()->format('Y-m-d H:i:s.uP')]);
}

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    resetAiLedger();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    cache()->flush();
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key', 'bs-ai.write_post.enabled' => true]);
    aiWordsPlan(10_000);
    apdSwitch(true);
    Queue::fake();
    $this->writer = new ApdWriter;
    app()->instance(PostWriter::class, $this->writer);
    $this->user = apdMember();
});

it('writes a post step by step, the summing row last, each step charged with its text and no transaction open in a call', function (): void {
    $draft = apdOutlined($this->user);
    expect($draft['words_charged'])->toBe(120)
        ->and($draft['outline_to_read'])->toHaveCount(1)
        ->and($draft['estimate'])->toBe(90 * 6)
        ->and(apdOn(fn (AiPostDrafts $d): array => $d->write($this->user, $draft['ulid'], $draft['run']))['draft']['status'])->toBe('queued');
    apdWork();
    $done = apdView($this->user);

    expect($this->writer->asked)->toBe(['outline', 'row 1', 'row 2', 'row 0', 'finish'])
        ->and(array_unique($this->writer->levels))->toBe([0])
        ->and($this->writer->with[0])->toBe(['previous' => '', 'digest' => '', 'replaced' => ''])
        ->and($this->writer->with[1]['previous'])->toContain('chữ1')
        ->and($this->writer->with[2]['digest'])->toContain('chữ1')->toContain('chữ2')
        ->and($done['status'])->toBe('done')
        ->and($done['titles'])->toBe(['Một', 'Hai', 'Ba'])
        ->and(array_column($done['rows'], 'written'))->toBe([true, true, true])
        ->and($done['rows'][1]['to_read'][0]['words'])->toBe('ISO 9001')
        ->and($done['words_charged'])->toBe(120 + 90 * 6)->and(apdUsed())->toBe(120 + 90 * 6)
        ->and(apdEvents())->toBe(['ok 120', 'ok 180', 'ok 240', 'ok 120', 'ok 0'])
        ->and(DB::connection('pgsql_admin')->table('ai_usage_events')->where('user_id', $this->user->id)->where('cost_micro_usd', '>', 0)->count())->toBe(5)
        ->and(DB::connection('pgsql_admin')->table('ai_usage_holds')->count())->toBe(0)
        ->and(json_encode($done))->not->toContain('"id"');
});

it('never charges a row more than was held for it', function (): void {
    $draft = apdOutlined($this->user);
    $this->writer->times = 2;
    apdOn(fn (AiPostDrafts $d): array => $d->write($this->user, $draft['ulid'], $draft['run']));
    apdWork(1);

    expect(apdEvents())->toBe(['ok 120', 'ok 180']);
});

it('keeps another website and another person out of a draft', function (): void {
    apdSwitch(true, 2);
    $draft = apdOutlined($this->user);
    $colleague = apdMember();
    $elsewhere = apdMember(2);
    foreach ([[$colleague, 1], [$elsewhere, 2], [$this->user, 2]] as [$user, $site]) {
        expect(apdOn(fn (AiPostDrafts $d): ?array => $d->open($user, null, 'vi'), $site))->toBeNull();
        foreach (['write', 'stop', 'resume', 'discard'] as $do) {
            $answer = apdOn(fn (AiPostDrafts $d): array => $d->{$do}($user, $draft['ulid'], $draft['run']), $site);
            expect($answer['ok'])->toBeFalse()->and($answer['draft'])->toBeNull();
        }
    }
    $row = apdRow();
    apdJob(new WritePostStep(2, $row->id, $row->run, $row->step, now()->getTimestamp()));   // the right draft, under another website

    expect($this->writer->asked)->toBe(['outline'])->and(apdRow()->status)->toBe('outlined');
});

it('writes and charges once for a double click, a job run twice and a job of an older run', function (): void {
    $draft = apdOutlined($this->user);
    $write = fn (): array => apdOn(fn (AiPostDrafts $d): array => $d->write($this->user, $draft['ulid'], $draft['run']));
    expect($write()['ok'])->toBeTrue()
        ->and($write())->toMatchArray(['ok' => false, 'message' => __('entries.write_ai.err_changed')]);
    $first = Queue::pushed(WritePostStep::class)->last();
    apdWork(1);
    apdJob($first);
    $old = new WritePostStep(1, $first->draftId, $first->run - 1, 'row:2', now()->getTimestamp());
    apdJob($old);

    expect($this->writer->asked)->toBe(['outline', 'row 1'])->and(apdUsed())->toBe(120 + 180);
    apdWork();
    expect(apdUsed())->toBe(120 + 540)->and(apdRow()->words_charged)->toBe(660);
});

it('refuses a second draft while one is written, and starts over once it rests', function (): void {
    $post = apdPost();
    expect(apdOn(fn (AiPostDrafts $d): array => $d->start($this->user, apdBrief(), null))['ok'])->toBeTrue()
        ->and(apdOn(fn (AiPostDrafts $d): array => $d->start($this->user, apdBrief(), $post)))->toMatchArray(['ok' => false, 'message' => __('entries.write_ai.err_one')]);
    apdWork();
    $seen = apdView($this->user);
    expect(apdOn(fn (AiPostDrafts $d): array => $d->start($this->user, apdBrief('Khác'), null))['message'])->toBe(__('entries.write_ai.err_changed'))
        ->and(apdOn(fn (AiPostDrafts $d): array => $d->start($this->user, apdBrief('Khác'), null, $seen))['draft'])->toMatchArray(['status' => 'outline_queued', 'rows' => [], 'words_charged' => 0])
        ->and(DB::connection('pgsql_admin')->table('ai_post_drafts')->count())->toBe(1);
});

it('keeps and charges the row that was running when the person stopped, and nothing after it', function (): void {
    $draft = apdOutlined($this->user);
    apdOn(fn (AiPostDrafts $d): array => $d->write($this->user, $draft['ulid'], $draft['run']));
    $this->writer->during = fn (): mixed => apdOn(fn (AiPostDrafts $d): array => $d->stop($this->user, $draft['ulid'], $draft['run'] + 1));
    apdWork();
    $this->writer->during = null;
    $view = apdView($this->user);
    expect($view)->toMatchArray(['status' => 'stopped', 'words_charged' => 300, 'message' => ''])
        ->and(array_column($view['rows'], 'written'))->toBe([false, true, false])->and(apdUsed())->toBe(300);

    expect(apdOn(fn (AiPostDrafts $d): array => $d->resume($this->user, $draft['ulid'], $view['run']))['ok'])->toBeTrue();
    apdWork();
    expect($this->writer->asked)->toBe(['outline', 'row 1', 'row 2', 'row 0', 'finish'])->and(apdView($this->user)['status'])->toBe('done');
});

it('starts over no draft that a paid row came back to after the stop the person saw', function (): void {
    $draft = apdOutlined($this->user);
    apdOn(fn (AiPostDrafts $d): array => $d->write($this->user, $draft['ulid'], $draft['run']));
    $saw = null;
    $this->writer->during = function () use ($draft, &$saw): void {
        $saw = apdOn(fn (AiPostDrafts $d): array => $d->stop($this->user, $draft['ulid'], $draft['run'] + 1))['draft'];
    };
    apdWork();
    $this->writer->during = null;
    $now = apdView($this->user);
    // the row was charged at the same run and status: only its words tell the two apart
    expect($saw)->toMatchArray(['run' => $now['run'], 'status' => $now['status'], 'words_charged' => 120])->and($now['words_charged'])->toBe(300)
        ->and(apdOn(fn (AiPostDrafts $d): array => $d->start($this->user, apdBrief('Khác'), null, $saw)))
        ->toMatchArray(['ok' => false, 'message' => __('entries.write_ai.err_landed'), 'draft' => $now])
        ->and(apdOn(fn (AiPostDrafts $d): array => $d->start($this->user, apdBrief('Khác'), null, $now))['ok'])->toBeTrue();
});

it('goes on with no draft that came back within its run after the state the person saw', function (): void {
    $draft = apdOutlined($this->user);
    apdOn(fn (AiPostDrafts $d): array => $d->write($this->user, $draft['ulid'], $draft['run']));
    $saw = null;
    $this->writer->during = function () use ($draft, &$saw): void {
        $saw = apdOn(fn (AiPostDrafts $d): array => $d->stop($this->user, $draft['ulid'], $draft['run'] + 1))['draft'];
    };
    apdWork();
    $this->writer->during = null;
    [$now, $before] = [apdView($this->user), apdRow()];
    expect($now['run'])->toBe($saw['run']);
    foreach (['write', 'resume', 'rewriteRow'] as $method) {
        expect(apdOn(fn (AiPostDrafts $d): array => $d->{$method}($this->user, $draft['ulid'], $saw['run'], ...($method === 'rewriteRow' ? [1] : []), ...[$saw])))
            ->toMatchArray(['ok' => false, 'message' => __('entries.write_ai.err_landed'), 'draft' => $now]);
    }
    expect(apdRow())->toEqual($before)->and(apdWork())->toBe(0)
        ->and(apdOn(fn (AiPostDrafts $d): array => $d->resume($this->user, $draft['ulid'], $now['run'], $now))['ok'])->toBeTrue();
});

it('drops the text and charges nothing when the draft was cleared or continued during the call', function (string $then): void {
    $draft = apdOutlined($this->user);
    apdOn(fn (AiPostDrafts $d): array => $d->write($this->user, $draft['ulid'], $draft['run']));
    $this->writer->during = function () use ($draft, $then): void {
        $this->writer->during = null;
        $run = $draft['run'] + 1;
        if ($then === 'discard') {
            expect(apdOn(fn (AiPostDrafts $d): array => $d->discard($this->user, $draft['ulid'], $run))['ok'])->toBeTrue();
        } else {
            apdOn(fn (AiPostDrafts $d): array => $d->stop($this->user, $draft['ulid'], $run));
            expect(apdOn(fn (AiPostDrafts $d): array => $d->resume($this->user, $draft['ulid'], $run + 1))['ok'])->toBeTrue();
        }
    };
    apdWork(1);
    expect(apdEvents())->toBe(['ok 120', 'skipped 0 gone'])->and(apdUsed())->toBe(120)
        ->and(DB::connection('pgsql_admin')->table('ai_usage_holds')->count())->toBe(0);
    if ($then === 'resume') {
        apdWork();
        expect(apdRow()->status)->toBe('done')->and(apdRow()->words_charged)->toBe(660)->and(apdUsed())->toBe(660);
    } else {
        expect(apdRow())->toBeNull();
    }
})->with(['discard', 'resume']);

it('charges nothing for a step that fails, says so, and goes on at the row that failed', function (string $at): void {
    $fail = fn () => $this->writer->during = fn (string $what) => $what === $at ? throw new PostWriterException(PostWriterFailure::Unusable) : null;
    if ($at === 'outline') {
        $fail();
        apdOn(fn (AiPostDrafts $d): array => $d->start($this->user, apdBrief(), null));
    } else {
        $draft = apdOutlined($this->user);
        $fail();
        apdOn(fn (AiPostDrafts $d): array => $d->write($this->user, $draft['ulid'], $draft['run']));
    }
    apdWork();
    $view = apdView($this->user);
    expect($view)->toMatchArray(['status' => 'failed', 'message' => __('entries.write_ai.err_answer')])
        ->and(apdUsed())->toBe($view['words_charged'])
        ->and(collect(apdEvents())->last())->toBe('failed 0 unusable');

    $this->writer->during = null;
    apdOn(fn (AiPostDrafts $d): array => $d->resume($this->user, $view['ulid'], $view['run']));
    apdWork();
    expect(apdView($this->user)['status'])->toBe($at === 'outline' ? 'outlined' : 'done')
        ->and(array_count_values($this->writer->asked)[$at])->toBe(2)
        ->and(max(array_count_values($this->writer->asked)))->toBe(2)
        ->and(apdUsed())->toBe((int) apdRow()->words_charged)->toBe($at === 'outline' ? 120 : 660);
})->with(['outline', 'row 1', 'row 2', 'row 0', 'finish']);

it('records a call that ends in any other fault, lets its words go and frees the slot', function (): void {
    $draft = apdOutlined($this->user);
    apdOn(fn (AiPostDrafts $d): array => $d->write($this->user, $draft['ulid'], $draft['run']));
    $this->writer->during = fn () => throw new RuntimeException('a pattern gave up');
    apdWork();
    $slot = app(AiGateway::class)->acquire(AiTask::WritePost, 1, 'draft:'.apdRow()->id);

    expect(apdEvents())->toBe(['ok 120', 'failed 0 no_answer'])->and(apdUsed())->toBe(120)
        ->and(apdView($this->user))->toMatchArray(['status' => 'failed', 'message' => __('entries.write_ai.err_answer')])
        ->and(DB::connection('pgsql_admin')->table('ai_usage_holds')->count())->toBe(0)
        ->and($slot)->toBeInstanceOf(AiSlot::class);
    $slot->release();
});

it('takes the charge back with the text when the text cannot be stored, and logs none of it', function (): void {
    $draft = apdOutlined($this->user);
    apdOn(fn (AiPostDrafts $d): array => $d->write($this->user, $draft['ulid'], $draft['run']));
    $logged = [];
    app('log')->listen(function ($message) use (&$logged): void {
        $logged[] = $message->message.print_r(array_map(fn ($c) => $c instanceof Throwable ? (string) $c : '', $message->context), true);
    });
    DB::connection('pgsql_admin')->statement("alter table ai_post_drafts add constraint apd_no_rows check (sections::text not like '%chữ%')");
    try {
        apdWork();
    } finally {
        DB::connection('pgsql_admin')->statement('alter table ai_post_drafts drop constraint apd_no_rows');
    }

    expect(apdUsed())->toBe(120)->and(apdRow()->words_charged)->toBe(120)
        ->and(apdEvents())->toBe(['ok 120', 'failed 0 not_stored'])
        ->and(apdView($this->user))->toMatchArray(['status' => 'failed', 'message' => __('entries.write_ai.err_fault')])
        ->and(implode("\n", $logged))->toContain('SQLSTATE 23514')->not->toContain('chữ1')->not->toContain('nhà xưởng');
});

it('goes on from a step that landed when its worker went before it queued the next one', function (): void {
    $draft = apdOutlined($this->user);
    apdWrite($this->user, $draft);
    apdWork(1);
    $landed = Queue::pushed(WritePostStep::class)->firstWhere('step', 'row:1');
    // everything queued so far is gone; the draft stands at the next step
    Queue::fake();
    expect(apdRow())->status->toBe('queued')->step->toBe('row:2')->run->toBe($landed->run);

    $landed->failed(new Exception('attempted too many times'));
    $landed->failed(new Exception('attempted too many times'));   // handed out twice: the second one queued does nothing
    expect(Queue::pushed(WritePostStep::class)->pluck('step')->all())->toBe(['row:2', 'row:2']);
    apdWork();
    expect($this->writer->asked)->toBe(['outline', 'row 1', 'row 2', 'row 0', 'finish'])->and(apdUsed())->toBe(660);

    // and never once the person stopped it, or the post is whole
    $landed->failed();
    expect(apdRow())->status->toBe('done')->error_code->toBeNull()->and(apdWork())->toBe(0);
});

it('goes on from a step that was stored though the answer to its commit was lost, charged once', function (): void {
    $draft = apdOutlined($this->user);
    apdWrite($this->user, $draft);
    $lost = false;
    Event::listen(function (TransactionCommitted $event) use (&$lost): void {
        if (! $lost && $event->connectionName !== 'pgsql_admin' && apdRow()->step === 'row:2') {
            $lost = true;
            throw new RuntimeException('the server went before it answered');
        }
    });
    apdWork();

    expect($lost)->toBeTrue()
        ->and($this->writer->asked)->toBe(['outline', 'row 1', 'row 2', 'row 0', 'finish'])
        ->and(apdRow())->status->toBe('done')->error_code->toBeNull()
        ->and(apdUsed())->toBe(660);
});

it('shows a draft whose worker died as one to continue, and keeps what was written', function (): void {
    $draft = apdOutlined($this->user);
    apdOn(fn (AiPostDrafts $d): array => $d->write($this->user, $draft['ulid'], $draft['run']));
    $this->writer->during = fn (string $what) => $what === 'row 2' ? throw new Exception('killed') : null;
    apdWork(1);
    $job = Queue::pushed(WritePostStep::class)->last();
    // the worker is gone in the middle of the call: the row stays as the step's second transaction left it
    DB::connection('pgsql_admin')->table('ai_post_drafts')->update(['status' => 'writing', 'step_started_at' => now()->subSeconds(AiGateway::lockSeconds(AiTask::WritePost) - 5)]);
    expect(apdView($this->user)['status'])->toBe('writing');
    $this->travel(10)->seconds();
    $view = apdView($this->user);
    expect($view)->toMatchArray(['status' => 'failed', 'message' => __('entries.write_ai.err_fault')]);

    // the queue hands the job out once more and gives it up
    $job->failed(new Exception('attempted too many times'));
    expect(apdRow())->status->toBe('failed')->error_code->toBe('fault');
    $this->writer->during = null;
    apdOn(fn (AiPostDrafts $d): array => $d->resume($this->user, $view['ulid'], $view['run']));
    apdJob($job);   // the old job wakes up late
    apdWork();
    expect($this->writer->asked)->toBe(['outline', 'row 1', 'row 2', 'row 0', 'finish'])->and(apdUsed())->toBe(660);
});

it('asks for enough words for every row before it starts, and stops when they run out half way', function (): void {
    aiWordsPlan(119);
    expect(apdOn(fn (AiPostDrafts $d): array => $d->start($this->user, apdBrief(), null)))->toMatchArray(['ok' => false, 'draft' => null]);
    aiWordsPlan(120 + 539);
    $draft = apdOutlined($this->user);
    $refused = apdOn(fn (AiPostDrafts $d): array => $d->write($this->user, $draft['ulid'], $draft['run']));
    expect($refused['ok'])->toBeFalse()->and($refused['message'])->toContain('540')->toContain('539')->and(apdRow()->status)->toBe('outlined');

    aiWordsPlan(660);
    apdOn(fn (AiPostDrafts $d): array => $d->write($this->user, $draft['ulid'], $draft['run']));
    apdWork(1);
    aiWordsPlan(400);
    apdWork();
    $view = apdView($this->user);
    expect($view)->toMatchArray(['status' => 'stopped', 'message' => __('entries.write_ai.err_quota'), 'words_charged' => 300]);
    aiWordsPlan(660);
    apdOn(fn (AiPostDrafts $d): array => $d->resume($this->user, $draft['ulid'], $view['run']));
    apdWork();
    expect(apdView($this->user)['status'])->toBe('done')->and(apdUsed())->toBe(660);
});

it('asks again before every step who may and whether the website has it', function (string $change, string $code): void {
    $post = apdPost();
    $draft = apdOutlined($this->user, $post);
    apdOn(fn (AiPostDrafts $d): array => $d->write($this->user, $draft['ulid'], $draft['run']));
    apdWork(1);
    $admin = DB::connection('pgsql_admin');
    match ($change) {
        'feature' => apdSwitch(false),
        'service' => config(['bs-ai.write_post.enabled' => false]),
        'role' => $admin->table('model_has_roles')->where('model_id', $this->user->id)->delete(),
        'trash' => $admin->table('entries')->where('id', $post)->update(['deleted_at' => now()]),
        'suspended', 'provisioning' => $admin->table('sites')->where('id', 1)->update(['status' => $change]),
    };
    app(TeamContext::class)->forget();
    apdWork();

    expect($this->writer->asked)->toBe(['outline', 'row 1'])
        ->and(apdRow())->status->toBe('failed')->error_code->toBe($code)
        ->and(apdUsed())->toBe(300)
        ->and(apdOn(fn (AiPostDrafts $d): array => $d->resume($this->user->fresh(), $draft['ulid'], apdRow()->run)))->toMatchArray(['ok' => false, 'message' => __('entries.write_ai.err_'.$code)]);
})->with([['feature', 'plan'], ['service', 'off'], ['role', 'right'], ['trash', 'right'], ['suspended', 'site'], ['provisioning', 'site']]);

it('refuses the next step to a person whose platform role was taken away, in a worker that lives on', function (): void {
    $operator = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('super_admin'));
    app(TeamContext::class)->forget();
    $draft = apdOutlined($operator);
    apdWrite($operator, $draft);
    apdWork(1);
    DB::connection('pgsql_admin')->table('model_has_roles')->where('model_id', $operator->id)->delete();
    apdWork();

    expect($this->writer->asked)->toBe(['outline', 'row 1'])
        ->and(apdRow())->status->toBe('failed')->error_code->toBe('right')
        ->and(apdEvents())->toBe(['ok 120', 'ok 180'])->and(apdUsed())->toBe(300);
});

it('starts over no draft but the one the person saw', function (): void {
    $seen = apdOutlined($this->user);
    expect(apdOn(fn (AiPostDrafts $d): array => $d->discard($this->user, $seen['ulid'], $seen['run']))['ok'])->toBeTrue();
    $start = fn (string $topic, ?array $saw): array => apdOn(fn (AiPostDrafts $d): array => $d->start($this->user, apdBrief($topic), null, $saw));
    // cleared in another tab, with nothing in its place
    expect($start('Của thẻ cũ', $seen))->toMatchArray(['ok' => false, 'message' => __('entries.write_ai.err_gone'), 'draft' => null])->and(apdRow())->toBeNull();

    $other = apdOutlined($this->user);
    $before = apdRow();
    expect($other['run'])->toBe($seen['run'])->and($other['ulid'])->not->toBe($seen['ulid'])
        ->and($start('Của thẻ cũ', $seen))->toMatchArray(['ok' => false, 'message' => __('entries.write_ai.err_changed'), 'draft' => $other])
        ->and($start('Của thẻ cũ', null)['ok'])->toBeFalse()
        ->and(apdRow())->toEqual($before)->and(apdWork())->toBe(0)
        ->and($start('Mới', $other)['ok'])->toBeTrue();
});

it('starts over no draft that went on behind a tab that still says it waits or failed', function (string $shown): void {
    apdOutlined($this->user);
    $now = apdView($this->user);
    $before = apdRow();
    // the outline came back without a new run: only the status tells the two apart
    expect(apdOn(fn (AiPostDrafts $d): array => $d->start($this->user, apdBrief('Khác'), null, [...$now, 'status' => $shown])))
        ->toMatchArray(['ok' => false, 'message' => __('entries.write_ai.err_landed'), 'draft' => $now])
        ->and(apdRow())->toEqual($before)->and(apdWork())->toBe(0);
})->with(['outline_queued', 'failed']);

it('lets another draft of the website that waits go first, and no other', function (?string $status, int $since, int $site, bool $waits): void {
    $draft = apdOutlined($this->user);
    if ($status !== null) {
        apdPut(apdMember($site), ['status' => $status, 'step' => $status === 'queued' ? 'row:1' : 'outline', 'step_started_at' => now()->subSeconds($since)], $site);
    }
    apdWrite($this->user, $draft);
    expect(Queue::pushed(WritePostStep::class)->last()->delay)->toBeNull();
    apdWork(1);
    $next = Queue::pushed(WritePostStep::class)->last();

    // the longest wait of a step put back is 13 seconds
    expect($next->step)->toBe('row:2')->and($waits ? $next->delay > 13 : $next->delay === null)->toBeTrue();
})->with([
    'a row waits' => ['queued', 60, 1, true],
    'an outline waits' => ['outline_queued', 60, 1, true],
    'none' => [null, 0, 1, false],
    'one rests' => ['outlined', 60, 1, false],
    'one died waiting' => ['queued', 3600, 1, false],
    'one of another website' => ['queued', 60, 2, false],
]);

it('asks nothing while the website is paused after repeated failures', function (): void {
    $draft = apdOutlined($this->user);
    apdWrite($this->user, $draft);
    $ai = app(AiGateway::class);
    for ($i = 0; $i < 5; $i++) {
        $ai->failed(AiTask::WritePost, 1);
    }
    apdWork();
    $view = apdView($this->user);
    expect($view)->toMatchArray(['status' => 'failed', 'message' => __('entries.write_ai.err_paused')])
        ->and($this->writer->asked)->toBe(['outline'])->and(apdEvents())->toBe(['ok 120']);

    $ai->clearPause(AiTask::WritePost, 1);
    apdWrite($this->user, $view);
    apdWork();
    expect(apdView($this->user)['status'])->toBe('done');
});

it('puts a step back while another part of the customer holds the words, and writes it once they are free', function (): void {
    aiWordsPlan(660);
    $draft = apdOutlined($this->user);
    apdWrite($this->user, $draft);
    $holds = DB::connection('pgsql_admin')->table('ai_usage_holds');
    $holds->insert(['ulid' => (string) Str::ulid(), 'site_id' => 2, 'period' => now('Asia/Ho_Chi_Minh')->startOfMonth()->toDateString(), 'book' => 'words', 'units' => 500, 'expires_at' => now()->addMinutes(5)]);
    apdWork(1);
    expect(apdView($this->user))->toMatchArray(['status' => 'queued', 'message' => ''])
        ->and(Queue::pushed(WritePostStep::class)->last()->delay)->toBeGreaterThanOrEqual(8)->toBeLessThanOrEqual(13)
        ->and($this->writer->asked)->toBe(['outline'])->and(apdEvents())->toBe(['ok 120']);

    DB::connection('pgsql_admin')->table('ai_usage_holds')->delete();
    apdWork();
    expect(apdView($this->user)['status'])->toBe('done')->and(apdUsed())->toBe(660);
});

it('stops for the quota when the words left run out before a step could end', function (): void {
    aiWordsPlan(120);
    try {
        $draft = apdOutlined($this->user);
        apdLot(540, AiGateway::holdSeconds(AiTask::WritePost) - 60);
        apdWrite($this->user, $draft);
        apdWork();
        expect(apdView($this->user))->toMatchArray(['status' => 'stopped', 'message' => __('entries.write_ai.err_quota'), 'words_charged' => 120])
            ->and($this->writer->asked)->toBe(['outline'])->and(apdUsed())->toBe(120);
    } finally {
        resetAiLedger();
        DB::connection('pgsql_admin')->statement('truncate billing_checkouts, billing_items restart identity cascade');
    }
});

it('keeps and charges no text whose words are no longer held when it lands', function (): void {
    $draft = apdOutlined($this->user);
    apdWrite($this->user, $draft);
    $this->writer->during = fn (): int => DB::connection('pgsql_admin')->table('ai_usage_holds')->update(['expires_at' => now()->subSecond()]);
    apdWork();
    $view = apdView($this->user);

    expect($view)->toMatchArray(['status' => 'failed', 'message' => __('entries.write_ai.err_expired'), 'words_charged' => 120])
        ->and(array_column($view['rows'], 'written'))->toBe([false, false, false])
        ->and($this->writer->asked)->toBe(['outline', 'row 1'])
        ->and(apdEvents())->toBe(['ok 120', 'skipped 0 expired'])->and(apdUsed())->toBe(120);
});

it('records no call when the writer made none', function (PostWriterFailure $failure, string $code): void {
    $draft = apdOutlined($this->user);
    apdWrite($this->user, $draft);
    $this->writer->during = fn () => throw new PostWriterException($failure);
    apdWork();

    expect(apdView($this->user))->toMatchArray(['status' => 'failed', 'message' => __('entries.write_ai.err_'.$code), 'words_charged' => 120])
        ->and(apdEvents())->toBe(['ok 120'])->and(apdUsed())->toBe(120)
        ->and(RateLimiter::attempts('ai-write_post-fail:1'))->toBe(0)
        ->and(DB::connection('pgsql_admin')->table('ai_usage_holds')->count())->toBe(0);
})->with([[PostWriterFailure::Off, 'off'], [PostWriterFailure::Refused, 'refused']]);

it('stops a row being written anew: nothing is written while it waits, and what was running still lands', function (): void {
    $draft = apdOutlined($this->user);
    apdWrite($this->user, $draft);
    apdWork();
    $before = apdRow()->sections;
    $again = fn (): array => apdOn(fn (AiPostDrafts $d): array => $d->rewriteRow($this->user, $draft['ulid'], apdRow()->run, 1));
    $stop = fn (): array => apdOn(fn (AiPostDrafts $d): array => $d->stop($this->user, $draft['ulid'], apdRow()->run));

    expect($again()['draft']['status'])->toBe('queued')->and($stop()['draft']['status'])->toBe('done');
    apdWork();
    expect($this->writer->asked)->toBe(['outline', 'row 1', 'row 2', 'row 0', 'finish'])
        ->and(apdRow()->sections)->toBe($before)->and(apdUsed())->toBe(660);

    $this->writer->times = 2;
    $this->writer->during = function () use ($stop): void {
        expect($stop()['draft']['status'])->toBe('stopped');
    };
    $again();
    apdWork();
    $view = apdView($this->user);
    expect($view)->toMatchArray(['status' => 'done', 'message' => '', 'words_charged' => 660 + 180])
        ->and(substr_count($view['rows'][1]['blocks'][0]['text'], 'chữ1'))->toBe(60)
        ->and(apdUsed())->toBe(660 + 180);
});

it('shows a draft that waited longer than a step is put back for as one to continue', function (): void {
    $draft = apdOutlined($this->user);
    apdWrite($this->user, $draft);
    $longest = WritePostStep::WAIT_SECONDS + AiGateway::lockSeconds(AiTask::WritePost);
    DB::connection('pgsql_admin')->table('ai_post_drafts')->update(['step_started_at' => now()->subSeconds($longest - 5)]);
    expect(apdView($this->user)['status'])->toBe('queued');
    $this->travel(10)->seconds();
    $view = apdView($this->user);
    expect($view)->toMatchArray(['status' => 'failed', 'message' => __('entries.write_ai.err_fault')]);

    apdWrite($this->user, $view);
    apdWork();
    expect(apdView($this->user)['status'])->toBe('done')
        ->and($this->writer->asked)->toBe(['outline', 'row 1', 'row 2', 'row 0', 'finish'])->and(apdUsed())->toBe(660);
});

it('gives up a step no worker took until the draft read as died: nothing is asked or charged, and it can be continued', function (): void {
    $draft = apdOutlined($this->user);
    apdWrite($this->user, $draft);
    DB::connection('pgsql_admin')->table('ai_post_drafts')->update(['step_started_at' => now()->subSeconds(WritePostStep::WAIT_SECONDS + AiGateway::lockSeconds(AiTask::WritePost) + 5)]);
    apdWork();
    expect(apdRow())->toMatchObject(['status' => 'failed', 'error_code' => 'fault', 'sections' => '[]', 'words_charged' => 120])
        ->and($this->writer->asked)->toBe(['outline'])->and(apdUsed())->toBe(120)
        ->and(DB::connection('pgsql_admin')->table('ai_usage_holds')->count())->toBe(0);

    apdWrite($this->user, apdView($this->user));
    apdWork();
    expect(apdView($this->user)['status'])->toBe('done')->and(apdUsed())->toBe(660);
});

it('remembers of a stopped row since when it was written until it came in, and nothing of one that only waited', function (): void {
    $draft = apdOutlined($this->user);
    apdWrite($this->user, $draft);
    apdWork();
    $stop = function (): ?string {
        apdOn(fn (AiPostDrafts $d): array => $d->stop($this->user, apdRow()->ulid, apdRow()->run));

        return apdRow()->step_started_at;
    };
    $again = fn (): array => apdOn(fn (AiPostDrafts $d): array => $d->rewriteRow($this->user, $draft['ulid'], apdRow()->run, 1));
    $again();
    expect($stop())->toBeNull();
    apdWork();
    $since = null;
    $this->writer->during = function () use ($stop, &$since): void {
        $since = $stop();
    };
    $again();
    apdWork();
    expect($since)->not->toBeNull()->and(apdRow())->toMatchObject(['status' => 'done', 'step_started_at' => null]);
});

it('refuses to start without the plan, the right, or for a page and a legal document', function (): void {
    $start = fn (User $user, ?int $entry = null): string => apdOn(fn (AiPostDrafts $d): array => $d->start($user, apdBrief(), $entry))['message'];
    $page = app(Tenancy::class)->enter(1, fn (): int => Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => []])->id);
    $legal = apdPost();
    app(Tenancy::class)->enter(1, function () use ($legal): void {
        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        ContentSection::query()->create(['key' => LegalDocumentSection::KEY, 'label' => 'Văn bản', 'entry_type' => 'post', 'taxonomy_id' => $category->id, 'permission_prefix' => 'entries', 'sort_order' => 2]);
        Entry::query()->findOrFail($legal)->assignCategories([$category->id]);
    });
    $reader = apdMember(1, ['entries.view'], 'reader-apd');

    expect($start($this->user, $page))->toBe(__('entries.write_ai.err_right'))
        ->and($start($this->user, $legal))->toBe(__('entries.write_ai.err_legal'))
        ->and($start($this->user, apdPost(2)))->toBe(__('entries.write_ai.err_right'))
        ->and($start($reader))->toBe(__('entries.write_ai.err_right'))
        ->and(FeatureRegistry::default('ai.write_post'))->toBeFalse();
    apdSwitch(false);
    expect($start($this->user))->toBe(__('entries.write_ai.err_plan'))->and(apdRow())->toBeNull();
    Queue::assertNothingPushed();
});

it('spends no words on a post in a section the plan only lets be read, and keeps what was written', function (): void {
    config(['tenancy.writes_by_plan' => true]);
    apdGive('sections.news', true);
    $post = apdPost();
    app(Tenancy::class)->enter(1, function () use ($post): void {
        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        ContentSection::query()->create(['key' => 'news', 'label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $category->id, 'permission_prefix' => 'entries', 'sort_order' => 1]);
        Entry::query()->findOrFail($post)->assignCategories([$category->id]);
    });
    $draft = apdOutlined($this->user, $post);
    apdWrite($this->user, $draft);
    apdWork(1);
    apdGive('sections.news', false);
    apdWork();
    $kept = apdView($this->user, $post);

    expect($this->writer->asked)->toBe(['outline', 'row 1'])
        ->and(apdRow())->status->toBe('failed')->error_code->toBe('section')
        ->and(apdUsed())->toBe(300)
        ->and(array_column($kept['rows'], 'written'))->toBe([false, true, false])
        ->and(apdOn(fn (AiPostDrafts $d): array => $d->resume($this->user, $draft['ulid'], $kept['run'])))->toMatchArray(['ok' => false, 'message' => __('entries.write_ai.err_section')])
        ->and(apdOn(fn (AiPostDrafts $d): array => $d->start($this->user, apdBrief(), $post, $kept)))->toMatchArray(['ok' => false, 'message' => __('entries.write_ai.err_section')])
        ->and(apdUsed())->toBe(300);
});

it('starts no new post on a website with no place left for one, while the posts it has are still written', function (): void {
    $post = apdPost();
    apdGive('trial.entries_max', 1);
    $start = fn (?int $entry): array => apdOn(fn (AiPostDrafts $d): array => $d->start($this->user, apdBrief(), $entry));

    expect($start(null))->toMatchArray(['ok' => false, 'message' => __('entries.write_ai.err_room')])
        ->and(apdRow())->toBeNull()->and(apdUsed())->toBe(0);
    Queue::assertNothingPushed();
    expect($start($post)['ok'])->toBeTrue();
    apdGive('trial.entries_max', 2);
    apdWork();
    expect($start(null)['ok'])->toBeTrue();
});

it('refuses a brief over its limits, in a language the website does not have, or with a character the database cannot store, before anything is held', function (): void {
    foreach ([apdBrief(''), apdBrief(str_repeat('a', 301)), apdBrief(language: 'en'), apdBrief("Thép\0")] as $brief) {
        expect(apdOn(fn (AiPostDrafts $d): array => $d->start($this->user, $brief, null)))->toMatchArray(['ok' => false, 'message' => __('entries.write_ai.err_refused')]);
    }
    expect(apdRow())->toBeNull();
});

it('keeps an edited outline with the person\'s own words marked, until a row is written', function (): void {
    $draft = apdOutlined($this->user);
    $rows = [new PostOutlineRow('Giá 45 triệu', '', [], 25, own: ['Đạt ISO 9001']), new PostOutlineRow('Cách chọn', 'Chọn thế nào?', [], 40, own: ['99%'])];
    $edited = apdOn(fn (AiPostDrafts $d): array => $d->editOutline($this->user, $draft['ulid'], $draft['run'], $rows));
    expect($edited['ok'])->toBeTrue()->and($edited['draft'])->toMatchArray(['estimate' => 65 * 6, 'outline_to_read' => []])
        ->and(json_decode(apdRow()->outline, true)['rows'][0]['own'])->toBe(['Giá 45 triệu'])
        ->and(json_decode(apdRow()->outline, true)['rows'][1]['own'])->toBe([])
        ->and(json_decode(apdRow()->outline_written, true)['outline']['rows'])->toHaveCount(3)
        ->and(apdOn(fn (AiPostDrafts $d): array => $d->editOutline($this->user, $draft['ulid'], $draft['run'], $rows))['message'])->toBe(__('entries.write_ai.err_changed'))
        ->and(apdOn(fn (AiPostDrafts $d): array => $d->editOutline($this->user, $draft['ulid'], $edited['draft']['run'], []))['problem']->field)->toBe('outline');
    apdOn(fn (AiPostDrafts $d): array => $d->write($this->user, $draft['ulid'], $edited['draft']['run']));
    apdWork();
    $done = apdView($this->user);
    expect($done['status'])->toBe('done')
        ->and(apdOn(fn (AiPostDrafts $d): array => $d->editOutline($this->user, $draft['ulid'], $done['run'], $rows))['message'])->toBe(__('entries.write_ai.err_outline_fixed'));
});

it('writes one row anew from its old text, and leaves the old text when that fails', function (): void {
    $draft = apdOutlined($this->user);
    apdOn(fn (AiPostDrafts $d): array => $d->write($this->user, $draft['ulid'], $draft['run']));
    apdWork();
    $again = fn (int $row): array => apdOn(fn (AiPostDrafts $d): array => $d->rewriteRow($this->user, $draft['ulid'], apdRow()->run, $row));
    $this->writer->during = fn () => throw new PostWriterException(PostWriterFailure::Provider);
    $before = apdRow()->sections;
    expect($again(9)['message'])->toBe(__('entries.write_ai.err_no_row'))->and($again(1)['ok'])->toBeTrue();
    apdWork();
    expect(apdRow()->sections)->toBe($before)->and(apdRow()->status)->toBe('done')->and(apdRow()->error_code)->toBe('answer')->and(apdUsed())->toBe(660);

    $this->writer->during = null;
    $again(0);
    apdWork();
    $with = end($this->writer->with);
    expect($with['replaced'])->toContain('chữ0')->and($with['digest'])->toContain('chữ1')->not->toContain('chữ0')
        ->and(apdRow()->status)->toBe('done')->and(apdRow()->error_code)->toBeNull()->and(apdUsed())->toBe(660 + 120);
});

it('puts a step back while no slot is free, and gives up after half an hour', function (): void {
    $draft = apdOutlined($this->user);
    apdOn(fn (AiPostDrafts $d): array => $d->write($this->user, $draft['ulid'], $draft['run']));
    $slot = app(AiGateway::class)->acquire(AiTask::WritePost, 1, 'other');
    expect($slot)->toBeInstanceOf(AiSlot::class);
    $before = Queue::pushed(WritePostStep::class)->count();
    apdWork(1);
    $back = Queue::pushed(WritePostStep::class)->last();
    expect(Queue::pushed(WritePostStep::class)->count())->toBe($before + 1)
        ->and($back->delay)->toBeGreaterThanOrEqual(8)->toBeLessThanOrEqual(13)
        ->and(apdView($this->user)['status'])->toBe('queued')->and($this->writer->asked)->toBe(['outline']);

    apdJob(new WritePostStep($back->siteId, $back->draftId, $back->run, $back->step, now()->subSeconds(WritePostStep::WAIT_SECONDS)->getTimestamp()));
    expect(apdView($this->user))->toMatchArray(['status' => 'failed', 'message' => __('entries.write_ai.err_busy')]);
    $slot->release();
});

it('answers a draft stored in an older shape as one to start again', function (): void {
    $draft = apdOutlined($this->user);
    DB::connection('pgsql_admin')->table('ai_post_drafts')->update(['outline' => json_encode(['items' => []])]);
    expect(apdView($this->user))->toMatchArray(['status' => 'failed', 'message' => __('entries.write_ai.err_unreadable'), 'rows' => []])
        ->and(apdOn(fn (AiPostDrafts $d): array => $d->write($this->user, $draft['ulid'], $draft['run']))['message'])->toBe(__('entries.write_ai.err_unreadable'))
        ->and(apdOn(fn (AiPostDrafts $d): array => $d->start($this->user, apdBrief(), null, [...$draft, 'status' => 'failed']))['ok'])->toBeTrue();
    DB::connection('pgsql_admin')->table('ai_post_drafts')->update(['brief' => json_encode(['old' => 1])]);
    apdWork();
    expect(apdRow())->status->toBe('failed')->error_code->toBe('unreadable');
});

it('deletes a draft seven days after its last change, and with its person or its post', function (): void {
    $this->freezeSecond(); // «seven days later» is counted from the draft's own second
    $post = apdPost();
    apdOutlined($this->user, $post);
    $this->travel(7)->days();
    $this->artisan('ai:purge-drafts')->assertSuccessful();
    expect(apdRow())->not->toBeNull();
    $this->travel(1)->minutes();
    $this->artisan('ai:purge-drafts')->expectsOutputToContain('Purged 1 AI post draft(s)')->assertSuccessful();
    expect(apdRow())->toBeNull()
        ->and(collect(app(Schedule::class)->events())->contains(fn ($event): bool => str_contains((string) $event->command, 'ai:purge-drafts') && $event->expression === '48 18 * * *'))->toBeTrue();

    $admin = DB::connection('pgsql_admin');
    foreach (['entries' => $post, 'users' => $this->user->id] as $table => $id) {
        DB::connection('pgsql_admin')->table('ai_post_drafts')->delete();
        app(Tenancy::class)->enter(1, fn () => (new AiPostDraft(['ulid' => (string) Str::ulid(), 'site_id' => 1, 'user_id' => $this->user->id, 'entry_id' => $table === 'entries' ? $id : null, 'locale' => 'vi']))
            ->put(['status' => 'done', 'step' => 'finish', 'brief' => apdBrief()->toStorage()]));
        expect(apdRow())->not->toBeNull();
        $admin->table($table)->where('id', $id)->delete();
        expect(apdRow())->toBeNull($table);
    }
});

it('deletes every expired draft of a website, however many, and no other', function (): void {
    apdExpired($this->user, 401);
    apdPut($this->user, []);
    $this->artisan('ai:purge-drafts')->expectsOutputToContain('Purged 401 AI post draft(s), 0 site(s) failed')->assertSuccessful();
    expect(DB::connection('pgsql_admin')->table('ai_post_drafts')->pluck('locale')->all())->toBe(['vi']);
});

it('goes on past a website whose drafts cannot be deleted, and says so', function (): void {
    apdExpired($this->user, 1);
    apdExpired($this->user, 2, 2);
    $admin = DB::connection('pgsql_admin');
    $admin->statement("create function apd_kept() returns trigger language plpgsql as 'begin raise exception ''kept''; end'");
    try {
        $admin->statement('create trigger apd_kept before delete on ai_post_drafts for each row when (old.site_id = 1) execute function apd_kept()');
        $this->artisan('ai:purge-drafts')->expectsOutputToContain('Purged 2 AI post draft(s), 1 site(s) failed')->assertFailed();
    } finally {
        $admin->statement('drop function apd_kept() cascade');
    }
    expect($admin->table('ai_post_drafts')->pluck('site_id')->all())->toBe([1]);
});

it('waits longer for a job than a job may run, and lets a job run longer than its slot lasts', function (): void {
    $job = new WritePostStep(1, 1, 1, 'outline', 0);
    $connection = config('queue.connections.'.$job->connection);
    $supervisor = config('horizon.defaults.supervisor-ai');
    expect($connection['driver'])->toBe('redis')
        ->and($connection['retry_after'])->toBeGreaterThan($job->timeout)
        ->and($job->timeout)->toBeGreaterThan(AiGateway::lockSeconds(AiTask::WritePost))
        ->and($supervisor)->toMatchArray(['connection' => $job->connection, 'queue' => [$job->queue], 'timeout' => $job->timeout, 'tries' => 1])
        ->and(config('horizon.environments.production.supervisor-ai.maxProcesses'))->toBe(3)
        ->and(config('horizon.environments.local.supervisor-ai.maxProcesses'))->toBe(1);
});

it('has a sentence in every language for every code', function (): void {
    foreach (['off', 'site', 'plan', 'right', 'legal', 'change_locked', 'scheduled_later', 'section', 'room', 'refused', 'one', 'gone', 'changed', 'outline_fixed', 'outline_refused', 'no_row', 'unreadable', 'quota', 'paused', 'busy', 'answer', 'expired', 'fault'] as $code) {
        foreach (['vi', 'en', 'zh', 'ja'] as $locale) {
            expect(trans()->hasForLocale('entries.write_ai.err_'.$code, $locale))->toBeTrue("{$locale} {$code}");
        }
    }
});

it('says what the editor\'s own save says about a locked post or a language that is off', function (): void {
    foreach (['approved_later' => 'entries.err_approved_later', 'language' => 'entries.change_err_locale_disabled'] as $code => $key) {
        expect(AiPostDrafts::sentence($code))->toBe(__($key))->not->toBe($key);
    }
});

it('writes in no language the website has off', function (): void {
    expect(apdOn(fn (AiPostDrafts $d): ?string => $d->refusal($this->user, null, 'fr')))->toBe('language')
        ->and(apdOn(fn (AiPostDrafts $d): ?string => $d->refusal($this->user, null, 'vi')))->toBeNull();
});

it('gives a post the draft named, never one started over since, and no second one of the same person and language', function (): void {
    $post = apdPost();
    apdPut($this->user, ['entry_id' => $post]);
    apdPut($this->user, []);
    $waits = DB::connection('pgsql_admin')->table('ai_post_drafts')->whereNull('entry_id')->value('ulid');
    $tie = fn (int $to, mixed $saw) => apdOn(fn (AiPostDrafts $d) => $d->tie($this->user, $saw, Entry::query()->whereKey($to)->firstOrFail(), 'vi'));
    $of = fn (string $ulid): ?int => DB::connection('pgsql_admin')->table('ai_post_drafts')->where('ulid', $ulid)->value('entry_id');
    $tie($post, $waits);
    expect($of($waits))->toBeNull();
    $free = apdPost();
    foreach ([null, 'x', [$waits], ['ulid' => $waits]] as $other) {
        $tie($free, $other);
        expect($of($waits))->toBeNull();
    }
    $seen = apdView($this->user);
    $started = apdOn(fn (AiPostDrafts $d): array => $d->start($this->user, apdBrief('Bài khác'), null, $seen));
    expect($started['ok'])->toBeTrue();
    $now = $started['draft']['ulid'];
    $tie($free, $waits);
    expect($now)->not->toBe($waits)->and($of($now))->toBeNull();
    $tie($free, $now);
    expect($of($now))->toBe($free);
});

it('fails closed on the table, keeps one draft per post and language, and goes away and comes back', function (): void {
    $insert = fn (array $with = []): int => DB::connection('pgsql_admin')->table('ai_post_drafts')->insertGetId([...['ulid' => (string) Str::ulid(), 'site_id' => 1, 'user_id' => $this->user->id, 'locale' => 'vi', 'status' => 'done', 'step' => 'finish', 'brief' => '{}', 'expires_at' => now()], ...$with]);
    $insert();
    expect(fn () => $insert())->toThrow(UniqueConstraintViolationException::class)
        ->and(fn () => $insert(['locale' => 'en', 'status' => 'odd']))->toThrow(QueryException::class)
        ->and(DB::table('ai_post_drafts')->count())->toBe(0)
        ->and(app(Tenancy::class)->enter(2, fn (): int => DB::table('ai_post_drafts')->count()))->toBe(0)
        ->and(app(Tenancy::class)->enter(1, fn (): int => DB::table('ai_post_drafts')->count()))->toBe(1)
        ->and(EdgeCachePurges::NOT_SHOWN)->toContain('ai_post_drafts');

    $shape = fn (): array => DB::connection('pgsql_admin')->select("select indexdef as d from pg_indexes where tablename = 'ai_post_drafts' union all select policyname || qual || with_check from pg_policies where tablename = 'ai_post_drafts' union all select relrowsecurity::text || relforcerowsecurity::text from pg_class where relname = 'ai_post_drafts' order by 1");
    $before = $shape();
    $migration = require base_path('database/migrations/2168_01_01_000000_create_ai_post_drafts_table.php');
    // the runs over a draft point at it: that table goes first and comes back last
    $runs = require base_path('database/migrations/2191_01_01_000000_create_ai_text_runs_table.php');
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    try {
        DB::transaction(fn () => $runs->down());
        DB::transaction(fn () => $migration->down());
        expect(DB::scalar("select to_regclass('public.ai_post_drafts') is null"))->toBeTrue();
    } finally {
        DB::transaction(fn () => $migration->up());
        DB::transaction(fn () => $runs->up());
        DB::setDefaultConnection($default);
    }
    expect($shape())->toEqual($before)->and($before)->toHaveCount(8);
});

it('estimates a post before and after its outline, and reads its price from the configuration', function (): void {
    expect(AiPostDrafts::estimate(apdBrief()))->toBe(120 + 600 * 6)
        ->and(AiPostDrafts::estimate(apdBrief(), apdOutline(), [1 => true]))->toBe(60 * 6);
    config(['bs-ai.write_post.words_per_word' => 0]);
    expect(AiPostDrafts::wordsPerWord())->toBe(1)->and(AiWordQuota::words(['một hai ba']))->toBe(3);
});
