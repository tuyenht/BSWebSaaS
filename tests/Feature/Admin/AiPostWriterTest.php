<?php

use App\Modules\Admin\Jobs\WritePostStep;
use App\Modules\Admin\Livewire\Entries\AiPostWriter;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Ai\AiUsageMeter;
use App\Modules\Shared\Ai\Content\FigureKind;
use App\Modules\Shared\Ai\Content\PostFigure;
use App\Modules\Shared\Ai\Writing\PostBlock;
use App\Modules\Shared\Ai\Writing\PostBlockKind;
use App\Modules\Shared\Ai\Writing\PostBrief;
use App\Modules\Shared\Ai\Writing\PostExtra;
use App\Modules\Shared\Ai\Writing\PostOutline;
use App\Modules\Shared\Ai\Writing\PostOutlineRow;
use App\Modules\Shared\Ai\Writing\WrittenFinish;
use App\Modules\Shared\Ai\Writing\WrittenOutline;
use App\Modules\Shared\Ai\Writing\WrittenSection;
use App\Modules\Shared\Contracts\PostWriter;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportReactiveProps\CannotMutateReactivePropException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The writing panel: what it shows and asks for. The door itself (AiPostDrafts) has its own tests; here is
 * that the panel goes through it with the draft the person was shown, says its sentences, keeps what was
 * typed, prints what the AI and the customer wrote as text only, and reads little while it waits. The
 * writer is a fake behind the contract; the queued steps are run by hand, outside any request.
 */

final class AwpWriter implements PostWriter
{
    public function outline(PostBrief $brief, ?AiUsageMeter $meter = null): WrittenOutline
    {
        $meter?->add(1000, 500);

        return new WrittenOutline(new PostOutline([
            new PostOutlineRow('Tóm tắt', '', [], 20, PostExtra::Summary),
            new PostOutlineRow('Vì sao <script>a()</script>', 'Vì sao "chọn"?', ['Độ bền', 'Giá'], 30),
            new PostOutlineRow('Cách chọn', 'Chọn thế nào?', [], 40),
        ]), [new PostFigure(FigureKind::cases()[0], '30%', 1)]);
    }

    public function section(PostBrief $brief, PostOutline $outline, int $index, string $endOfPrevious = '', string $digest = '', string $replaced = '', ?AiUsageMeter $meter = null): WrittenSection
    {
        $meter?->add(1000, 500);

        return new WrittenSection([new PostBlock(PostBlockKind::Paragraph, '<img src=x onerror=a()> javascript:alert(1) dòng '.$index)], []);
    }

    public function finish(PostBrief $brief, PostOutline $outline, string $digest, ?AiUsageMeter $meter = null): WrittenFinish
    {
        return new WrittenFinish(['Một', 'Hai', 'Ba'], 'Mô tả ngắn');
    }
}

/** @param  list<string>  $can */
function awpMember(array $can = ['entries.view', 'entries.create', 'entries.edit.any'], string $role = 'editor-awp', int $site = 1): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, $role, $can));
    app(TeamContext::class)->forget();

    return $user;
}

/** One request: $do in website $site, nothing kept after it. */
function awpOn(Closure $do, int $site = 1): mixed
{
    try {
        return app(Tenancy::class)->enter($site, $do);
    } finally {
        app(TeamContext::class)->forget();
        app()->forgetScopedInstances();
    }
}

/** @param  array<string, mixed>  $with */
function awpPanel(User $user, array $with = [], int $site = 1): Testable
{
    return awpOn(fn (): Testable => Livewire::actingAs($user)
        ->test(AiPostWriter::class, ['ulid' => null, 'locale' => 'vi', 'title' => 'Chọn thép làm nhà xưởng', 'category' => null, 'filled' => [], ...$with])
        ->call('open'), $site);
}

function awpFeature(string $key, bool|int $value, int $site = 1): void
{
    DB::connection('pgsql_admin')->table('site_features')->upsert(
        [['site_id' => $site, 'feature_key' => $key, 'value' => json_encode($value), 'created_at' => now(), 'updated_at' => now()]],
        ['site_id', 'feature_key'], ['value', 'updated_at'],
    );
    app()->forgetScopedInstances();
}

/** Run the steps queued and not run yet, at most $most of them. */
function awpWork(int $most = 50): void
{
    static $done = null;
    $done ??= new WeakMap;
    for ($ran = 0; $ran < $most; $ran++) {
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

function awpRow(): ?stdClass
{
    return DB::connection('pgsql_admin')->table('ai_post_drafts')->orderBy('id')->first();
}

/** The headings of the stored outline, in order. */
function awpHeadings(): array
{
    return array_column(json_decode((string) awpRow()?->outline, true)['rows'], 'heading');
}

/** A panel whose outline is there. */
function awpOutlined(User $user, array $with = []): Testable
{
    $panel = awpPanel($user, $with);
    awpOn(fn () => $panel->call('start')->assertSet('step', 'outline')->assertSet('notice', ''));
    awpWork();
    awpOn(fn () => $panel->call('poll')->assertCount('order', 3));

    return $panel;
}

/** @return array{ulid: string, id: int} */
function awpCategory(?string $section = null): array
{
    return app(Tenancy::class)->enter(1, function () use ($section): array {
        $category = Taxonomy::query()->create(['ulid' => (string) Str::ulid(), 'vocabulary' => 'post_cat', 'position' => 0]);
        if ($section !== null) {
            ContentSection::query()->create(['key' => $section, 'label' => $section, 'entry_type' => 'post', 'taxonomy_id' => $category->id, 'permission_prefix' => 'entries', 'sort_order' => 2]);
        }

        return ['ulid' => (string) $category->ulid, 'id' => $category->id];
    });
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
    awpFeature('ai.write_post', true);
    Queue::fake();
    app()->instance(PostWriter::class, new AwpWriter);
    $this->user = awpMember();
});

it('reads nothing until it is opened, then starts the brief from the title with the prices of the server', function (): void {
    awpOn(function (): void {
        DB::enableQueryLog();
        $panel = Livewire::actingAs($this->user)->test(AiPostWriter::class, ['ulid' => null, 'locale' => 'vi', 'title' => 'Chọn thép', 'category' => null, 'filled' => []]);
        $asked = array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains($q['query'], 'ai_') || str_contains($q['query'], '"entries"'));
        DB::disableQueryLog();
        expect($asked)->toBe([]);
        $panel->assertDontSeeHtml('id="aw-topic"')
            ->dispatch('ai-writer-open')->assertSet('shown', true)->assertSet('form.topic', 'Chọn thép')
            ->assertSeeHtml('id="aw-topic"')
            ->assertSee(__('entries.write_ai.foot_brief', ['outline' => '120', 'total' => '7.320']));
    });
    expect(awpRow())->toBeNull();
});

it('shows the plan card with the way to the plans only to who may buy, and says why for every other refusal', function (): void {
    awpFeature('ai.write_post', false);
    awpPanel($this->user)->assertSeeHtml('data-aw-card="plan"')->assertSee(__('entries.write_ai.card_plan_ask'))
        ->assertDontSee(__('entries.write_ai.see_plans'))->assertDontSeeHtml('id="aw-topic"')->assertDontSeeHtml('data-aw-main');
    awpFeature('ai.write_post', true);

    awpPanel(awpMember(['entries.view'], 'reader-awp'))->assertSeeHtml('data-aw-card="other"')->assertSee(__('entries.write_ai.err_right'))->assertDontSeeHtml('id="aw-topic"');
    config(['bs-ai.write_post.enabled' => false]);
    awpPanel($this->user)->assertSee(__('entries.write_ai.err_off'));
});

it('opens for no post in the documents section, saved or not, and for no post that is not on the website', function (): void {
    $legal = awpCategory(LegalDocumentSection::KEY);
    $post = awpOn(function () use ($legal): string {
        $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => []]);
        $entry->assignCategories([$legal['id']]);

        return $entry->ulid;
    });
    $other = awpOn(fn (): string => Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => []])->ulid, 2);

    awpPanel($this->user, ['category' => $legal['ulid']])->assertSee(__('entries.write_ai.err_legal'));
    awpPanel($this->user, ['ulid' => $post])->assertSee(__('entries.write_ai.err_legal'));
    awpPanel($this->user, ['ulid' => $other])->assertSee(__('entries.write_ai.err_right'));
    awpPanel($this->user, ['category' => (string) Str::ulid()])->assertSee(__('entries.write_ai.err_category'));
    // the brief never came, and a call past the card starts nothing
    $panel = awpPanel($this->user, ['ulid' => $other]);
    awpOn(fn () => $panel->call('start')->assertSet('notice', __('entries.write_ai.err_right')));
    expect(awpRow())->toBeNull();
});

it('asks the section of a new post\'s category before any word is spent', function (): void {
    config(['tenancy.writes_by_plan' => true]);
    awpFeature('sections.news', true);
    $news = awpCategory('news');
    $panel = awpPanel($this->user, ['category' => $news['ulid']])->assertSet('refusal', '');
    awpFeature('sections.news', false);
    awpOn(fn () => $panel->call('start')->assertSet('step', 'brief')->assertNotSet('notice', ''));

    expect(awpRow())->toBeNull();
    Queue::assertNothingPushed();
});

it('takes nothing the browser says about the post, its language, its category or the draft', function (string $field, mixed $value, string $refused): void {
    $panel = awpPanel($this->user);
    expect(fn () => awpOn(fn () => $panel->set($field, $value)))->toThrow($refused);
})->with([
    'the post' => ['ulid', '01ARZ3NDEKTSV4RRFFQ69G5FAV', CannotUpdateLockedPropertyException::class],
    'the language' => ['locale', 'en', CannotUpdateLockedPropertyException::class],
    'the draft' => ['seen', ['ulid' => 'x', 'run' => 1, 'status' => 'done', 'words_charged' => 0], CannotUpdateLockedPropertyException::class],
    'the order of the rows' => ['order', ['r9'], CannotUpdateLockedPropertyException::class],
    'the category' => ['category', '01ARZ3NDEKTSV4RRFFQ69G5FAV', CannotMutateReactivePropException::class],
]);

it('keeps every choice on its list, whatever is sent', function (): void {
    $panel = awpPanel($this->user);
    awpOn(fn () => $panel->call('choose', 'kind', 'news')->assertSet('form.kind', 'news')->assertSet('form.tone', 'plain')
        ->call('choose', 'kind', 'evil')->assertSet('form.kind', 'news')
        ->call('choose', 'length', 'long')->assertSet('form.length', 'long')
        ->call('choose', 'topic', 'x')->assertSet('form.topic', 'Chọn thép làm nhà xưởng')
        ->call('toggle', 'extras', 'tbl')->assertSet('form.extras', ['tldr', 'def', 'src'])      // news offers no table
        ->call('toggle', 'extras', 'src')->assertSet('form.extras', ['tldr', 'def'])
        ->call('toggle', 'rules', 'we')->assertSet('form.rules', ['cliche', 'hype', 'data', 'short', 'ans', 'we'])
        ->set('form', ['kind' => 'evil', 'links' => 'x', 'extras' => [['a']]])->assertSet('form.kind', 'guide')->assertSet('form.links', [])->assertSet('form.extras', []));
});

it('names the field that is wrong and keeps everything typed, the entries not added yet too', function (): void {
    $panel = awpPanel($this->user);
    awpOn(fn () => $panel->set('form.topic', '  ')->set('form.notes', 'Ý riêng <b>của tôi</b>')->set('keywordDraft', 'thép hình')->set('materialDraft', 'https://')
        ->call('start')->assertSet('step', 'brief')->assertSet('form.notes', 'Ý riêng <b>của tôi</b>')
        ->assertSet('form.further', ['thép hình'])->assertSet('problem.field', 'topic')->assertSee(__('entries.write_ai.bad_topic_missing')));
    awpOn(fn () => $panel->set('form.topic', 'Chọn thép')->call('start')
        ->assertSet('problem.field', 'links')->assertSet('more', true)->assertSee(__('entries.write_ai.bad_links_invalid'))->assertDontSeeHtml('<b>của tôi</b>'));
    awpOn(fn () => $panel->call('drop', 'links', 0)->set('form.notes', str_repeat('a', 4001))->call('start')
        ->assertSet('problem.field', 'notes')->assertSee(__('entries.write_ai.bad_too_long', ['given' => '4.001', 'limit' => '4.000'])));
    expect(awpRow())->toBeNull();
});

it('refuses a start without words left, says so, and leaves the brief as typed', function (): void {
    aiWordsPlan(50);
    app()->forgetScopedInstances();
    $panel = awpPanel($this->user);
    awpOn(fn () => $panel->set('form.topic', 'Chủ đề của tôi')->call('start')->assertSet('step', 'brief')->assertSet('form.topic', 'Chủ đề của tôi')->assertNotSet('notice', ''));
    expect(awpRow())->toBeNull();
});

it('waits for the outline with a cheap poll that draws nothing until something changed', function (): void {
    $panel = awpPanel($this->user);
    awpOn(fn () => $panel->call('start')->assertSeeHtml('data-aw-card="outlining"')->assertSeeHtml('wire:poll.2500ms.visible="poll"'));
    awpOn(function () use ($panel): void {
        DB::enableQueryLog();
        $panel->call('poll');
        $asked = DB::getQueryLog();
        DB::disableQueryLog();
        expect(count($asked))->toBeLessThanOrEqual(12)
            ->and(array_filter($asked, fn (array $q): bool => preg_match('/ai_usage|ai_credit|^\s*(insert|update|delete)|advisory/i', $q['query']) === 1))->toBe([]);
    });
    // the third poll that finds it queued says that many people are writing
    awpOn(fn () => $panel->call('poll')->assertDontSee(__('entries.write_ai.card_busy'))->call('poll')->assertSee(__('entries.write_ai.card_busy')));
    awpWork();
    awpOn(fn () => $panel->call('poll')->assertCount('order', 3)->assertSeeHtml('data-aw-main')->assertDontSeeHtml('wire:poll')
        ->assertSee('30%')->assertDontSeeHtml('<script>a()</script>')
        ->assertSee(__('entries.write_ai.foot_outline', ['words' => '90', 'price' => '540', 'per' => '6', 'rows' => 3])));
});

it('edits the outline for free: texts, order, points, rows; and writes from what is on screen', function (): void {
    $panel = awpOutlined($this->user);
    [$first, $second, $third] = $panel->get('order');
    $used = (int) DB::connection('pgsql_admin')->table('ai_usage_monthly')->sum('words_used');
    awpOn(fn () => $panel->set("rows.{$second}.heading", 'Vì sao thép tốt')->set("rows.{$second}.question", 'Tốt ở đâu?')->call('keepOutline')
        ->assertSet('notice', '')->assertSet('order', [$first, $second, $third]));
    expect(awpHeadings())->toBe(['Tóm tắt', 'Vì sao thép tốt', 'Cách chọn']);

    awpOn(fn () => $panel->call('moveRow', $third, -1)->assertSet('order', [$first, $third, $second])
        ->call('removePoint', $second, 0)->assertSet("rows.{$second}.points", ['Giá'])
        ->call('removeRow', $first)->assertSet('order', [$third, $second])
        ->call('moveRow', 'nope', 1)->call('removeRow', 'nope')->assertSet('order', [$third, $second]));
    expect(awpHeadings())->toBe(['Cách chọn', 'Vì sao thép tốt']);

    // a new row is sent once it has a heading; without one the post is not written, and the row says why
    awpOn(fn () => $panel->call('addRow')->assertCount('order', 3)->call('write')
        ->assertSet('step', 'outline')->assertSet('problem.row', $panel->get('order')[2])->assertSee(__('entries.write_ai.bad_outline_heading_missing')));
    $new = $panel->get('order')[2];
    awpOn(fn () => $panel->set("rows.{$new}.heading", 'Bảo quản')->call('write')->assertSet('step', 'draft')->assertSeeHtml('data-aw-job="queued"'));

    expect(awpHeadings())->toBe(['Cách chọn', 'Vì sao thép tốt', 'Bảo quản'])
        ->and((int) DB::connection('pgsql_admin')->table('ai_usage_monthly')->sum('words_used'))->toBe($used);
});

it('takes no words or part of a row past the server', function (): void {
    $panel = awpOutlined($this->user);
    $key = $panel->get('order')[1];
    awpOn(fn () => $panel->set("rows.{$key}.words", 99999)->call('write')->assertSet('step', 'outline')->assertSet('problem.field', 'outline.words'));
    awpOn(fn () => $panel->set("rows.{$key}", 'x')->call('write')->assertSet('step', 'outline')->assertSet('problem.row', $key));
    expect(awpRow()->status)->toBe('outlined');
});

it('shows the text of a draft as text, and stops and goes on', function (): void {
    $panel = awpOutlined($this->user);
    awpOn(fn () => $panel->call('write'));
    awpWork(1);
    awpOn(fn () => $panel->call('poll')->assertSee(__('entries.write_ai.job_running', ['done' => 1, 'all' => 3]))
        ->assertSee('<img src=x onerror=a()>')->assertDontSeeHtml('<img src=x')->assertDontSeeHtml('href="javascript')
        ->call('stop')->assertSeeHtml('data-aw-job="stopped"')->assertDontSeeHtml('wire:poll')
        ->call('goTo', 'outline')->assertSet('step', 'draft')          // a row is written: the outline stands
        ->call('goOn')->assertSeeHtml('data-aw-job="queued"'));
    awpWork();
    awpOn(fn () => $panel->call('poll')->assertSeeHtml('data-aw-job="done"')->assertSee(__('entries.write_ai.job_done', ['all' => 3])));
});

it('asks what to do with a draft from another time, and clears it only by starting the new one', function (): void {
    awpOutlined($this->user);
    $old = awpRow()->ulid;
    $panel = awpPanel($this->user)->assertSeeHtml('data-aw-card="waiting"')->assertDontSeeHtml('id="aw-topic"')->assertDontSeeHtml('data-aw-main');
    awpOn(fn () => $panel->call('resumeDraft')->assertSet('step', 'outline')->assertCount('order', 3));

    $panel = awpPanel($this->user, ['title' => 'Bài khác']);
    awpOn(fn () => $panel->call('startOver')->assertSet('step', 'brief')->assertSet('form.topic', 'Bài khác')->assertSeeHtml('data-aw-card="waiting_brief"'));
    expect(awpRow())->status->toBe('outlined')->ulid->toBe($old);
    awpOn(fn () => $panel->call('start')->assertSeeHtml('data-aw-card="outlining"'));
    expect(awpRow())->status->toBe('outline_queued')->and(json_decode(awpRow()->brief, true)['topic'])->toBe('Bài khác');
});

it('starts over no draft that went on in another tab: it shows that one, and says so', function (): void {
    awpOutlined($this->user);
    $here = awpPanel($this->user);
    awpOn(fn () => $here->call('startOver')->set('form.topic', 'Chủ đề ở đây'));
    $there = awpPanel($this->user);
    awpOn(fn () => $there->call('resumeDraft')->call('write'));
    awpWork();

    awpOn(fn () => $here->call('start')->assertSet('step', 'draft')->assertSet('notice', __('entries.write_ai.err_changed'))
        ->assertSee(__('entries.write_ai.job_done', ['all' => 3]))->assertSet('form.topic', 'Chủ đề ở đây'));
    expect(awpRow()->status)->toBe('done');
});

it('writes no outline over one edited in another tab', function (): void {
    $here = awpOutlined($this->user);
    $there = awpPanel($this->user);
    awpOn(fn () => $there->call('resumeDraft'));
    $key = $there->get('order')[2];
    awpOn(fn () => $there->set("rows.{$key}.heading", 'Ở tab kia')->call('keepOutline'));

    $mine = $here->get('order')[2];
    awpOn(fn () => $here->set("rows.{$mine}.heading", 'Ở tab này')->call('write')->assertSet('step', 'outline')->assertSet('notice', __('entries.write_ai.err_changed'))
        ->assertSeeHtml('data-aw-row')->assertSet('rows.'.$here->get('order')[2].'.heading', 'Ở tab kia'));
    expect(awpHeadings()[2])->toBe('Ở tab kia')->and(awpRow()->status)->toBe('outlined');
});

it('shows no draft of another person or another website', function (): void {
    awpOutlined($this->user);
    awpPanel(awpMember(role: 'second-awp'))->assertSet('asks', false)->assertSet('seen', null)->assertSeeHtml('id="aw-topic"');
    awpFeature('ai.write_post', true, 2);
    awpOn(fn () => grantRole($this->user, 'editor-awp-two', ['entries.view', 'entries.create', 'entries.edit.any']), 2);
    awpPanel($this->user, site: 2)->assertSet('seen', null);
});

it('closes with the draft and the typed text kept, and goes on where it was', function (): void {
    $panel = awpPanel($this->user);
    awpOn(fn () => $panel->set('form.topic', 'Đang gõ dở')->call('shut')->assertSet('shown', false)->assertDontSeeHtml('id="aw-topic"')
        ->call('open')->assertSet('form.topic', 'Đang gõ dở')->assertSee('Đang gõ dở'));
    awpOn(fn () => $panel->call('runStep')->assertSet('step', 'outline'));      // ⌘/Ctrl + Enter
    awpWork();
    awpOn(fn () => $panel->call('poll'));
    $key = $panel->get('order')[1];
    // Escape leaves the field with no change event: what was typed goes with the closing
    awpOn(fn () => $panel->set("rows.{$key}.heading", 'Gõ rồi đóng')->call('shut'));
    expect(awpHeadings()[1])->toBe('Gõ rồi đóng');
    awpOn(fn () => $panel->call('open')->assertSet('asks', false)->assertSet('step', 'outline')->assertSee('Gõ rồi đóng'));
});

it('says that a draft cleared elsewhere is gone, and goes back to the brief as typed', function (): void {
    $panel = awpOutlined($this->user);
    DB::connection('pgsql_admin')->table('ai_post_drafts')->delete();
    awpOn(fn () => $panel->call('write')->assertSet('step', 'brief')->assertSet('seen', null)->assertSet('notice', __('entries.write_ai.err_gone'))->assertSet('form.topic', 'Chọn thép làm nhà xưởng'));
});
