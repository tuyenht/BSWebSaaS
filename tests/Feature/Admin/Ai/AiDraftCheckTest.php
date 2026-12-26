<?php

declare(strict_types=1);

use App\Modules\Admin\Jobs\EditTextStep;
use App\Modules\Admin\Jobs\WritePostStep;
use App\Modules\Admin\Models\AiPostDraft;
use App\Modules\Admin\Support\Ai\AiDraftCheck;
use App\Modules\Admin\Support\Ai\AiDraftForm;
use App\Modules\Admin\Support\Ai\AiPostDrafts;
use App\Modules\Admin\Support\Ai\AiTextOffer;
use App\Modules\Admin\Support\Ai\AiTextRuns;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Validation\EntryContentRules;
use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\AiUsageMeter;
use App\Modules\Shared\Ai\Checks\Passage;
use App\Modules\Shared\Ai\Checks\PassageKind as CheckKind;
use App\Modules\Shared\Ai\Checks\PassageRefusal;
use App\Modules\Shared\Ai\Editing\CallVerdict;
use App\Modules\Shared\Ai\Editing\CheckRequest;
use App\Modules\Shared\Ai\Editing\EditedPassage;
use App\Modules\Shared\Ai\Editing\EditedText;
use App\Modules\Shared\Ai\Editing\EditPlace;
use App\Modules\Shared\Ai\Editing\EditRequest;
use App\Modules\Shared\Ai\Editing\PassageKind;
use App\Modules\Shared\Ai\Editing\TextVerdict;
use App\Modules\Shared\Ai\Writing\PostAudience;
use App\Modules\Shared\Ai\Writing\PostBlock;
use App\Modules\Shared\Ai\Writing\PostBlockKind;
use App\Modules\Shared\Ai\Writing\PostBrief;
use App\Modules\Shared\Ai\Writing\PostKind;
use App\Modules\Shared\Ai\Writing\PostLength;
use App\Modules\Shared\Ai\Writing\PostLink;
use App\Modules\Shared\Ai\Writing\PostOutline;
use App\Modules\Shared\Ai\Writing\PostOutlineRow;
use App\Modules\Shared\Ai\Writing\PostTone;
use App\Modules\Shared\Ai\Writing\WrittenFinish;
use App\Modules\Shared\Ai\Writing\WrittenSection;
use App\Modules\Shared\Contracts\TextEditor;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Workflow\Actions\InstantiateWorkflow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * The check of a finished draft of the panel (AiDraftCheck): scores counted from the text alone, the free fixes, a
 * run of paid ones, its texts put into the draft and taken out again, and the one question asked of the model. The
 * editor is a fake behind the contract and the jobs are run by hand.
 */

/** Writes «mới N» for every passage asked for, or what $answer makes of it. */
final class AdckEditor implements TextEditor
{
    public int $edits = 0;

    public int $checks = 0;

    public ?Closure $during = null;

    /** @var Closure(int): string|null */
    public ?Closure $answer = null;

    /** @var list<int> */
    public array $unanswered = [];

    public CallVerdict $call = CallVerdict::Real;

    public function edit(EditRequest $request, ?AiUsageMeter $meter = null): EditedText
    {
        $this->edits++;
        $meter?->add(1000, 500);
        if ($this->during !== null) {
            ($this->during)();
        }
        $place = $request->instruction->place();

        return new EditedText(array_values(array_map(
            fn (int $n): EditedPassage => new EditedPassage($n, $place, $place === EditPlace::Instead ? $request->asked()[$n]->kind : PassageKind::Text, $this->answer === null ? "mới{$n}" : ($this->answer)($n)),
            array_keys($request->asked()),
        )));
    }

    public function check(CheckRequest $request, ?AiUsageMeter $meter = null): TextVerdict
    {
        $this->checks++;
        $meter?->add(1000, 500);
        if ($this->during !== null) {
            ($this->during)();
        }

        return new TextVerdict($this->unanswered, [], $this->call, null);
    }
}

/** An answer of 20 to 60 words that nothing is wrong with. */
const ADCK_GOOD = 'Khung nhà xưởng làm bằng loại này bền và nhẹ, nên thợ dựng nhanh hơn và ít phải sơn lại. Chủ nhà tính được chi phí ngay từ đầu trước khi mua.';

/** One sentence of $words words. */
function adckLong(int $words): string
{
    return 'Câu '.implode(' ', array_fill(0, $words - 1, 'chữ')).'.';
}

/** @param  list<string>  $can */
function adckMember(int $site = 1, array $can = ['entries.view', 'entries.create', 'entries.edit.any']): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'editor-adck', $can));
    app(TeamContext::class)->forget();

    return $user;
}

/** $anew: as a request of its own; false while a job runs, which goes on with what it holds. */
function adckOn(Closure $do, int $site = 1, bool $anew = true): mixed
{
    if ($anew) {
        app()->forgetScopedInstances();
    }
    try {
        return app(Tenancy::class)->enter($site, fn (): mixed => $do(app(AiDraftCheck::class)));
    } finally {
        app(TeamContext::class)->forget();
    }
}

function adckSwitch(bool $on, string $key = 'ai.write_post'): void
{
    DB::connection('pgsql_admin')->table('site_features')->upsert(
        [['site_id' => 1, 'feature_key' => $key, 'value' => json_encode($on), 'created_at' => now(), 'updated_at' => now()]],
        ['site_id', 'feature_key'], ['value', 'updated_at'],
    );
    app()->forgetScopedInstances();
}

/**
 * A finished draft: a content row per list of paragraphs. By default two of its paragraphs are one long sentence.
 *
 * @param  list<list<string>>|null  $rows
 * @param  list<PostLink>  $links
 */
function adckDraft(User $user, ?array $rows = null, string $keyword = '', array $links = [], string $excerpt = 'Cách chọn khung cho nhà xưởng nhỏ, bền và vừa túi tiền.', ?int $entry = null, string $status = 'done', string $notes = '', string $language = 'vi'): AiPostDraft
{
    $rows ??= [[ADCK_GOOD, adckLong(35)], [ADCK_GOOD, adckLong(41)]];
    $outline = new PostOutline(array_map(static fn (int $i): PostOutlineRow => new PostOutlineRow('Mục '.['một', 'hai', 'ba'][$i % 3], 'Câu hỏi '.['một', 'hai', 'ba'][$i % 3].'?', [], 80), array_keys($rows)));
    $brief = new PostBrief('Chọn khung nhà xưởng', PostKind::Guide, PostAudience::cases()[0], PostTone::cases()[0], PostLength::Short, $language, keyword: $keyword, notes: $notes, links: $links);

    return app(Tenancy::class)->enter(1, function () use ($user, $rows, $outline, $brief, $excerpt, $entry, $status, $language): AiPostDraft {
        $draft = new AiPostDraft(['ulid' => (string) Str::ulid(), 'site_id' => 1, 'user_id' => $user->id, 'entry_id' => $entry, 'locale' => $language]);
        $draft->put([
            'status' => $status, 'step' => 'finish', 'run' => 1, 'words_charged' => 0, 'brief' => $brief->toStorage(), 'outline' => $outline->toStorage(),
            'outline_written' => ['outline' => $outline->toStorage(), 'to_read' => []],
            'sections' => array_map(static fn (array $texts): array => (new WrittenSection(array_map(static fn (string $text): PostBlock => new PostBlock(PostBlockKind::Paragraph, text: $text), $texts)))->toStorage(), $rows),
            'finish' => (new WrittenFinish(['Chọn khung nhà xưởng nhỏ'], $excerpt))->toStorage(),
        ]);

        return $draft;
    });
}

/** @return array<string, mixed>|null */
function adckView(User $user, AiPostDraft $draft, AiDraftForm $form = new AiDraftForm): ?array
{
    return adckOn(fn (AiDraftCheck $c): ?array => $c->view($user, $draft->ulid, $form));
}

/** @return array<string, mixed>|null */
function adckOne(array $view, string $key, string $of = 'criteria'): ?array
{
    return array_find($view[$of], static fn (array $one): bool => $one['key'] === $key);
}

/** Start the fixes, by default at the price the view shows for all of them. */
function adckStart(User $user, AiPostDraft $draft, ?array $keys = null, ?int $most = null): array
{
    $view = adckView($user, $draft);

    return adckOn(fn (AiDraftCheck $c): array => $c->start($user, $draft->ulid, $keys ?? $view['all']['keys'], $most ?? $view['all']['most'], $view['print'], $view['fixes']['saw'] ?? null));
}

function adckApply(User $user, AiPostDraft $draft, ?string $key = null): array
{
    $saw = adckView($user, $draft)['fixes']['saw'] ?? null;

    return adckOn(fn (AiDraftCheck $c): array => $c->apply($user, $draft->ulid, $saw, $key));
}

function adckUndo(User $user, AiPostDraft $draft, string $key): array
{
    $saw = adckView($user, $draft)['fixes']['saw'] ?? null;

    return adckOn(fn (AiDraftCheck $c): array => $c->undo($user, $draft->ulid, $saw, $key));
}

function adckAsk(User $user, AiPostDraft $draft): array
{
    $saw = adckView($user, $draft)['reading']['saw'] ?? null;

    return adckOn(fn (AiDraftCheck $c): array => $c->ask($user, $draft->ulid, $saw));
}

/** Run the jobs queued and not run yet, the ones they queue too. */
function adckWork(): void
{
    static $done = null;
    $done ??= new WeakMap;
    for ($ran = 0; $ran < 30; $ran++) {
        $next = Queue::pushed(EditTextStep::class)->first(fn (EditTextStep $job): bool => ! isset($done[$job]));
        if ($next === null) {
            return;
        }
        $done[$next] = true;
        app()->forgetScopedInstances();
        app()->call([$next, 'handle']);
        app()->forgetScopedInstances();
    }
}

/** The paragraphs of the draft as it is stored now, by row. @return list<list<string>> */
function adckTexts(AiPostDraft $draft): array
{
    $stored = json_decode((string) DB::connection('pgsql_admin')->table('ai_post_drafts')->where('id', $draft->id)->value('sections'), true);

    return array_map(static fn (array $section): array => array_column($section['blocks'], 'text'), $stored);
}

/** Put $text in the place of paragraph $block of row $row, as another tab does. */
function adckType(AiPostDraft $draft, int $row, int $block, string $text): void
{
    $table = DB::connection('pgsql_admin')->table('ai_post_drafts')->where('id', $draft->id);
    $stored = json_decode((string) $table->clone()->value('sections'), true);
    $stored[$row]['blocks'][$block]['text'] = $text;
    $table->update(['sections' => json_encode($stored)]);
}

/** Put other paragraphs in the place of all of row $row, as the panel does when it writes that row anew. @param  list<string>  $texts */
function adckRewriteRow(AiPostDraft $draft, int $row, array $texts): void
{
    $table = DB::connection('pgsql_admin')->table('ai_post_drafts')->where('id', $draft->id);
    $stored = json_decode((string) $table->clone()->value('sections'), true);
    $stored[$row] = (new WrittenSection(array_map(static fn (string $text): PostBlock => new PostBlock(PostBlockKind::Paragraph, text: $text), $texts)))->toStorage();
    $table->update(['sections' => json_encode($stored), 'run' => DB::raw('run + 1')]);
}

/** File the post in a category of section $key. */
function adckFile(int $entry, string $key): void
{
    app(Tenancy::class)->enter(1, function () use ($entry, $key): void {
        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        ContentSection::query()->create(['key' => $key, 'label' => 'Mục', 'entry_type' => 'post', 'taxonomy_id' => $category->id, 'permission_prefix' => 'entries', 'sort_order' => 1]);
        Entry::query()->findOrFail($entry)->assignCategories([$category->id]);
    });
}

function adckUsed(): int
{
    return (int) DB::connection('pgsql_admin')->table('ai_usage_monthly')->sum('words_used');
}

beforeEach(function (): void {
    app()->setLocale('vi');
    truncateRbac();
    seedTenancy();
    resetAiLedger();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    cache()->flush();
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key', 'bs-ai.rewrite.enabled' => true, 'bs-ai.check.enabled' => true]);
    aiWordsPlan(10_000);
    adckSwitch(true);
    Queue::fake();
    $this->editor = new AdckEditor;
    app()->instance(TextEditor::class, $this->editor);
    $this->user = adckMember();
});

it('gives one text one score, and leaves out what does not apply to it', function (): void {
    $draft = adckDraft($this->user);
    $view = adckView($this->user, $draft);

    expect($view)->toEqual(adckView($this->user, $draft))
        // no figure in the text: nothing to have a source for
        ->and(array_column($view['criteria'], 'score', 'key'))->toBe(['intent' => null, 'cite' => 10, 'read' => 8, 'struct' => 10, 'aivoice' => 10])
        ->and($view['average'])->toBe(9.5)->and($view['low'])->toBe(1)
        ->and(array_column($view['data'], 'key'))->toBe(['article', 'breadcrumb'])
        ->and(array_column($view['lines'], 'key'))->not->toContain('keyword', 'figures', 'cover')
        ->and(json_encode($view))->not->toContain('"id"');
});

it('scores each criterion by its own findings and offers the fix that fits', function (string $key, array $rows, int $score, string $by): void {
    $good = adckOne(adckView($this->user, adckDraft($this->user, [[ADCK_GOOD.' Giá 20 đồng.']], links: [new PostLink('https://example.com/a', 'Bảng giá 20 đồng')])), $key);
    $bad = adckOne(adckView($this->user, adckDraft($this->user, $rows, links: [new PostLink('https://example.com/a', 'Bảng giá 20 đồng')], entry: adckEntry())), $key);

    expect($good)->toMatchArray(['score' => 10, 'state' => 'ok', 'found' => []])
        ->and($bad)->toMatchArray(['score' => $score, 'state' => 'low'])->and($bad['fix']['by'])->toBe($by)
        ->and($bad['found'][0]['row'])->toBe('Mục một');
})->with([
    'trust' => ['trust', [[ADCK_GOOD, 'Kho rộng 734 mét.']], 8, 'ai'],
    'fact, which no text makes true' => ['fact', [[ADCK_GOOD, 'Kho rộng 734 mét.']], 8, 'none'],
    'cite' => ['cite', [['Ngắn quá.'], ['Cũng ngắn.']], 8, 'ai'],
    'read' => ['read', [[ADCK_GOOD, adckLong(35)], [adckLong(41)]], 8, 'ai'],
    'aivoice' => ['aivoice', [[ADCK_GOOD, 'Trong thời đại ngày nay ai cũng cần kho.'], [ADCK_GOOD, 'Không thể phủ nhận kho là cần.']], 8, 'ai'],
]);

function adckEntry(): int
{
    return app(Tenancy::class)->enter(1, fn (): int => Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => []])->id);
}

it('counts a figure as sourced once its passage names a link of the customer, and still lists it to be read again', function (): void {
    $links = [new PostLink('https://example.com/a', 'Báo cáo kho bãi')];
    $view = adckView($this->user, adckDraft($this->user, [[ADCK_GOOD, 'Theo Báo cáo kho bãi, kho rộng 734 mét.']], links: $links));

    expect(adckOne($view, 'trust')['score'])->toBe(10)->and($view['figures']['to_read'])->toHaveCount(1);
});

it('asks for a link to the website itself, and a source elsewhere is none', function (string $url, string $state): void {
    $draft = adckDraft($this->user, [[ADCK_GOOD]]);
    $blocks = [new PostBlock(PostBlockKind::Paragraph, text: ADCK_GOOD), new PostBlock(PostBlockKind::Sources, links: [new PostLink($url, 'Trang tham khảo')])];
    DB::connection('pgsql_admin')->table('ai_post_drafts')->where('id', $draft->id)->update(['sections' => json_encode([(new WrittenSection($blocks))->toStorage()])]);

    expect(adckOne(adckView($this->user, $draft), 'links', 'lines')['state'])->toBe($state);
})->with(['its own' => ['https://a.test/lien-he', 'ok'], 'another website' => ['https://example.com/lien-he', 'low']]);

it('charges the words it stored times six and never more than it announced, and scores the text anew once it is in', function (): void {
    $draft = adckDraft($this->user);
    $view = adckView($this->user, $draft);
    $fix = adckOne($view, 'read')['fix'];
    expect($view['all'])->toBe(['keys' => ['short_sentences'], 'most' => $fix['most']])->and($fix['most'])->toBe((35 + 41) * 6);

    expect(adckStart($this->user, $draft)['ok'])->toBeTrue()
        ->and(adckOne(adckView($this->user, $draft), 'read')['state'])->toBe('fixing');
    adckWork();
    $ready = adckView($this->user, $draft);
    expect(adckUsed())->toBe(2 * 6)->toBeLessThanOrEqual($fix['most'])
        // made, and not in the draft yet: the score is still that of the text
        ->and($ready['fixes'])->toMatchArray(['status' => 'done', 'to_apply' => 2, 'words_charged' => 12])
        ->and(adckOne($ready, 'read')['score'])->toBe(8);

    expect(adckApply($this->user, $draft))->toMatchArray(['ok' => true, 'put' => ['0', '1'], 'left' => []])
        ->and(adckTexts($draft))->toBe([[ADCK_GOOD, 'mới3'], [ADCK_GOOD, 'mới6']]);
    $after = adckView($this->user, $draft);
    expect(adckOne($after, 'read'))->toMatchArray(['score' => 10, 'was' => 8, 'state' => 'fixed'])->and($after['run'])->toBe(2);

    // the same press again
    expect(adckApply($this->user, $draft))->toMatchArray(['ok' => true, 'put' => [], 'there' => ['0', '1']])
        ->and(adckView($this->user, $draft)['run'])->toBe(2)->and(adckUsed())->toBe(12);
});

it('says of a fix that did not help that the check still fails', function (): void {
    $draft = adckDraft($this->user);
    $this->editor->answer = static fn (int $n): string => adckLong(32 + $n);
    adckStart($this->user, $draft);
    adckWork();
    adckApply($this->user, $draft);

    expect(adckOne(adckView($this->user, $draft), 'read'))->toMatchArray(['score' => 8, 'was' => 8, 'state' => 'fixed_low'])
        ->said->toStartWith('Đã sửa nhưng chưa đạt 9/10');
});

it('leaves the score and charges nothing when a fix fails', function (): void {
    $draft = adckDraft($this->user);
    $this->editor->during = static fn () => throw new RuntimeException('no answer');
    adckStart($this->user, $draft);
    adckWork();
    $view = adckView($this->user, $draft);

    expect(adckOne($view, 'read'))->toMatchArray(['score' => 8, 'state' => 'low', 'job' => ['state' => 'failed', 'error' => 'answer', 'charged' => 0]])
        ->and(adckUsed())->toBe(0)->and($view['fixes']['to_apply'])->toBe(0);
});

it('writes a passage anew in one job only when everything is fixed together', function (): void {
    $both = 'Trong thời đại ngày nay '.adckLong(35);
    $draft = adckDraft($this->user, [[ADCK_GOOD, $both], [ADCK_GOOD, $both.' Hết.']]);
    $view = adckView($this->user, $draft);

    expect(array_column(array_column($view['criteria'], 'fix', 'key'), 'key'))->toContain('short_sentences', 'rhythm')
        ->and($view['all']['keys'])->toBe(['short_sentences'])
        ->and($view['all']['most'])->toBe(adckOne($view, 'read')['fix']['most'])
        ->and(adckStart($this->user, $draft)['ok'])->toBeTrue();
});

it('starts once for a double press, and never at another price than the one shown', function (): void {
    $draft = adckDraft($this->user);
    $most = adckView($this->user, $draft)['all']['most'];
    expect(adckStart($this->user, $draft, most: $most - 1)['code'])->toBe('price')
        ->and(adckStart($this->user, $draft, ['rhythm'])['code'])->toBe('changed')
        ->and(adckOn(fn (AiDraftCheck $c): array => $c->start($this->user, $draft->ulid, ['short_sentences'], $most, 'of-another-text'))['code'])->toBe('changed')
        ->and(adckStart($this->user, $draft)['ok'])->toBeTrue()
        ->and(adckStart($this->user, $draft)['code'])->toBe('one');
    adckWork();
    // texts paid for are not cleared by the next run
    expect(adckStart($this->user, $draft)['code'])->toBe('unapplied')->and($this->editor->edits)->toBe(1);
});

it('leaves a passage alone that was changed meanwhile, and names it', function (): void {
    $draft = adckDraft($this->user);
    adckStart($this->user, $draft);
    $this->editor->during = static fn () => adckType($draft, 0, 1, 'Chữ của người viết.');
    adckWork();

    expect(adckApply($this->user, $draft))->toMatchArray(['ok' => true, 'put' => ['1'], 'left' => [['key' => '0', 'why' => 'changed']]])
        ->and(adckTexts($draft))->toBe([[ADCK_GOOD, 'Chữ của người viết.'], [ADCK_GOOD, 'mới6']])
        ->and(adckView($this->user, $draft)['fixes']['left'])->toBe(['0']);

    // letting the fix go gives back what went in; the text that never did is not said to have changed after it
    expect(adckUndo($this->user, $draft, 'short_sentences'))->toMatchArray(['ok' => true, 'put' => ['1'], 'left' => []])
        ->and(adckTexts($draft))->toBe([[ADCK_GOOD, 'Chữ của người viết.'], [ADCK_GOOD, adckLong(41)]])
        ->and(adckView($this->user, $draft)['fixes'])->toMatchArray(['to_apply' => 0, 'left' => []]);
});

/** The draft as it is stored, all of it. */
function adckStored(AiPostDraft $draft): object
{
    return DB::connection('pgsql_admin')->table('ai_post_drafts')->where('id', $draft->id)->first();
}

/** Do $press on the draft as the panel does, at the run and the state it is at now; $anew as in adckOn(). */
function adckPress(User $user, AiPostDraft $draft, string $press, bool $anew = true): array
{
    return adckOn(function () use ($user, $draft, $press): array {
        config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key', 'bs-ai.write_post.enabled' => true]);
        $drafts = app(AiPostDrafts::class);
        $view = $drafts->open($user, null, 'vi');
        $stored = AiPostDraft::query()->findOrFail($draft->id);

        return match ($press) {
            'start' => $drafts->start($user, $stored->postBrief(), null, $view),
            'rewriteRow' => $drafts->rewriteRow($user, $draft->ulid, $view['run'], 0, $view),
            'editOutline' => $drafts->editOutline($user, $draft->ulid, $view['run'], $stored->postOutline()->rows),
            default => $drafts->{$press}($user, $draft->ulid, $view['run'], $view),
        };
    }, anew: $anew);
}

it('writes nothing anew in a draft while a fix over it waits or runs', function (string $press, string $status): void {
    $draft = adckDraft($this->user);
    expect(adckStart($this->user, $draft)['ok'])->toBeTrue();
    DB::connection('pgsql_admin')->table('ai_text_runs')->update(['status' => $status]);
    $was = adckStored($draft);

    // an outline is closed as soon as a row is written, and a draft with a fix has them all
    $why = $press === 'editOutline' ? 'outline_fixed' : 'editing';
    expect(adckPress($this->user, $draft, $press))->toMatchArray(['ok' => false, 'message' => AiPostDrafts::sentence($why)])
        ->and(AiPostDrafts::sentence($why))->not->toContain('entries.')
        ->and(adckStored($draft))->toEqual($was)->and(adckUsed())->toBe(0);
    Queue::assertNotPushed(WritePostStep::class);
})->with(['start', 'rewriteRow', 'write', 'resume', 'editOutline'])->with(['queued', 'running']);

it('writes a row anew again once the fix rests, died, or was over the draft before this one', function (array $run): void {
    $draft = adckDraft($this->user);
    adckStart($this->user, $draft);
    DB::connection('pgsql_admin')->table('ai_text_runs')->update($run);

    expect(adckPress($this->user, $draft, 'rewriteRow'))->toMatchArray(['ok' => true, 'message' => '']);
    Queue::assertPushed(WritePostStep::class, 1);
})->with([
    'at rest' => [['status' => 'done', 'step_started_at' => null]],
    'stopped' => [['status' => 'stopped', 'step_started_at' => null]],
    'died' => [['status' => 'running', 'step_started_at' => '2020-01-01 00:00:00+00']],
    'over another text' => [['draft_ulid' => '01ARZ3NDEKTSV4RRFFQ69G5FAV']],
]);

it('writes nothing anew while the last part of a stopped fix may still come in, and that part finds its place', function (): void {
    $draft = adckDraft($this->user);
    $run = adckStart($this->user, $draft)['run'];
    $said = [];
    $this->editor->during = function () use ($draft, $run, &$said): void {
        $said['stop'] = adckOn(fn (): array => app(AiTextRuns::class)->stop($this->user, $run['ulid'], $run['run']), anew: false)['run']['jobs'][0]['coming'];
        $said['view'] = adckOn(fn (AiDraftCheck $c): ?array => $c->view($this->user, $draft->ulid), anew: false)['fixes']['coming'];
        foreach (['start', 'rewriteRow', 'write', 'resume'] as $press) {
            $said[$press] = adckPress($this->user, $draft, $press, anew: false)['message'];
        }
    };
    adckWork();

    expect($said)->toBe(['stop' => true, 'view' => true, ...array_fill_keys(['start', 'rewriteRow', 'write', 'resume'], AiPostDrafts::sentence('editing'))]);
    Queue::assertNotPushed(WritePostStep::class);
    expect(adckView($this->user, $draft)['fixes']['coming'])->toBeFalse();
    expect(adckUsed())->toBe(2 * 6)->and(adckApply($this->user, $draft))->toMatchArray(['put' => ['0', '1'], 'left' => []])
        ->and(adckPress($this->user, $draft, 'rewriteRow')['ok'])->toBeTrue();
});

it('waits for the last part of a stopped fix no longer than its call can last, and lets the draft be cleared all the while', function (): void {
    $draft = adckDraft($this->user);
    adckStart($this->user, $draft);
    $since = static fn (int $seconds) => DB::connection('pgsql_admin')->table('ai_text_runs')->update(['status' => 'stopped', 'step_started_at' => now()->subSeconds($seconds)]);
    $since(AiGateway::lockSeconds(AiTask::Rewrite) - 30);
    expect(adckPress($this->user, $draft, 'rewriteRow'))->toMatchArray(['ok' => false, 'message' => AiPostDrafts::sentence('editing')]);
    $since(AiGateway::lockSeconds(AiTask::Rewrite) + 5);
    expect(adckPress($this->user, $draft, 'rewriteRow')['ok'])->toBeTrue()->and(adckPress($this->user, $draft, 'stop')['ok'])->toBeTrue();
    $since(5);
    expect(adckPress($this->user, $draft, 'rewriteRow')['ok'])->toBeFalse()->and(adckPress($this->user, $draft, 'discard')['ok'])->toBeTrue();
});

it('gives up a fix no worker took until it read as died, so that a row written anew since is not paid for twice', function (int $late, int $edits, string $status): void {
    $draft = adckDraft($this->user);
    adckStart($this->user, $draft);
    $longest = EditTextStep::WAIT_SECONDS + AiGateway::lockSeconds(AiTask::Rewrite);
    DB::connection('pgsql_admin')->table('ai_text_runs')->update(['step_started_at' => now()->subSeconds($longest + $late)]);
    expect(adckPress($this->user, $draft, 'rewriteRow')['ok'])->toBe($edits === 0);
    $was = adckStored($draft);
    adckWork();

    expect($this->editor->edits)->toBe($edits)->and(adckUsed())->toBe($edits * 12)
        ->and(DB::connection('pgsql_admin')->table('ai_text_runs')->first())->toMatchObject(['status' => $status, 'error_code' => $edits === 0 ? 'fault' : null, 'words_charged' => $edits * 12])
        ->and(DB::connection('pgsql_admin')->table('ai_usage_holds')->count())->toBe(0)
        ->and(adckStored($draft)->sections)->toBe($was->sections);
})->with(['a moment too late' => [5, 0, 'failed'], 'just in time' => [-30, 1, 'done']]);

it('writes no row a worker took only after the draft read as died and a fix was started over it', function (): void {
    $draft = adckDraft($this->user);
    expect(adckPress($this->user, $draft, 'rewriteRow')['ok'])->toBeTrue();
    DB::connection('pgsql_admin')->table('ai_post_drafts')->where('id', $draft->id)
        ->update(['step_started_at' => now()->subSeconds(WritePostStep::WAIT_SECONDS + AiGateway::lockSeconds(AiTask::WritePost) + 5)]);
    expect(adckStart($this->user, $draft)['ok'])->toBeTrue();
    $was = adckStored($draft)->sections;
    app()->forgetScopedInstances();
    app()->call([Queue::pushed(WritePostStep::class)->sole(), 'handle']);

    expect(adckStored($draft))->toMatchObject(['status' => 'done', 'error_code' => 'fault', 'words_charged' => 0, 'sections' => $was]);
    adckWork();
    expect(adckApply($this->user, $draft))->toMatchArray(['ok' => true, 'put' => ['0', '1']])->and(adckUsed())->toBe(2 * 6);
});

it('lets a draft be cleared while a fix over it waits, and charges nothing for that fix', function (): void {
    $draft = adckDraft($this->user);
    adckStart($this->user, $draft);

    expect(adckOn(fn (): array => app(AiPostDrafts::class)->discard($this->user, $draft->ulid, 1))['ok'])->toBeTrue();
    adckWork();
    expect($this->editor->edits)->toBe(0)->and(adckUsed())->toBe(0);
});

it('starts no fix, and goes on with none, while a row is being written', function (): void {
    $draft = adckDraft($this->user);
    $most = adckView($this->user, $draft)['all']['most'];
    expect(adckPress($this->user, $draft, 'rewriteRow')['ok'])->toBeTrue()
        ->and(adckOn(fn (AiDraftCheck $c): array => $c->start($this->user, $draft->ulid, ['short_sentences'], $most, ''))['code'])->toBe('one')
        ->and(DB::connection('pgsql_admin')->table('ai_text_runs')->count())->toBe(0);

    // a fix that was stopped before the row was asked for
    $rest = static fn () => DB::connection('pgsql_admin')->table('ai_post_drafts')->where('id', $draft->id)->update(['status' => 'done', 'step_started_at' => null]);
    $rest();
    $run = adckStart($this->user, $draft)['run'];
    $press = fn (string $do): array => adckOn(fn (): array => app(AiTextRuns::class)->{$do}($this->user, $run['ulid'], DB::connection('pgsql_admin')->table('ai_text_runs')->value('run')));
    expect($press('stop')['ok'])->toBeTrue()->and(adckPress($this->user, $draft, 'rewriteRow')['ok'])->toBeTrue()
        ->and($press('again'))->toMatchArray(['ok' => false, 'code' => 'one']);
    $rest();
    expect($press('again')['ok'])->toBeTrue();
});

it('starts no fix, and goes on with none, while a stopped row may still come in, and no longer', function (string $press): void {
    $draft = adckDraft($this->user);
    $run = null;
    if ($press === 'again') {
        $run = adckStart($this->user, $draft)['run'];
        adckOn(fn (): array => app(AiTextRuns::class)->stop($this->user, $run['ulid'], $run['run']));
    }
    $table = DB::connection('pgsql_admin')->table('ai_post_drafts')->where('id', $draft->id);
    $do = fn (): array => $run === null ? adckStart($this->user, $draft)
        : adckOn(fn (): array => app(AiTextRuns::class)->again($this->user, $run['ulid'], $run['run'] + 1));
    // a worker took the row, and the person stopped it
    expect(adckPress($this->user, $draft, 'rewriteRow')['ok'])->toBeTrue();
    $table->clone()->update(['status' => 'writing', 'step_started_at' => now()->subSeconds(5)]);
    expect(adckPress($this->user, $draft, 'stop')['ok'])->toBeTrue()->and(adckStored($draft)->status)->toBe('stopped');

    expect($do())->toMatchArray(['ok' => false, 'code' => 'one'])
        ->and(DB::connection('pgsql_admin')->table('ai_text_runs')->whereIn('status', ['queued', 'running'])->count())->toBe(0);
    $table->clone()->update(['step_started_at' => now()->subSeconds(AiGateway::lockSeconds(AiTask::WritePost) + 5)]);
    expect($do()['ok'])->toBeTrue();
})->with(['start', 'again']);

it('starts no fix when a row began to be written after the draft was read', function (): void {
    $draft = adckDraft($this->user);
    $view = adckView($this->user, $draft);
    $moved = false;
    DB::listen(static function ($query) use ($draft, &$moved): void {
        if (! $moved && str_contains($query->sql, 'pg_advisory_xact_lock')) {
            $moved = true;
            DB::connection('pgsql_admin')->table('ai_post_drafts')->where('id', $draft->id)->update(['status' => 'queued', 'step' => 'again:0', 'step_started_at' => now(), 'run' => 2]);
        }
    });

    expect(adckOn(fn (AiDraftCheck $c): array => $c->start($this->user, $draft->ulid, $view['all']['keys'], $view['all']['most'], $view['print']))['code'])->toBe('changed')
        ->and($moved)->toBeTrue()->and(DB::connection('pgsql_admin')->table('ai_text_runs')->count())->toBe(0);
});

it('answers that there is no such draft for what is no ulid, without asking the database', function (string $ulid): void {
    // the answer of $do, and how often it asked the database
    $of = static function (Closure $do): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            return [$do(), count(DB::getQueryLog())];
        } finally {
            DB::disableQueryLog();
        }
    };
    expect(adckOn(fn (AiDraftCheck $c): array => $of(fn (): ?array => $c->view($this->user, $ulid))))->toBe([null, 0]);
    foreach (['start' => [['short_sentences'], 9999, ''], 'ask' => [], 'apply' => [null], 'undo' => [null, 'short_sentences'], 'tidy' => [1, AiDraftCheck::DESCRIPTION]] as $method => $with) {
        [$answer, $asked] = adckOn(fn (AiDraftCheck $c): array => $of(fn (): array => $c->{$method}($this->user, $ulid, ...$with)));
        expect($answer)->toMatchArray(['ok' => false, 'code' => 'gone'], $method)->and($asked)->toBe(0, $method);
    }
    foreach (['editOutline' => [1, []], 'write' => [1], 'resume' => [1], 'rewriteRow' => [1, 0], 'stop' => [1], 'discard' => [1]] as $method => $with) {
        [$answer, $asked] = adckOn(fn (): array => $of(fn (): array => app(AiPostDrafts::class)->{$method}($this->user, $ulid, ...$with)));
        expect($answer)->toMatchArray(['ok' => false, 'message' => AiPostDrafts::sentence('gone'), 'draft' => null], $method)->and($asked)->toBe(0, $method);
    }
})->with(['nothing' => [''], 'a word' => ['abc'], 'a NUL byte' => ["01ARZ3NDEKTSV4RRFFQ69G5FA\0"], 'broken letters' => ["\xff\xfe"], 'one sign more' => ['01ARZ3NDEKTSV4RRFFQ69G5FAVX']]);

it('shows nothing of a fix under the draft that took the place of its own', function (bool $done): void {
    $draft = adckDraft($this->user);
    adckStart($this->user, $draft);
    if ($done) {
        adckWork();
    }
    expect(adckOne(adckView($this->user, $draft), 'read')['job'])->not->toBeNull();
    $draft->ulid = (string) Str::ulid();
    DB::connection('pgsql_admin')->table('ai_post_drafts')->where('id', $draft->id)->update(['ulid' => $draft->ulid]);
    $view = adckView($this->user, $draft);

    foreach ([...$view['criteria'], ...$view['lines']] as $one) {
        expect($one)->toMatchArray(['job' => null, 'changes' => [], 'was' => null]);
    }
    expect(adckOne($view, 'read')['state'])->toBe('low')->and(json_encode($view, JSON_UNESCAPED_UNICODE))->not->toContain('mới3')
        ->and($view['fixes'])->toMatchArray(['status' => '', 'error' => '', 'words_charged' => 0, 'to_apply' => 0, 'left' => []]);
    if ($done) {
        // what the view hands back is enough to start the first fix of the new draft
        expect(adckStart($this->user, $draft)['ok'])->toBeTrue();
    }
})->with(['one that waits' => [false], 'one that is done' => [true]]);

it('puts nothing into a draft that was started over, and charges nothing for it', function (): void {
    $draft = adckDraft($this->user);
    adckStart($this->user, $draft);
    $saw = adckView($this->user, $draft)['fixes']['saw'];
    $new = (string) Str::ulid();
    $this->editor->during = static fn () => DB::connection('pgsql_admin')->table('ai_post_drafts')->where('id', $draft->id)->update(['ulid' => $new]);
    adckWork();
    expect(adckUsed())->toBe(0)
        ->and(adckOn(fn (AiDraftCheck $c): array => $c->apply($this->user, $draft->ulid, $saw))['code'])->toBe('gone')
        ->and(adckOn(fn (AiDraftCheck $c): array => $c->apply($this->user, $new, $saw))['code'])->toBe('changed')
        ->and(adckTexts($draft)[0][1])->toBe(adckLong(35));
});

it('gives the old texts back where the new ones still stand, and puts them in again', function (): void {
    $draft = adckDraft($this->user, [['Ngắn quá.', adckLong(35)], ['Cũng ngắn.', adckLong(41)]]);
    $was = adckTexts($draft);
    expect(adckStart($this->user, $draft)['ok'])->toBeTrue();
    adckWork();
    adckApply($this->user, $draft);
    // two answers put in before the first paragraphs, two long sentences written anew
    expect(adckTexts($draft))->toBe([['mới1', 'Ngắn quá.', 'mới3'], ['mới4', 'Cũng ngắn.', 'mới6']]);

    adckType($draft, 1, 2, 'Người viết sửa tiếp.');
    expect(adckUndo($this->user, $draft, 'short_sentences'))->toMatchArray(['ok' => true, 'put' => ['0']])->left->toHaveCount(1)
        ->and(adckTexts($draft))->toBe([['mới1', 'Ngắn quá.', $was[0][1]], ['mới4', 'Cũng ngắn.', 'Người viết sửa tiếp.']]);
    expect(adckUndo($this->user, $draft, 'short_answer')['put'])->toHaveCount(2)
        ->and(adckTexts($draft))->toBe([['Ngắn quá.', $was[0][1]], ['Cũng ngắn.', 'Người viết sửa tiếp.']])
        ->and(adckApply($this->user, $draft, 'short_answer')['put'])->toHaveCount(2)
        ->and(adckTexts($draft)[0])->toBe(['mới1', 'Ngắn quá.', $was[0][1]])
        ->and(adckUsed())->toBe(4 * 6);
});

it('asks the model once for a text, counts its answer for that text alone, and stops asking after the third repeat', function (): void {
    $this->editor->unanswered = [2];
    $this->editor->call = CallVerdict::None;
    $draft = adckDraft($this->user);
    expect(adckView($this->user, $draft)['reading'])->toMatchArray(['state' => 'unasked', 'may_ask' => true])
        ->and(adckAsk($this->user, $draft)['ok'])->toBeTrue()
        ->and(adckOne(adckView($this->user, $draft), 'intent'))->toMatchArray(['state' => 'looking', 'score' => null]);
    adckWork();
    $view = adckView($this->user, $draft);
    expect(adckOne($view, 'intent'))->toMatchArray(['state' => 'low', 'score' => 8])
        ->and(adckOne($view, 'intent')['found'][0]['row'])->toBe('Mục hai')
        ->and(adckOne($view, 'intent')['fix'])->toMatchArray(['by' => 'ai', 'key' => 'answer_reader'])
        ->and(adckOne($view, 'call', 'lines'))->toMatchArray(['state' => 'low'])->fix->by->toBe('none')
        ->and(adckAsk($this->user, $draft)['ok'])->toBeTrue()->and($this->editor->checks)->toBe(1)->and(adckUsed())->toBe(0);

    foreach ([1, 2, 3, 4] as $time) {
        adckType($draft, 0, 1, "Lần {$time}.");
        expect(adckOne(adckView($this->user, $draft), 'intent')['score'])->toBeNull()
            ->and(adckAsk($this->user, $draft)['code'])->toBe($time < 4 ? '' : 'repeats');
        adckWork();
    }
    expect($this->editor->checks)->toBe(4)
        ->and(adckView($this->user, $draft)['reading'])->toMatchArray(['state' => 'unasked', 'may_ask' => false, 'why' => 'repeats']);
});

it('says that the question could not be looked at, and lets it be asked again', function (): void {
    $draft = adckDraft($this->user);
    $this->editor->during = static fn () => throw new RuntimeException('no answer');
    adckAsk($this->user, $draft);
    adckWork();
    expect(adckView($this->user, $draft)['reading'])->toMatchArray(['state' => 'failed', 'may_ask' => true]);
    $this->editor->during = null;
    expect(adckAsk($this->user, $draft)['ok'])->toBeTrue();
    adckWork();
    expect(adckOne(adckView($this->user, $draft), 'intent')['score'])->toBe(10);
});

it('cuts a description too long for Google in the draft, free', function (): void {
    $draft = adckDraft($this->user, excerpt: trim(str_repeat('Khung bền và nhẹ cho nhà xưởng nhỏ. ', 7)));
    $view = adckView($this->user, $draft);
    expect(adckOne($view, 'seo_description', 'lines'))->toMatchArray(['state' => 'low'])->fix->by->toBe('code');
    $tidy = fn (int $run): array => adckOn(fn (AiDraftCheck $c): array => $c->tidy($this->user, $draft->ulid, $run, AiDraftCheck::DESCRIPTION));
    $done = $tidy($view['run']);

    expect($done)->toMatchArray(['ok' => true, 'stored' => true])->and(mb_strlen($done['now']))->toBeLessThanOrEqual(160)
        ->and(adckOne(adckView($this->user, $draft), 'seo_description', 'lines')['state'])->toBe('ok')
        ->and($tidy($view['run'])['code'])->toBe('changed')->and($tidy($view['run'] + 1)['code'])->toBe('nothing')->and(adckUsed())->toBe(0);
});

it('keeps of the form no more than the save of a post takes, before any check reads it', function (): void {
    $rules = app(EntryContentRules::class)->rules();
    expect($rules['seo_title'])->toContain('max:'.AiDraftForm::SEO_MAX)->and($rules['seo_description'])->toContain('max:'.AiDraftForm::SEO_MAX)
        ->and($rules['slug'])->toContain('max:'.AiDraftForm::ADDRESS_MAX);

    $long = str_repeat('khung ', 50_000);
    $form = new AiDraftForm(PHP_INT_MAX, $long, $long, str_repeat('khung-', 50_000), PHP_INT_MAX, $long);
    expect([mb_strlen($form->seoTitle), mb_strlen($form->seoDescription), mb_strlen($form->address), mb_strlen((string) $form->coverDescription)])
        ->toBe([AiDraftForm::SEO_MAX, AiDraftForm::SEO_MAX, AiDraftForm::ADDRESS_MAX, EntryContentRules::COVER_ALT_MAX])
        ->and($form->pictures)->toBe(ValidPageJson::MAX_HTML_CHARS)->and((new AiDraftForm(pictures: -1))->pictures)->toBe(0)
        ->and((new AiDraftForm)->coverDescription)->toBeNull()->and((new AiDraftForm(coverDescription: ' '))->coverDescription)->toBe('');

    $draft = adckDraft($this->user);
    $view = adckView($this->user, $draft, $form);
    foreach (['seo_title', 'seo_description', 'address'] as $line) {
        expect(adckOne($view, $line, 'lines')['state'])->toBe('low', $line);
    }
    $done = adckOn(fn (AiDraftCheck $c): array => $c->tidy($this->user, $draft->ulid, 1, AiDraftCheck::DESCRIPTION, $form));
    expect($done)->toMatchArray(['ok' => true, 'was' => $form->seoDescription, 'stored' => false])->and(mb_strlen($done['now']))->toBeLessThanOrEqual(160);
});

it('makes an address short only while the post was never published', function (): void {
    $entry = adckEntry();
    $draft = adckDraft($this->user, entry: $entry);
    $form = new AiDraftForm(address: 'gia-khung-nha-xuong-2026');
    $tidy = fn (): array => adckOn(fn (AiDraftCheck $c): array => $c->tidy($this->user, $draft->ulid, 1, AiDraftCheck::ADDRESS, $form));
    expect($tidy())->toMatchArray(['ok' => true, 'now' => 'gia-khung-nha-xuong', 'stored' => false]);

    DB::connection('pgsql_admin')->table('entries')->where('id', $entry)->update(['published_at' => now()->subDay()]);
    expect($tidy()['code'])->toBe('nothing')
        ->and(adckOne(adckView($this->user, $draft, $form), 'address', 'lines'))->toMatchArray(['state' => 'low'])->fix->toMatchArray(['by' => 'none', 'why' => 'published']);
});

it('is one person\'s on one website, and of a finished draft alone', function (): void {
    $draft = adckDraft($this->user);
    adckStart($this->user, $draft);
    adckWork();
    $saw = adckView($this->user, $draft)['fixes']['saw'];
    $other = adckMember();
    foreach ([[$other, 1], [$this->user, 2]] as [$user, $site]) {
        expect(adckOn(fn (AiDraftCheck $c): ?array => $c->view($user, $draft->ulid), $site))->toBeNull()
            ->and(adckOn(fn (AiDraftCheck $c): array => $c->start($user, $draft->ulid, ['short_sentences'], 9999, ''), $site)['code'])->toBe('gone')
            ->and(adckOn(fn (AiDraftCheck $c): array => $c->ask($user, $draft->ulid), $site)['code'])->toBe('gone')
            ->and(adckOn(fn (AiDraftCheck $c): array => $c->apply($user, $draft->ulid, $saw), $site)['code'])->toBe('gone')
            ->and(adckOn(fn (AiDraftCheck $c): array => $c->undo($user, $draft->ulid, $saw, 'short_sentences'), $site)['code'])->toBe('gone')
            ->and(adckOn(fn (AiDraftCheck $c): array => $c->tidy($user, $draft->ulid, 1, AiDraftCheck::DESCRIPTION), $site)['code'])->toBe('gone');
    }
    expect(adckTexts($draft)[0][1])->toBe(adckLong(35));
    DB::connection('pgsql_admin')->table('ai_post_drafts')->where('id', $draft->id)->update(['finish' => null]);
    expect(adckView($this->user, $draft))->toBeNull()
        ->and(adckOn(fn (AiDraftCheck $c): array => $c->apply($this->user, $draft->ulid, $saw))['code'])->toBe('unfinished');
});

it('asks again who may, between the start and the store and before the texts go in', function (string $what, string $code): void {
    $draft = adckDraft($this->user, entry: adckEntry());
    $take = $what === 'plan'
        ? static fn () => adckSwitch(false)
        : fn () => DB::connection('pgsql_admin')->table('model_has_roles')->where('model_id', $this->user->id)->delete();
    adckStart($this->user, $draft);
    adckWork();
    ['print' => $print, 'fixes' => ['saw' => $saw]] = adckView($this->user, $draft);
    $used = adckUsed();
    $take();
    $this->user = $this->user->fresh();
    expect(adckOn(fn (AiDraftCheck $c): array => $c->apply($this->user, $draft->ulid, $saw))['code'])->toBe($code)
        ->and(adckOn(fn (AiDraftCheck $c): array => $c->start($this->user, $draft->ulid, ['short_sentences'], 9999, $print, $saw))['ok'])->toBeFalse()
        ->and(adckTexts($draft)[0][1])->toBe(adckLong(35))->and(adckUsed())->toBe($used);
})->with(['the plan' => ['plan', 'plan'], 'the right' => ['right', 'right']]);

it('keeps what came in when the words run out half-way', function (): void {
    $draft = adckDraft($this->user, [['Ngắn quá.', adckLong(35)], ['Cũng ngắn.', adckLong(41)]]);
    adckStart($this->user, $draft);
    $this->editor->during = static fn () => aiWordsPlan(20);
    adckWork();
    $view = adckView($this->user, $draft);
    expect($view['fixes'])->toMatchArray(['status' => 'stopped', 'error' => 'quota', 'words_charged' => 12, 'to_apply' => 2])
        ->and($this->editor->edits)->toBe(1)->and(adckApply($this->user, $draft)['put'])->toHaveCount(2);
});

it('reads as much from the database for a long draft with a run as for a short one without', function (): void {
    $count = function (AiPostDraft $draft): array {
        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        adckView($this->user, $draft);
        DB::disableQueryLog();

        return array_column(DB::getQueryLog(), 'query');
    };
    $short = adckDraft($this->user, [[ADCK_GOOD]]);
    $few = $count($short);
    $long = adckDraft($this->user, array_fill(0, 12, [ADCK_GOOD, adckLong(35), adckLong(41)]), entry: adckEntry());
    $before = $count($long);
    adckStart($this->user, $long);
    adckWork();
    adckApply($this->user, $long);
    $after = $count($long);
    $of = static fn (array $queries, string $table): int => count(array_filter($queries, static fn (string $query): bool => str_contains($query, $table)));

    expect(count($after))->toBeLessThanOrEqual(count($before))
        ->and($of($after, 'ai_text_runs'))->toBe(1)->and($of($after, 'ai_post_drafts'))->toBe(1)->and($of($few, 'ai_text_runs'))->toBe(1);
});

it('puts a text in once unasked, and again only when its own fix is asked for', function (): void {
    $draft = adckDraft($this->user, [['Ngắn quá.'], ['Cũng ngắn.']]);
    adckStart($this->user, $draft, ['short_answer'], 9999);
    adckWork();
    expect(adckApply($this->user, $draft)['put'])->toBe(['0', '1']);
    adckRewriteRow($draft, 0, ['Viết lại cả mục này.']);

    expect(adckView($this->user, $draft)['fixes'])->toMatchArray(['to_apply' => 0, 'left' => []])
        ->and(adckApply($this->user, $draft))->toMatchArray(['ok' => true, 'put' => [], 'there' => ['1'], 'left' => []])
        ->and(adckTexts($draft)[0])->toBe(['Viết lại cả mục này.'])
        ->and(adckApply($this->user, $draft, 'short_answer'))->toMatchArray(['ok' => true, 'put' => ['0'], 'there' => ['1']])
        ->and(adckTexts($draft)[0])->toBe(['mới1', 'Viết lại cả mục này.'])->and(adckUsed())->toBe(2 * 6);

    // nothing waits to be put in, so the next fix may start
    adckRewriteRow($draft, 0, ['Lại viết khác đi.']);
    expect(adckStart($this->user, $draft, ['short_answer'], 9999)['ok'])->toBeTrue();
});

it('reads a run stored without the mark as one whose texts never went in', function (): void {
    $draft = adckDraft($this->user, [['Ngắn quá.'], ['Cũng ngắn.']]);
    adckStart($this->user, $draft, ['short_answer'], 9999);
    adckWork();
    adckApply($this->user, $draft);
    $runs = DB::connection('pgsql_admin')->table('ai_text_runs')->where('kind', 'edit');
    $results = json_decode((string) $runs->clone()->value('results'), true);
    expect(array_column($results, 'applied'))->toBe([true, true]);
    $runs->update(['results' => json_encode(array_map(static fn (array $one): array => array_diff_key($one, ['applied' => true]), $results))]);
    adckRewriteRow($draft, 0, ['Viết lại cả mục này.']);

    expect(adckView($this->user, $draft)['fixes']['to_apply'])->toBe(1);
});

it('starts nothing when the draft moved on after it was read, in a new run or, a stopped row that came in, in the same', function (array $stored): void {
    $draft = adckDraft($this->user);
    $view = adckView($this->user, $draft);
    $moved = false;
    DB::listen(static function ($query) use ($draft, $stored, &$moved): void {
        if (! $moved && str_contains($query->sql, 'pg_advisory_xact_lock')) {
            $moved = true;
            adckRewriteRow($draft, 0, ['Chữ vừa đổi ở nơi khác.']);
            DB::connection('pgsql_admin')->table('ai_post_drafts')->where('id', $draft->id)->update($stored === [] ? ['run' => $draft->run + 1] : ['run' => $draft->run, ...$stored]);
        }
    });

    expect(adckOn(fn (AiDraftCheck $c): array => $c->start($this->user, $draft->ulid, $view['all']['keys'], $view['all']['most'], $view['print']))['code'])->toBe('changed')
        ->and($moved)->toBeTrue()->and(DB::connection('pgsql_admin')->table('ai_text_runs')->count())->toBe(0);
})->with(['a new run' => [[]], 'the words charged' => [['words_charged' => 4321]], 'the status' => [['status' => 'stopped']]]);

it('takes no point for a certificate the customer named, and still lists it to be read again', function (): void {
    $view = adckView($this->user, adckDraft($this->user, [[ADCK_GOOD, 'Xưởng đạt ISO 9001:2015 từ lâu.']], notes: 'Xưởng chúng tôi đạt ISO 9001:2015.'));

    expect(adckOne($view, 'trust')['score'])->toBe(10)->and(adckOne($view, 'fact')['score'])->toBe(10)
        ->and($view['figures']['to_read'])->toHaveCount(1)->and($view['figures']['to_read'][0]['words'])->toContain('ISO 9001:2015');
});

it('offers no paid fix for a long paragraph of short sentences, and says who splits it', function (): void {
    $draft = adckDraft($this->user, [[ADCK_GOOD, implode(' ', array_fill(0, 9, adckLong(9)))]]);
    $view = adckView($this->user, $draft);

    expect(adckOne($view, 'sentences', 'lines'))->toMatchArray(['state' => 'low'])->fix->toMatchArray(['by' => 'none', 'key' => ''])->said->toContain('Bạn tự tách đoạn')
        ->and($view['all_lines']['keys'])->not->toContain('short_sentences')
        ->and(adckStart($this->user, $draft, ['short_sentences'], 9999)['code'])->toBe('changed');
});

it('names no source by a title that is a mere subject, and sells no fix with it', function (): void {
    $of = fn (string $title): array => adckOne(adckView($this->user, adckDraft($this->user, [[ADCK_GOOD, 'Kho rộng 734 mét.']], links: [new PostLink('https://example.com/a', $title)], entry: adckEntry())), 'trust');

    expect($of('Kho'))->toMatchArray(['score' => 8])->fix->toMatchArray(['by' => 'none'])
        ->and($of('Báo cáo kho bãi'))->toMatchArray(['score' => 8])->fix->toMatchArray(['by' => 'ai', 'key' => 'name_source']);
});

it('offers code only where code can put the line right', function (): void {
    $draft = adckDraft($this->user, excerpt: '');
    $view = adckView($this->user, $draft, new AiDraftForm(address: '2026'));

    expect(adckOne($view, 'address', 'lines'))->toMatchArray(['state' => 'low'])->fix->toMatchArray(['by' => 'none', 'why' => ''])
        ->and(adckOne($view, 'seo_description', 'lines'))->toMatchArray(['state' => 'low'])->fix->toMatchArray(['by' => 'suggest'])
        ->and(adckOne(adckView($this->user, $draft, new AiDraftForm(address: 'khoa-hoc-2000-tu-vung')), 'address', 'lines')['state'])->toBe('ok');
});

it('charges a longer section and a named source for the words stored, up to the price shown', function (): void {
    $draft = adckDraft($this->user, [[ADCK_GOOD, 'Kho rộng 734 mét.']], links: [new PostLink('https://example.com/a', 'Báo cáo kho bãi')]);
    $view = adckView($this->user, $draft);
    $longer = adckOne($view, 'depth', 'lines')['fix'];
    $source = adckOne($view, 'trust')['fix'];
    // the words wanted for the whole text less those of its heading, which stays; the words of the one passage
    expect($longer)->toMatchArray(['key' => 'longer', 'most' => (PostKind::Guide->words(PostLength::Short) - 2) * 6])
        ->and($source)->toMatchArray(['key' => 'name_source', 'most' => 4 * 6]);

    $this->editor->answer = static fn (): string => 'Theo Báo cáo kho bãi, kho rộng 734 mét.';
    expect(adckStart($this->user, $draft, ['name_source'], $source['most'])['ok'])->toBeTrue();
    adckWork();
    adckApply($this->user, $draft);
    expect(adckUsed())->toBe(4 * 6)
        ->and(adckOne(adckView($this->user, $draft), 'trust'))->toMatchArray(['score' => 10, 'was' => 8, 'state' => 'fixed']);

    $this->editor->answer = null;
    $most = adckOne(adckView($this->user, $draft), 'depth', 'lines')['fix']['most'];
    expect(adckStart($this->user, $draft, ['longer'], $most)['ok'])->toBeTrue();
    adckWork();
    expect(adckUsed())->toBe(4 * 6 + 2 * 6)->and(adckView($this->user, $draft)['fixes'])->toMatchArray(['words_charged' => 12, 'to_apply' => 2]);
});

it('measures a Japanese and a Chinese draft in characters, and praises only what was read', function (string $language, string $sign): void {
    $view = adckView($this->user, adckDraft($this->user, [[str_repeat($sign, 60).'。', str_repeat($sign, 90).'。'], [str_repeat($sign, 10).'。'], [str_repeat($sign, 12).'。']], language: $language));

    expect(adckOne($view, 'read')['found'][0]['numbers'])->toMatchArray(['characters' => 90, 'most' => 80])->and(adckOne($view, 'read')['said'])->toContain('90 ký tự')
        ->and(adckOne($view, 'cite')['found'])->toHaveCount(2)->and(adckOne($view, 'cite')['fix']['tip'])->toContain('50–160 ký tự')
        ->and(adckOne($view, 'depth', 'lines')['said'])->toContain('ký tự')->not->toContain(' từ')
        ->and(adckOne($view, 'aivoice')['said'])->not->toContain('sáo ngữ');
})->with([['ja', 'の'], ['zh', '的']]);

it('asks at every door who may and whether the post takes a text now', function (string $change, string $code): void {
    $entry = adckEntry();
    if ($change === 'section') {
        config(['tenancy.writes_by_plan' => true]);
        adckSwitch(true, 'sections.news');
        adckFile($entry, 'news');
    }
    $draft = adckDraft($this->user, excerpt: trim(str_repeat('Khung bền và nhẹ cho nhà xưởng nhỏ. ', 7)), entry: $entry);
    expect(adckStart($this->user, $draft)['ok'])->toBeTrue();
    adckWork();
    adckApply($this->user, $draft);
    $view = adckView($this->user, $draft);
    ['print' => $print, 'fixes' => ['saw' => $saw]] = $view;
    $admin = DB::connection('pgsql_admin');
    match ($change) {
        'right' => $admin->table('model_has_roles')->where('model_id', $this->user->id)->delete(),
        'section' => adckSwitch(false, 'sections.news'),
        'schedule' => $admin->table('entries')->where('id', $entry)->update(['status' => 'scheduled', 'published_at' => now()->addDay()]),
        'lock' => (function () use ($admin, $entry): void {
            adckFile($entry, 'posts');
            $admin->table('entries')->where('id', $entry)->update(['status' => 'published', 'published_at' => now()->subHour()]);
            app(Tenancy::class)->enter(1, function () use ($entry): void {
                app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
                EntryDraft::query()->create(['entry_id' => $entry, 'workflow_state' => 'pending', 'content' => ['v' => 1, 'locales' => ['vi' => ['title' => 'Bản sửa']]]]);
            });
        })(),
    };
    app(TeamContext::class)->forget();
    $user = $this->user->fresh();
    $sees = $change !== 'right';

    // the check and one's own old text stay the person's while they may edit the post; a new text needs more
    expect(adckView($user, $draft)['refusal'] ?? null)->toBe($sees ? $code : null)
        ->and(adckOn(fn (AiDraftCheck $c): array => $c->start($user, $draft->ulid, ['short_sentences'], 9999, $print, $saw))['ok'])->toBeFalse()
        ->and(adckOn(fn (AiDraftCheck $c): array => $c->ask($user, $draft->ulid))['code'])->toBe($code)
        ->and(adckOn(fn (AiDraftCheck $c): array => $c->tidy($user, $draft->ulid, $view['run'], AiDraftCheck::DESCRIPTION))['code'])->toBe($code)
        ->and(adckOn(fn (AiDraftCheck $c): array => $c->apply($user, $draft->ulid, $saw))['code'])->toBe($code)
        ->and(adckOn(fn (AiDraftCheck $c): array => $c->undo($user, $draft->ulid, $saw, 'short_sentences')))->toMatchArray($sees ? ['ok' => true, 'put' => ['0', '1']] : ['ok' => false, 'code' => $code])
        ->and($this->editor->checks)->toBe(0);
})->with([['right', 'right'], ['section', 'section'], ['schedule', 'scheduled_later'], ['lock', 'change_locked']]);

it('has a sentence in every language for every code an answer or a view holds', function (string $language): void {
    app()->setLocale($language);
    $rights = ['off', 'site', 'plan', 'right', 'legal', 'section', 'language', 'room', 'change_locked', 'approved_later', 'scheduled_later'];
    foreach ([...AiDraftCheck::CODES, ...AiTextRuns::CODES, ...$rights, ...array_column(PassageRefusal::cases(), 'value')] as $code) {
        expect(adckOn(fn (): string => AiDraftCheck::sentence($code)))->not->toBe('')->not->toMatch('/\bentries\.|err_/', $code);
    }
    expect(AiDraftCheck::sentence(''))->toBe('')
        // no choice of jobs is offered here, and a passage somebody changed is no old state of the screen
        ->and(AiDraftCheck::sentence('too_long'))->not->toBe(AiTextOffer::sentence('too_long', 'post'))
        ->and(AiDraftCheck::sentence('nothing'))->not->toBe(AiTextOffer::sentence('nothing', 'post'))
        ->and(array_unique([AiDraftCheck::sentence('changed'), $left = AiDraftCheck::leftSentence('changed'), $undone = AiDraftCheck::leftSentence('changed', undone: true)]))->toHaveCount(3)
        ->and($left.$undone)->not->toContain('entries.')
        ->and(AiDraftCheck::leftSentence('missing'))->toBe(AiDraftCheck::sentence('missing'));
})->with(['vi', 'en', 'ja', 'zh']);

it('calls a text too long only when it is, and any other fault by its own name', function (): void {
    $of = static fn (int $passages, string $question = 'Chọn thép nào?', string $language = 'vi'): ?string => AiTextRuns::checkFault(
        array_map(static fn (int $i): Passage => new Passage("0.{$i}", "m{$i}", CheckKind::Paragraph, 'Kho bền.'), range(0, $passages - 1)), ['questions' => [$question], 'material' => ''], $language);
    expect($of(2))->toBeNull()->and($of(2, str_repeat('a', 5000)))->toBe('refused')->and($of(2, language: 'x!'))->toBe('refused');
    config(['bs-ai.check.limits.passages' => 3]);
    expect($of(4))->toBe('too_long');
    config(['bs-ai.check.limits.passages' => 200, 'bs-ai.check.limits.characters' => 10]);
    $draft = adckDraft($this->user);

    expect($of(2))->toBe('too_long')->and(adckView($this->user, $draft)['reading'])->toMatchArray(['state' => 'too_long', 'may_ask' => false])
        ->and(adckAsk($this->user, $draft)['code'])->toBe('too_long');
});
