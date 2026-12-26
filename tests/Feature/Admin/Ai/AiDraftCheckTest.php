<?php

declare(strict_types=1);

use App\Modules\Admin\Jobs\EditTextStep;
use App\Modules\Admin\Models\AiPostDraft;
use App\Modules\Admin\Support\Ai\AiDraftCheck;
use App\Modules\Admin\Support\Ai\AiDraftForm;
use App\Modules\Cms\Models\Entry;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Ai\AiUsageMeter;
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

function adckOn(Closure $do, int $site = 1): mixed
{
    app()->forgetScopedInstances();
    try {
        return app(Tenancy::class)->enter($site, fn (): mixed => $do(app(AiDraftCheck::class)));
    } finally {
        app(TeamContext::class)->forget();
    }
}

function adckSwitch(bool $on): void
{
    DB::connection('pgsql_admin')->table('site_features')->upsert(
        [['site_id' => 1, 'feature_key' => 'ai.write_post', 'value' => json_encode($on), 'created_at' => now(), 'updated_at' => now()]],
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
function adckDraft(User $user, ?array $rows = null, string $keyword = '', array $links = [], string $excerpt = 'Cách chọn khung cho nhà xưởng nhỏ, bền và vừa túi tiền.', ?int $entry = null, string $status = 'done'): AiPostDraft
{
    $rows ??= [[ADCK_GOOD, adckLong(35)], [ADCK_GOOD, adckLong(41)]];
    $outline = new PostOutline(array_map(static fn (int $i): PostOutlineRow => new PostOutlineRow('Mục '.['một', 'hai', 'ba'][$i % 3], 'Câu hỏi '.['một', 'hai', 'ba'][$i % 3].'?', [], 80), array_keys($rows)));
    $brief = new PostBrief('Chọn khung nhà xưởng', PostKind::Guide, PostAudience::cases()[0], PostTone::cases()[0], PostLength::Short, 'vi', keyword: $keyword, links: $links);

    return app(Tenancy::class)->enter(1, function () use ($user, $rows, $outline, $brief, $excerpt, $entry, $status): AiPostDraft {
        $draft = new AiPostDraft(['ulid' => (string) Str::ulid(), 'site_id' => 1, 'user_id' => $user->id, 'entry_id' => $entry, 'locale' => 'vi']);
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

    return adckOn(fn (AiDraftCheck $c): array => $c->start($user, $draft->ulid, $keys ?? $view['all']['keys'], $most ?? $view['all']['most'], $view['fixes']['saw'] ?? null));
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
});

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
            ->and(adckOn(fn (AiDraftCheck $c): array => $c->start($user, $draft->ulid, ['short_sentences'], 9999), $site)['code'])->toBe('gone')
            ->and(adckOn(fn (AiDraftCheck $c): array => $c->ask($user, $draft->ulid), $site)['code'])->toBe('gone')
            ->and(adckOn(fn (AiDraftCheck $c): array => $c->apply($user, $draft->ulid, $saw), $site)['code'])->toBe('gone')
            ->and(adckOn(fn (AiDraftCheck $c): array => $c->undo($user, $draft->ulid, $saw, 'short_sentences'), $site)['code'])->toBe('gone');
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
    $saw = adckView($this->user, $draft)['fixes']['saw'];
    $used = adckUsed();
    $take();
    $this->user = $this->user->fresh();
    expect(adckOn(fn (AiDraftCheck $c): array => $c->apply($this->user, $draft->ulid, $saw))['code'])->toBe($code)
        ->and(adckOn(fn (AiDraftCheck $c): array => $c->start($this->user, $draft->ulid, ['short_sentences'], 9999, $saw))['ok'])->toBeFalse()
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
