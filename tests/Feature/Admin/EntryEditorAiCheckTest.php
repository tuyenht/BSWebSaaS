<?php

declare(strict_types=1);

use App\Modules\Admin\Jobs\EditTextStep;
use App\Modules\Admin\Livewire\Entries\AiPostWriter;
use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Models\AiPostDraft;
use App\Modules\Admin\Support\Ai\AiDraftCheck;
use App\Modules\Admin\Support\Ai\AiPostDrafts;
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
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The checks of a finished draft in the writer's panel: the step and what opens it, a fix started once and only at the
 * price drawn, its texts brought into the draft and taken out again, and nothing going into the post meanwhile. What
 * is checked and charged has its own tests (AiDraftCheckTest). The editor is a fake and the jobs are run by hand.
 */

/** Writes «mới N» for every passage asked for. */
final class EackEditor implements TextEditor
{
    public int $edits = 0;

    public int $checks = 0;

    public ?Closure $during = null;

    public function edit(EditRequest $request, ?AiUsageMeter $meter = null): EditedText
    {
        $this->edits++;
        $meter?->add(1000, 500);
        if ($this->during !== null) {
            ($this->during)();
        }
        $place = $request->instruction->place();

        return new EditedText(array_values(array_map(
            static fn (int $n): EditedPassage => new EditedPassage($n, $place, $place === EditPlace::Instead ? $request->asked()[$n]->kind : PassageKind::Text, "mới{$n}"),
            array_keys($request->asked()),
        )));
    }

    public function check(CheckRequest $request, ?AiUsageMeter $meter = null): TextVerdict
    {
        $this->checks++;
        $meter?->add(1000, 500);

        return new TextVerdict([], [], CallVerdict::Real, null);
    }
}

const EACK_GOOD = 'Khung nhà xưởng làm bằng loại này bền và nhẹ, nên thợ dựng nhanh hơn và ít phải sơn lại. Chủ nhà tính được chi phí ngay từ đầu trước khi mua.';

function eackLong(): string
{
    return 'Câu '.implode(' ', array_fill(0, 40, 'chữ')).'.';
}

/** One request in website 1, nothing kept after it. */
function eackOn(Closure $do): mixed
{
    app()->forgetScopedInstances();
    try {
        return app(Tenancy::class)->enter(1, $do);
    } finally {
        app(TeamContext::class)->forget();
        app()->forgetScopedInstances();
    }
}

function eackSwitch(bool $on): void
{
    DB::connection('pgsql_admin')->table('site_features')->upsert(
        [['site_id' => 1, 'feature_key' => 'ai.write_post', 'value' => json_encode($on), 'created_at' => now(), 'updated_at' => now()]],
        ['site_id', 'feature_key'], ['value', 'updated_at'],
    );
    app()->forgetScopedInstances();
}

/** A draft of two rows; the second paragraph of each is one long sentence, so its fix is «short_sentences». */
function eackDraft(User $user, string $status = 'done'): AiPostDraft
{
    $outline = (new PostOutline([new PostOutlineRow('Mục một', 'Câu hỏi một?', [], 80), new PostOutlineRow('Mục hai', 'Câu hỏi hai?', [], 80)]))->toStorage();
    $row = (new WrittenSection([new PostBlock(PostBlockKind::Paragraph, text: EACK_GOOD), new PostBlock(PostBlockKind::Paragraph, text: eackLong())]))->toStorage();

    return eackOn(function () use ($user, $status, $outline, $row): AiPostDraft {
        $draft = new AiPostDraft(['ulid' => (string) Str::ulid(), 'site_id' => 1, 'user_id' => $user->id, 'entry_id' => null, 'locale' => 'vi']);
        $draft->put([
            'status' => $status, 'step' => 'finish', 'run' => 1, 'words_charged' => 0, 'outline' => $outline, 'outline_written' => ['outline' => $outline, 'to_read' => []],
            'brief' => (new PostBrief('Chọn khung nhà xưởng', PostKind::Guide, PostAudience::cases()[0], PostTone::cases()[0], PostLength::Short, 'vi'))->toStorage(),
            'sections' => [$row, $row], 'finish' => $status === 'done' ? (new WrittenFinish(['Chọn khung nhà xưởng nhỏ'], 'Cách chọn khung cho nhà xưởng nhỏ, bền và vừa túi tiền.'))->toStorage() : null,
        ]);

        return $draft;
    });
}

/** The panel on the draft that waits there, at the step «Bản nháp». @param  array<string, mixed>  $with */
function eackPanel(User $user, array $with = []): Testable
{
    $panel = eackOn(fn (): Testable => Livewire::actingAs($user)
        ->test(AiPostWriter::class, ['ulid' => null, 'locale' => 'vi', 'title' => 'Chọn khung', 'category' => null, 'filled' => [], 'page' => [], ...$with])->call('open'));

    return eackOn(fn (): Testable => $panel->call('resumeDraft')->assertSet('step', 'draft'));
}

function eackCall(Testable $panel, string $method, mixed ...$with): Testable
{
    return eackOn(fn (): Testable => $panel->call($method, ...$with));
}

/** A press on the checks, at what is drawn now. */
function eackPress(Testable $panel, string $method, string ...$what): Testable
{
    return eackCall($panel, $method, ...[...$what, $panel->get('checked')['mark']]);
}

/** Run the jobs queued and not run yet, the ones they queue too. */
function eackWork(): void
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

/** The second paragraph of each row as it is stored now. @return list<string> */
function eackTexts(): array
{
    $stored = json_decode((string) DB::connection('pgsql_admin')->table('ai_post_drafts')->value('sections'), true);

    return array_map(static fn (array $section): string => $section['blocks'][1]['text'], $stored);
}

beforeEach(function (): void {
    app()->setLocale('vi');
    truncateRbac();
    seedTenancy();
    resetAiLedger();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    cache()->flush();
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key', 'bs-ai.write_post.enabled' => true, 'bs-ai.rewrite.enabled' => true, 'bs-ai.check.enabled' => true]);
    aiWordsPlan(10_000);
    eackSwitch(true);
    Queue::fake();
    $this->editor = new EackEditor;
    app()->instance(TextEditor::class, $this->editor);
    $this->user = User::factory()->create();
    eackOn(fn () => grantRole($this->user, 'editor-eack', ['entries.view', 'entries.create', 'entries.edit.any']));
});

it('opens the checks of a finished draft by the main button, and asks the free question once for a text', function (): void {
    eackDraft($this->user);
    $panel = eackPanel($this->user)->assertSeeHtml('data-aw-main="check"')->assertSeeHtml('data-aw-lines data-aw-keep tabindex="-1"')->assertSeeHtml('data-aw-keep tabindex="-1" data-aw-line="')->assertSee(__('entries.ai_check.skip'));
    Queue::assertNotPushed(EditTextStep::class);

    eackCall($panel, 'openCheck', $panel->get('seen'))->assertSet('step', 'check')->assertSeeHtml('data-aw-score')
        ->assertSeeHtml('data-aw-criterion="intent" data-aw-is="looking"')->assertSeeHtml('wire:poll')->assertSeeHtml('data-aw-main="insert"')
        // where the keyboard focus goes back to once a pressed button is gone
        ->assertSeeHtml('data-aw-score data-aw-keep tabindex="-1"')->assertSeeHtml('data-aw-keep tabindex="-1" data-aw-criterion="intent"');
    Queue::assertPushed(EditTextStep::class, 1);
    eackWork();
    eackCall($panel, 'poll')->assertSeeHtml('data-aw-criterion="intent" data-aw-is="ok"')->assertDontSeeHtml('wire:poll');

    // back and there again: the answer is about this text still
    eackCall($panel, 'goTo', 'draft')->assertSet('step', 'draft');
    eackCall($panel, 'openCheck', $panel->get('seen'))->assertSet('step', 'check');
    expect($this->editor->checks)->toBe(1);
    Queue::assertPushed(EditTextStep::class, 1);
});

it('asks nothing when the step is opened from the head', function (): void {
    eackDraft($this->user);
    eackCall(eackPanel($this->user), 'goTo', 'check')->assertSet('step', 'check')->assertSeeHtml('data-aw-criterion="intent" data-aw-is="unasked"');
    Queue::assertNotPushed(EditTextStep::class);
});

it('has no checks for a draft that is not finished', function (): void {
    eackDraft($this->user, 'stopped');
    $panel = eackPanel($this->user)->assertDontSeeHtml('data-aw-lines')->assertDontSeeHtml('data-aw-main="check"');
    eackCall($panel, 'goTo', 'check')->assertSet('step', 'draft');
    eackCall($panel, 'openCheck', $panel->get('seen'))->assertSet('step', 'draft');
});

it('still puts the draft into the post at once by the button beside, and closes by the main one after the check', function (): void {
    eackDraft($this->user);
    $panel = eackPanel($this->user);
    eackCall($panel, 'insert')->assertDispatched('ai-writer-insert');

    $panel = eackPanel($this->user);
    eackCall($panel, 'goTo', 'check');
    eackCall($panel, 'runStep', $panel->get('seen'), 'insert')->assertDispatched('ai-writer-insert');
    $sent = collect($panel->effects['dispatches'])->firstWhere('name', 'ai-writer-insert')['params'];
    eackOn(fn () => $panel->dispatch('ai-writer-inserted', no: $sent['no'], done: ['title', 'excerpt', 'body'], kept: [], same: []));
    $panel->assertSet('step', 'check')->assertSeeHtml('data-aw-main="close"')->assertSee(__('entries.ai_check.insert_again'));
    // the key names the button it was pressed at: one that turned into another is passed over
    eackCall($panel, 'runStep', $panel->get('seen'), 'insert')->assertNotDispatched('ai-writer-insert')->assertSet('shown', true);
    eackCall($panel, 'runStep', $panel->get('seen'), 'close')->assertSet('shown', false);
});

it('starts a fix at the price drawn on its button, and once for a double press', function (): void {
    eackDraft($this->user);
    $panel = eackPanel($this->user);
    eackCall($panel, 'goTo', 'check');
    ['mark' => $mark, 'prices' => $prices] = $panel->get('checked');
    $panel->assertSee(__('entries.ai_check.with_price', ['fix' => __('entries.ai_check.fix_short_sentences'), 'price' => number_format($prices['short_sentences']['most'], 0, ',', '.')]));

    eackCall($panel, 'fix', 'short_sentences', $mark)->assertSeeHtml('data-aw-fixes="run"')->assertSet('notice', '');
    eackCall($panel, 'fix', 'short_sentences', $mark)->assertSet('notice', '');
    Queue::assertPushed(EditTextStep::class, 1);
});

it('draws the texts of a fix that ended in another tab before a new one may start', function (): void {
    eackDraft($this->user);
    $panel = eackPanel($this->user);
    $other = eackPanel($this->user);
    eackPress($other, 'fix', 'short_sentences');
    eackWork();
    $jobs = Queue::pushed(EditTextStep::class)->count();
    eackPress($panel, 'fix', 'short_sentences')->assertSet('notice', __('entries.ai_check.fix_held'))->assertSeeHtml('data-aw-fixes="done"');
    expect(eackTexts()[0])->toStartWith('mới')->and(Queue::pushed(EditTextStep::class)->count())->toBe($jobs);
});

it('goes on offering to put in the ticked parts that are not in the post yet', function (): void {
    eackDraft($this->user);
    $panel = eackPanel($this->user, ['filled' => ['excerpt']]);
    $put = function (array $done) use ($panel): void {
        $sent = collect($panel->effects['dispatches'])->firstWhere('name', 'ai-writer-insert')['params'];
        eackOn(fn () => $panel->dispatch('ai-writer-inserted', no: $sent['no'], done: $done, kept: [], same: []));
    };
    eackCall($panel, 'insert', 'title');
    $put(['title']);
    eackCall($panel, 'goTo', 'check')->assertSeeHtml('data-aw-main="insert"');
    // a line of the person's own that they chose to keep is decided on too
    eackCall($panel, 'insert')->assertSet('ask', 'conflict');
    eackCall($panel, 'resolve', 'skip');
    $put(['title', 'body']);
    $panel->assertSet('inserted', ['title', 'body'])->assertSeeHtml('data-aw-main="close"');
    eackOn(fn () => $panel->dispatch('ai-writer-undone', part: 'body')->assertSeeHtml('data-aw-main="insert"'));
});

/** What the editor answers to the last hand-over. @param  list<string>  $done  @param  list<string>  $kept  @param  list<string>  $same */
function eackAnswer(Testable $panel, array $done = [], array $kept = [], array $same = []): Testable
{
    $sent = collect($panel->effects['dispatches'])->firstWhere('name', 'ai-writer-insert')['params'];

    return eackOn(fn (): Testable => $panel->dispatch('ai-writer-inserted', no: $sent['no'], done: $done, kept: $kept, same: $same));
}

it('offers to close once the parts are in and the person chose to keep the rest as the page has it', function (): void {
    eackDraft($this->user);
    $panel = eackPanel($this->user, ['filled' => ['title', 'excerpt', 'body']]);
    foreach (['title', 'excerpt'] as $part) {
        eackCall($panel, 'insert', $part)->assertSet('ask', 'conflict');
        eackCall($panel, 'resolve', 'replace');
        eackAnswer($panel, [$part]);
    }
    eackCall($panel, 'goTo', 'check')->assertSeeHtml('data-aw-main="insert"')
        // what went in is still said while the body waits
        ->assertSee(__('entries.write_ai.inserted', ['parts' => mb_strtolower(__('entries.write_ai.part_title').', '.__('entries.write_ai.part_excerpt'))]));
    eackCall($panel, 'insert');
    eackCall($panel, 'resolve', 'skip')->assertNotDispatched('ai-writer-insert')->assertSet('notice', __('entries.write_ai.insert_none'))->assertSeeHtml('data-aw-main="close"');
});

it('does not say it is done when every part was left as the page has it', function (): void {
    eackDraft($this->user);
    $panel = eackPanel($this->user, ['filled' => ['title', 'excerpt', 'body']]);
    eackCall($panel, 'goTo', 'check');
    eackCall($panel, 'insert');
    eackCall($panel, 'resolve', 'skip')->assertSet('notice', __('entries.write_ai.insert_none'))->assertSeeHtml('data-aw-main="insert"');
});

it('offers to close when the page held the ticked parts already, also when another part is not ticked', function (): void {
    eackDraft($this->user);
    $panel = eackPanel($this->user);
    eackCall($panel, 'goTo', 'check');
    eackOn(fn () => $panel->set('pick', ['title', 'excerpt']));
    eackCall($panel, 'insert');
    eackAnswer($panel, same: ['title', 'excerpt'])->assertSet('inserted', [])->assertSeeHtml('data-aw-main="close"')->assertSee(__('entries.ai_check.foot_in'));
    eackOn(fn () => $panel->set('pick', ['title', 'excerpt', 'body'])->assertSeeHtml('data-aw-main="insert"'));
});

it('says that a part was left as the page has it, not that it is in', function (): void {
    eackDraft($this->user);
    $panel = eackPanel($this->user, ['filled' => ['title', 'excerpt', 'body']]);
    eackCall($panel, 'goTo', 'check');
    eackCall($panel, 'insert', 'title');
    eackCall($panel, 'resolve', 'replace');
    eackAnswer($panel, same: ['title']);
    eackCall($panel, 'insert');
    eackCall($panel, 'resolve', 'skip')->assertSeeHtml('data-aw-main="close"')->assertSee(__('entries.ai_check.foot_left'))->assertDontSee(__('entries.ai_check.foot_in'));
});

it('offers to put the title in again once another one is chosen', function (): void {
    eackDraft($this->user);
    $panel = eackPanel($this->user);
    eackCall($panel, 'goTo', 'check');
    eackCall($panel, 'insert');
    eackAnswer($panel, ['title', 'excerpt', 'body'])->assertSeeHtml('data-aw-main="close"');
    eackOn(fn () => $panel->set('titleAt', '1')->assertSeeHtml('data-aw-main="insert"'));
});

it('offers the title again when another one was chosen before the editor answered', function (): void {
    $draft = eackDraft($this->user);
    $titles = (new WrittenFinish(['Chọn khung nhà xưởng nhỏ', 'Khung cho nhà xưởng nhỏ'], 'Cách chọn khung cho nhà xưởng nhỏ, bền và vừa túi tiền.'))->toStorage();
    DB::connection('pgsql_admin')->table('ai_post_drafts')->where('id', $draft->id)->update(['finish' => json_encode($titles)]);
    $panel = eackPanel($this->user);
    eackCall($panel, 'goTo', 'check');
    eackCall($panel, 'insert');
    $sent = collect($panel->effects['dispatches'])->firstWhere('name', 'ai-writer-insert')['params'];
    expect($sent['parts']['title']['at'])->toBe(0);
    eackOn(fn () => $panel->set('titleAt', '1')->dispatch('ai-writer-inserted', no: $sent['no'], done: ['title', 'excerpt', 'body'], kept: [], same: [])
        ->assertSeeHtml('data-aw-main="insert"'));

    eackCall($panel, 'insert');
    expect(collect($panel->effects['dispatches'])->firstWhere('name', 'ai-writer-insert')['params']['parts']['title']['at'])->toBe(1);
    eackAnswer($panel, ['title'], same: ['excerpt', 'body'])->assertSeeHtml('data-aw-main="close"');
});

it('names the draft that is shown at every button that puts a part into the post', function (): void {
    eackDraft($this->user);
    $panel = eackPanel($this->user, ['filled' => ['title']]);
    $calls = static fn (string $html): array => preg_match_all('/wire:click="((?:insert|resolve)\b[^"]*)"/', html_entity_decode($html, ENT_QUOTES), $found) > 0 ? $found[1] : [];
    $seen = [];
    foreach (['draft', 'check'] as $step) {
        eackCall($panel, 'goTo', $step);
        $seen = [...$seen, ...$calls($panel->html())];
        eackCall($panel, 'insert')->assertSet('ask', 'conflict');
        $seen = [...$seen, ...$calls($panel->html())];
        eackOn(fn () => $panel->set('ask', ''));
    }
    expect(array_filter($seen, static fn (string $call): bool => ! str_ends_with($call, 'drawn())')))->toBe([])
        ->and($seen)->toContain("insert('title', false, drawn())", "insert('', false, drawn())", "insert('', true, drawn())", "resolve('replace', drawn())");
});

it('offers to put a part in again when a later try did not get it into the page', function (array $done, array $kept): void {
    eackDraft($this->user);
    $panel = eackPanel($this->user, ['filled' => ['body']]);
    eackCall($panel, 'goTo', 'check');
    eackCall($panel, 'insert');
    eackCall($panel, 'resolve', 'skip');
    eackAnswer($panel, ['title', 'excerpt'])->assertSeeHtml('data-aw-main="close"');
    eackCall($panel, 'insert');
    eackCall($panel, 'resolve', 'replace');
    eackAnswer($panel, $done, $kept)->assertNotSet('notice', '')->assertSeeHtml('data-aw-main="insert"');
})->with(['kept back' => [['title', 'excerpt'], ['body']], 'no answer about it' => [['title', 'excerpt'], []]]);

it('puts nothing into the post by a press made at a draft that was not shown any more', function (): void {
    eackDraft($this->user);
    $panel = eackPanel($this->user, ['filled' => ['title']]);
    $old = $panel->get('seen');
    eackPress($panel, 'fix', 'short_sentences');
    eackWork();
    eackCall($panel, 'goTo', 'check')->assertSeeHtml('data-aw-fixes="done"')->assertNotSet('seen', $old);

    // pressed before the texts were drawn, sent after they came in
    $moved = AiPostDrafts::sentence('changed');
    eackCall($panel, 'insert', 'body', false, $old)->assertNotDispatched('ai-writer-insert')->assertSet('notice', $moved);
    eackCall($panel, 'insert', '', true, ['made' => 'up'])->assertNotDispatched('ai-writer-insert')->assertSet('shown', true);
    eackCall($panel, 'insert', 'title', false, $panel->get('seen'))->assertSet('ask', 'conflict');
    eackCall($panel, 'resolve', 'replace', $old)->assertNotDispatched('ai-writer-insert')->assertSet('notice', $moved);

    eackCall($panel, 'insert', 'title', false, $panel->get('seen'));
    eackCall($panel, 'resolve', 'replace', $panel->get('seen'))->assertDispatched('ai-writer-insert');
});

it('says that a part is still on its way when only some of the texts came in', function (): void {
    eackDraft($this->user);
    $panel = eackPanel($this->user);
    $other = eackPanel($this->user);
    eackPress($panel, 'fix', 'short_sentences');
    eackWork();
    // stopped in another tab while its last part is still written
    DB::connection('pgsql_admin')->table('ai_text_runs')->update(['status' => 'stopped', 'step_started_at' => now()]);
    eackCall($other, 'insert')->assertNotDispatched('ai-writer-insert')->assertSet('notice', __('entries.ai_check.insert_coming'));
});

it('starts nothing at a price that is no longer the one drawn, without a mark, or by a name nobody offered', function (): void {
    $draft = eackDraft($this->user);
    $panel = eackPanel($this->user);
    $old = $panel->get('checked')['mark'];
    DB::connection('pgsql_admin')->table('ai_post_drafts')->where('id', $draft->id)->update(['run' => 2]);
    // the draft itself moved on: that is what is said
    eackCall($panel, 'fix', 'short_sentences', $old)->assertSet('notice', AiPostDrafts::sentence('changed'));

    foreach ([null, '', ['x'], 5, 'made-up'] as $mark) {
        eackCall($panel, 'fix', 'short_sentences', $mark);
    }
    eackPress($panel, 'fix', 'no_such_fix');
    Queue::assertNotPushed(EditTextStep::class);
});

it('starts nothing over a text that changed since it was drawn, and draws the new one to be pressed anew', function (): void {
    $draft = eackDraft($this->user);
    $panel = eackPanel($this->user);
    $stored = json_decode((string) DB::connection('pgsql_admin')->table('ai_post_drafts')->value('sections'), true);
    $stored[0]['blocks'][1]['text'] = eackLong().' Thêm.';
    DB::connection('pgsql_admin')->table('ai_post_drafts')->where('id', $draft->id)->update(['sections' => json_encode($stored)]);

    eackPress($panel, 'fix', 'short_sentences')->assertSet('notice', AiDraftCheck::sentence('changed'));
    Queue::assertNotPushed(EditTextStep::class);
    eackPress($panel, 'fix', 'short_sentences')->assertSet('notice', '')->assertSeeHtml('data-aw-fixes="run"');
    Queue::assertPushed(EditTextStep::class, 1);
});

it('starts nothing for a person whose right was taken away meanwhile', function (): void {
    eackDraft($this->user);
    $panel = eackPanel($this->user);
    $mark = $panel->get('checked')['mark'];
    DB::connection('pgsql_admin')->table('model_has_roles')->where('model_id', $this->user->id)->delete();
    app(TeamContext::class)->forget();
    $this->actingAs($this->user->fresh());
    eackCall($panel, 'fix', 'short_sentences', $mark)->assertNotSet('notice', '');
    Queue::assertNotPushed(EditTextStep::class);
});

it('asks the free question again after it failed', function (): void {
    eackDraft($this->user);
    $panel = eackPanel($this->user);
    eackCall($panel, 'openCheck', $panel->get('seen'));
    DB::connection('pgsql_admin')->table('ai_text_runs')->update(['status' => 'failed', 'error_code' => 'answer', 'step_started_at' => null]);
    eackCall($panel, 'poll')->assertSeeHtml('data-aw-criterion="intent" data-aw-is="failed"')->assertSee(__('entries.ai_check.read_again'));
    eackPress($panel, 'readAgain')->assertSeeHtml('data-aw-criterion="intent" data-aw-is="looking"');
    Queue::assertPushed(EditTextStep::class, 2);
});

it('says what a failed run was charged', function (): void {
    eackDraft($this->user);
    $panel = eackPanel($this->user);
    eackPress($panel, 'fix', 'short_sentences');
    DB::connection('pgsql_admin')->table('ai_text_runs')->update(['status' => 'failed', 'error_code' => 'answer', 'words_charged' => 12, 'step_started_at' => null]);
    eackCall($panel, 'poll')->assertSeeHtml('data-aw-fixes="failed"')->assertSee(AiDraftCheck::sentence('answer'))->assertSee(__('entries.ai_check.run_stopped_sub', ['n' => 12]));
});

it('asks before the main key closes the panel over a fix, also when the parts are in the post', function (): void {
    eackDraft($this->user);
    $panel = eackPanel($this->user);
    eackCall($panel, 'insert');
    $sent = collect($panel->effects['dispatches'])->firstWhere('name', 'ai-writer-insert')['params'];
    eackOn(fn () => $panel->dispatch('ai-writer-inserted', no: $sent['no'], done: ['title', 'excerpt', 'body'], kept: [], same: []));
    eackCall($panel, 'goTo', 'check')->assertSeeHtml('data-aw-main="close"');
    eackPress($panel, 'fix', 'short_sentences');
    eackCall($panel, 'runStep', $panel->get('seen'), 'close')->assertSet('shown', true)->assertSet('ask', 'close')->assertSee(__('entries.ai_check.close_fixing'));
});

it('lets the browser set nothing of what a press is measured by', function (string $name): void {
    eackDraft($this->user);
    $panel = eackPanel($this->user);
    eackOn(fn () => $panel->set($name, null));
})->with(['checked', 'pressedAt', 'polled', 'leftOut', 'unapplied', 'unasked', 'settled', 'handed'])->throws(CannotUpdateLockedPropertyException::class);

it('brings the paid texts into the draft when the run rests, gives the old ones back and puts them in again', function (): void {
    eackDraft($this->user);
    $panel = eackPanel($this->user);
    $fixes = count($panel->get('checked')['prices']['all_lines']['keys']);
    eackPress($panel, 'fix', 'all_lines');
    eackCall($panel, 'poll');
    // nothing moved on: nothing is drawn, the text is not read
    expect(eackCall($panel, 'poll')->effects)->not->toHaveKey('html');
    eackWork();
    expect(eackTexts())->toBe([eackLong(), eackLong()]);

    eackCall($panel, 'poll')->assertSet('step', 'draft')->assertSet('notice', '')->assertSeeHtml('data-aw-fixes="done"')->assertSee(__('entries.upgrade_ai.give_back'))->assertDontSeeHtml('wire:poll');
    $new = eackTexts();
    expect($new[0])->toStartWith('mới')->and($new[1])->toStartWith('mới');

    eackPress($panel, 'undoFix', 'short_sentences')->assertSet('notice', '')->assertSee(__('entries.upgrade_ai.keep'));
    expect(eackTexts())->toBe([eackLong(), eackLong()]);
    eackPress($panel, 'useFix', 'short_sentences')->assertSet('notice', '');
    // one call for each fix, none for giving back and putting in again
    expect(eackTexts())->toBe($new)->and($this->editor->edits)->toBe($fixes);
});

it('brings the texts of a fix whose tab was closed as the draft is opened', function (): void {
    eackDraft($this->user);
    eackPress(eackPanel($this->user), 'fix', 'short_sentences');
    eackWork();

    eackPanel($this->user)->assertSeeHtml('data-aw-fixes="done"');
    expect(eackTexts()[0])->toStartWith('mới');
});

it('puts nothing into the post while a fix runs, and the fixed draft after it', function (): void {
    eackDraft($this->user);
    $panel = eackPanel($this->user);
    eackPress($panel, 'fix', 'short_sentences');
    eackCall($panel, 'insert')->assertNotDispatched('ai-writer-insert')->assertSet('notice', __('entries.ai_check.insert_running'));

    eackWork();
    // the press brings the texts into the draft; they are seen first, and the next press hands them over
    eackCall($panel, 'insert', '', true)->assertNotDispatched('ai-writer-insert')->assertSet('shown', true)
        ->assertSet('notice', __('entries.ai_check.fixed_now'))->assertSeeHtml('data-aw-fixes="done"');
    eackCall($panel, 'insert')->assertDispatched('ai-writer-insert', fn (string $name, array $sent): bool => $sent['draft']['run'] === DB::connection('pgsql_admin')->table('ai_post_drafts')->value('run'));
    expect(eackTexts()[0])->toStartWith('mới');
});

it('keeps the fixes closed after a stop while the last part may still come in', function (): void {
    eackDraft($this->user);
    $panel = eackPanel($this->user);
    eackPress($panel, 'fix', 'short_sentences');
    DB::connection('pgsql_admin')->table('ai_text_runs')->update(['status' => 'running', 'step_started_at' => now()]);
    eackCall($panel, 'stopFix')->assertSeeHtml('data-aw-fixes="coming"')->assertSeeHtml('wire:poll');
    eackPress($panel, 'fix', 'short_sentences');
    Queue::assertPushed(EditTextStep::class, 1);
    eackCall($panel, 'insert')->assertNotDispatched('ai-writer-insert')->assertSet('notice', __('entries.ai_check.insert_coming'))->assertSee(__('entries.ai_check.close_coming'))->assertDontSee(__('entries.ai_check.close_fixing'));

    DB::connection('pgsql_admin')->table('ai_text_runs')->update(['step_started_at' => null]);
    // at rest: what was refused meanwhile is not said any more
    eackCall($panel, 'poll')->assertSeeHtml('data-aw-fixes="stopped"')->assertDontSeeHtml('wire:poll')->assertSet('notice', '');
    eackPress($panel, 'fix', 'short_sentences')->assertSeeHtml('data-aw-fixes="run"');
    Queue::assertPushed(EditTextStep::class, 2);
});

it('keeps a paid text to be copied when its passage was changed meanwhile', function (): void {
    $draft = eackDraft($this->user);
    $panel = eackPanel($this->user);
    eackPress($panel, 'fix', 'short_sentences');
    $this->editor->during = static function () use ($draft): void {
        $table = DB::connection('pgsql_admin')->table('ai_post_drafts')->where('id', $draft->id);
        $stored = json_decode((string) $table->clone()->value('sections'), true);
        $stored[0]['blocks'][1]['text'] = 'Chữ của người viết.';
        $table->update(['sections' => json_encode($stored)]);
    };
    eackWork();
    eackCall($panel, 'poll')->assertSeeHtml('data-aw-waiting')->assertSee(AiDraftCheck::leftSentence('changed'))->assertSee(__('entries.ai_check.waiting_kept'))
        // the next fix takes its place: that is said before one is started
        ->assertSee(__('entries.ai_check.undo_ends'))->assertSeeHtml('data-copy="mới');
    expect(eackTexts()[0])->toBe('Chữ của người viết.');

    eackPress($panel, 'undoFix', 'short_sentences')->assertDontSeeHtml('data-aw-waiting');
});

it('lets a new fix take the place of a run whose left-out text waits', function (): void {
    $draft = eackDraft($this->user);
    $panel = eackPanel($this->user);
    eackPress($panel, 'fix', 'short_sentences');
    $this->editor->during = static function () use ($draft): void {
        $table = DB::connection('pgsql_admin')->table('ai_post_drafts')->where('id', $draft->id);
        $stored = json_decode((string) $table->clone()->value('sections'), true);
        $stored[0]['blocks'][1]['text'] = eackLong().' Thêm.';
        $table->update(['sections' => json_encode($stored)]);
    };
    eackWork();
    eackCall($panel, 'poll')->assertSeeHtml('data-aw-waiting')->assertSee(__('entries.ai_check.undo_ends'));

    eackPress($panel, 'fix', 'short_sentences')->assertSet('notice', '')->assertSeeHtml('data-aw-fixes="run"')->assertDontSeeHtml('data-aw-waiting');
    Queue::assertPushed(EditTextStep::class, 2);
});

it('brings the paid texts at whatever is pressed first after the run ended, and drops the closing question it had asked for', function (): void {
    eackDraft($this->user);
    $panel = eackPanel($this->user);
    eackCall($panel, 'insert');
    $sent = collect($panel->effects['dispatches'])->firstWhere('name', 'ai-writer-insert')['params'];
    eackOn(fn () => $panel->dispatch('ai-writer-inserted', no: $sent['no'], done: ['title', 'excerpt', 'body'], kept: [], same: []));
    eackCall($panel, 'goTo', 'check');
    eackPress($panel, 'fix', 'short_sentences');
    eackCall($panel, 'insert')->assertSet('notice', __('entries.ai_check.insert_running'));
    eackWork();

    // what was refused because of the fix is not said any more either
    eackCall($panel, 'runStep', $panel->get('seen'), 'close')->assertSet('shown', true)->assertSet('ask', '')->assertSet('notice', '')->assertSeeHtml('data-aw-fixes="done"');
    expect(eackTexts()[0])->toStartWith('mới');
});

it('takes the closing question back when the fix ends without a text and the parts are in the post', function (): void {
    eackDraft($this->user);
    $panel = eackPanel($this->user);
    eackCall($panel, 'insert');
    $sent = collect($panel->effects['dispatches'])->firstWhere('name', 'ai-writer-insert')['params'];
    eackOn(fn () => $panel->dispatch('ai-writer-inserted', no: $sent['no'], done: ['title', 'excerpt', 'body'], kept: [], same: []));
    eackCall($panel, 'goTo', 'check');
    eackPress($panel, 'fix', 'short_sentences');
    eackCall($panel, 'runStep', $panel->get('seen'), 'close')->assertSet('ask', 'close');
    DB::connection('pgsql_admin')->table('ai_text_runs')->update(['status' => 'failed', 'error_code' => 'answer', 'step_started_at' => null]);

    eackCall($panel, 'poll')->assertSet('shown', true)->assertSet('ask', '')->assertSeeHtml('data-aw-fixes="failed"')->assertSeeHtml('data-aw-main="close"');
});

it('brings the texts of a fix that ended just before a row was written anew, once that row is there or given up', function (string $way): void {
    $draft = eackDraft($this->user);
    $panel = eackPanel($this->user);
    eackPress($panel, 'fix', 'short_sentences');
    eackWork();
    eackCall($panel, 'rewrite', 1, $panel->get('seen'));
    expect($panel->get('seen')['status'])->not->toBe('done')->and(eackTexts()[0])->not->toStartWith('mới');

    if ($way === 'stop') {   // before a worker took the row
        eackCall($panel, 'stop')->assertDontSeeHtml('data-aw-waiting');
        expect($panel->get('seen')['status'])->toBe('done')->and(eackTexts()[0])->toStartWith('mới');

        return;
    }
    DB::connection('pgsql_admin')->table('ai_post_drafts')->where('id', $draft->id)->update(['status' => 'done', 'step' => 'finish', 'step_started_at' => null]);
    eackCall($panel, 'poll')->assertDontSeeHtml('data-aw-waiting');
    expect(eackTexts()[0])->toStartWith('mới');
})->with(['written', 'stop']);

it('keeps the paid texts on the screen when they may not go in, and out of the post until they are let go', function (): void {
    eackDraft($this->user);
    $panel = eackPanel($this->user);
    eackPress($panel, 'fix', 'short_sentences');
    eackWork();
    eackSwitch(false);
    eackCall($panel, 'poll')->assertSeeHtml('data-aw-waiting')->assertSee(AiDraftCheck::sentence('plan'))->assertSee(__('entries.ai_check.put_again'));
    expect(eackTexts()[0])->toBe(eackLong());
    eackCall($panel, 'insert')->assertNotDispatched('ai-writer-insert')->assertNotSet('notice', '');

    eackSwitch(true);
    eackPress($panel, 'bringAgain')->assertDontSeeHtml('data-aw-waiting');
    expect(eackTexts()[0])->toStartWith('mới');
});

it('says a sentence when the draft was cleared in another tab', function (): void {
    eackDraft($this->user);
    $panel = eackPanel($this->user);
    $mark = $panel->get('checked')['mark'];
    DB::connection('pgsql_admin')->table('ai_post_drafts')->delete();
    eackCall($panel, 'fix', 'short_sentences', $mark)->assertNotSet('notice', '')->assertDontSeeHtml('data-aw-lines');
    eackCall($panel, 'undoFix', 'short_sentences', $mark);
    eackCall($panel, 'poll');
    Queue::assertNotPushed(EditTextStep::class);
});

it('hands an address put right to the form, which takes it only while it holds the one that was shown', function (): void {
    eackDraft($this->user);
    $panel = eackPanel($this->user, ['page' => ['address' => 'gia-khung-nha-xuong-2026']]);
    eackPress($panel, 'tidy', AiDraftCheck::ADDRESS)->assertDispatched('ai-writer-tidy', line: AiDraftCheck::ADDRESS, was: 'gia-khung-nha-xuong-2026', now: 'gia-khung-nha-xuong');
    eackPress($panel, 'tidy', 'title')->assertNotDispatched('ai-writer-tidy');

    $post = eackOn(function (): string {
        $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => []]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Giá khung', 'slug' => 'gia-khung-nha-xuong-2026', 'status' => 'draft', 'body' => ['blocks' => []]]);

        return $entry->ulid;
    });
    $editor = eackOn(fn (): Testable => Livewire::actingAs($this->user)->test(Editor::class, ['ulid' => $post])->call('openWriter'));
    expect($editor->viewData('aiWriter')['page'])->toMatchArray(['address' => 'gia-khung-nha-xuong-2026', 'pictures' => 0, 'cover' => null]);
    $send = fn (string $was) => eackOn(fn (): Testable => $editor->dispatch('ai-writer-tidy', line: AiDraftCheck::ADDRESS, was: $was, now: 'gia-khung-nha-xuong'));
    $send('dia-chi-khac')->assertSet('slug', 'gia-khung-nha-xuong-2026')->assertDispatched('bs-toast', text: AiDraftCheck::sentence('changed'));
    $send('gia-khung-nha-xuong-2026')->assertSet('slug', 'gia-khung-nha-xuong')->assertDispatched('bs-toast', text: __('entries.ai_check.tidied_address'));
});

it('names of what happens after publishing only what this website does', function (): void {
    config(['services.indexnow.enabled' => true, 'media.driver' => 'static']);
    eackDraft($this->user);
    // no address of its own: no search engine is told, and pictures are sent as they were uploaded
    eackCall(eackPanel($this->user), 'goTo', 'check')->assertSeeHtml('data-aw-after="robots"')
        ->assertDontSeeHtml('data-aw-after="index_both"')->assertDontSeeHtml('data-aw-after="index_now"')->assertDontSeeHtml('data-aw-after="pictures"');

    config(['media.driver' => 'imgproxy']);
    eackCall(eackPanel($this->user), 'goTo', 'check')->assertSeeHtml('data-aw-after="pictures"');
});

it('lists what goes into the page, ticked or not, and does not offer to put in nothing', function (): void {
    eackDraft($this->user);
    $panel = eackPanel($this->user);
    eackOn(fn () => $panel->set('pick', ['title']));
    eackCall($panel, 'goTo', 'check')->assertSee(trans_choice('entries.ai_check.insert_n', 1, ['n' => 1]))
        ->assertSee(__('entries.ai_check.going_not', ['part' => __('entries.write_ai.part_body')]));
    eackOn(fn () => $panel->set('pick', []))->assertSee(__('entries.write_ai.pick_none'));
});
