<?php

use App\Modules\Admin\Jobs\WritePostStep;
use App\Modules\Admin\Livewire\Entries\AiPostWriter;
use App\Modules\Admin\Support\Plans\AskToUpgrade;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Messages\SiteNotice;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Ai\AiUsageMeter;
use App\Modules\Shared\Ai\Content\FigureKind;
use App\Modules\Shared\Ai\Content\PostFigure;
use App\Modules\Shared\Ai\Writing\PostBlock;
use App\Modules\Shared\Ai\Writing\PostBlockKind;
use App\Modules\Shared\Ai\Writing\PostBrief;
use App\Modules\Shared\Ai\Writing\PostExtra;
use App\Modules\Shared\Ai\Writing\PostKind;
use App\Modules\Shared\Ai\Writing\PostLength;
use App\Modules\Shared\Ai\Writing\PostOutline;
use App\Modules\Shared\Ai\Writing\PostOutlineRow;
use App\Modules\Shared\Ai\Writing\WrittenFinish;
use App\Modules\Shared\Ai\Writing\WrittenOutline;
use App\Modules\Shared\Ai\Writing\WrittenSection;
use App\Modules\Shared\Contracts\PostWriter;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportReactiveProps\CannotMutateReactivePropException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Livewire\store;

/*
 * The writing panel: what it shows and asks for. The door itself (AiPostDrafts) has its own tests; here is
 * that the panel goes through it with the draft the person was shown, says its sentences, keeps what was
 * typed, prints what the AI and the customer wrote as text only, and reads little while it waits. The
 * writer is a fake behind the contract; the queued steps are run by hand, outside any request.
 */

final class AwpWriter implements PostWriter
{
    /**
     * @param  string|null  $text  what every section says; null: the usual text, with markup in it
     * @param  Closure|null  $during  run once, while the writer is asked
     */
    public function __construct(private ?string $text = null, private ?Closure $during = null) {}

    private function meanwhile(): void
    {
        [$do, $this->during] = [$this->during, null];
        $do === null || $do();
    }

    public function outline(PostBrief $brief, ?AiUsageMeter $meter = null): WrittenOutline
    {
        $this->meanwhile();
        $meter?->add(1000, 500);

        return new WrittenOutline(new PostOutline([
            new PostOutlineRow('Tóm tắt', '', [], 20, PostExtra::Summary),
            new PostOutlineRow('Vì sao <script>a()</script>', 'Vì sao "chọn"?', ['Độ bền', 'Giá'], 30),
            new PostOutlineRow('Cách chọn', 'Chọn thế nào?', [], 40),
        ]), [new PostFigure(FigureKind::cases()[0], '30%', 1)]);
    }

    public function section(PostBrief $brief, PostOutline $outline, int $index, string $endOfPrevious = '', string $digest = '', string $replaced = '', ?AiUsageMeter $meter = null): WrittenSection
    {
        $this->meanwhile();
        $meter?->add(1000, 500);

        return new WrittenSection([new PostBlock(PostBlockKind::Paragraph, $this->text ?? '<img src=x onerror=a()> javascript:alert(1) dòng '.$index)], []);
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
    awpOn(fn () => $panel->call('start', $panel->get('seen'))->assertSet('step', 'outline')->assertSet('notice', ''));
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
        expect(awpReadOut($panel))->toBe([__('entries.write_ai.foot_brief', ['outline' => '120', 'total' => '7.320'])]);
    });
    expect(awpRow())->toBeNull();
});

it('lets a member without the billing ask the people who handle it for the writer', function (): void {
    Notification::fake();
    awpFeature('ai.write_post', false);
    $owner = awpMember(['billing.manage'], 'owner-awp');
    $panel = awpPanel($this->user)->assertSeeHtml('data-aw-ask-plan')->assertSee(__('entries.write_ai.ask_plan'));
    $told = fn (): int => DB::connection('pgsql_admin')->table('audit_logs')->where('action', AskToUpgrade::ACTION)->where('actor_id', $this->user->id)->count();

    awpOn(fn () => $panel->call('askForPlan')->assertSet('told', true)->assertSee(__('admin.ask_upgrade.sent'))->assertSeeHtml('data-aw-card="plan"'));
    Notification::assertSentTo($owner, SiteNotice::class);
    expect($told())->toBe(1);

    // the second press of a double click leaves the answer; one made later tells nobody again and says so
    awpOn(fn () => $panel->call('askForPlan')->assertSet('told', true)->assertSee(__('admin.ask_upgrade.sent')));
    awpOn(fn () => $panel->call('shut')->call('askForPlan')->assertSet('notice', __('admin.ask_upgrade.sent'))->call('open')->call('askForPlan')->assertSet('told', false)->assertDontSee(__('admin.ask_upgrade.sent')));
    expect($told())->toBe(1);

    // who handles the billing is shown the plans, not a way to ask themselves
    awpPanel(awpMember(['entries.view', 'entries.create', 'entries.edit.any', 'billing.manage', 'settings.manage'], 'buyer-awp'))
        ->assertSeeHtml('data-aw-card="plan"')->assertSee(__('entries.write_ai.see_plans'))->assertDontSeeHtml('data-aw-ask-plan');
});

it('asks for the writer only while the card of the plan is what the panel shows', function (): void {
    awpMember(['billing.manage'], 'owner-awp');
    $panel = awpPanel($this->user)->assertDontSeeHtml('data-aw-ask-plan');
    awpFeature('ai.write_post', false);
    awpOn(fn () => $panel->call('askForPlan')->assertSet('notice', ''));
    expect(DB::connection('pgsql_admin')->table('audit_logs')->where('action', AskToUpgrade::ACTION)->count())->toBe(0);
});

it('shows the plan card with the way to the plans only to who may buy, and says why for every other refusal', function (): void {
    awpFeature('ai.write_post', false);
    awpPanel($this->user)->assertSeeHtml('data-aw-card="plan"')->assertSee(__('entries.write_ai.card_plan_ask'))
        ->assertDontSee(__('entries.write_ai.see_plans'))->assertDontSeeHtml('id="aw-topic"')->assertDontSeeHtml('data-aw-main="');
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
    awpOn(fn () => $panel->call('start', $panel->get('seen'))->assertSet('notice', __('entries.write_ai.err_right')));
    expect(awpRow())->toBeNull();
});

it('asks the section of a new post\'s category before any word is spent', function (): void {
    config(['tenancy.writes_by_plan' => true]);
    awpFeature('sections.news', true);
    $news = awpCategory('news');
    $panel = awpPanel($this->user, ['category' => $news['ulid']])->assertSet('refusal', '');
    awpFeature('sections.news', false);
    awpOn(fn () => $panel->call('start', $panel->get('seen'))->assertSet('step', 'brief')->assertNotSet('notice', ''));

    expect(awpRow())->toBeNull();
    Queue::assertNothingPushed();
});

it('takes nothing the browser says about the post, its language, its category or the draft', function (string $field, mixed $value, string $refused): void {
    $panel = awpPanel($this->user);
    expect(fn () => awpOn(fn () => $panel->set($field, $value)))->toThrow($refused);
})->with([
    'the post' => ['ulid', '01ARZ3NDEKTSV4RRFFQ69G5FAV', CannotMutateReactivePropException::class],
    'the language' => ['locale', 'en', CannotUpdateLockedPropertyException::class],
    'the draft' => ['seen', ['ulid' => 'x', 'run' => 1, 'status' => 'done', 'words_charged' => 0], CannotUpdateLockedPropertyException::class],
    'the order of the rows' => ['order', ['r9'], CannotUpdateLockedPropertyException::class],
    'the words planned for the rows, which are their price' => ['planned', ['r1' => ['words' => 20, 'part' => null]], CannotUpdateLockedPropertyException::class],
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
        ->call('start', $panel->get('seen'))->assertSet('step', 'brief')->assertSet('form.notes', 'Ý riêng <b>của tôi</b>')
        ->assertSet('form.further', ['thép hình'])->assertSet('problem.field', 'topic')->assertSee(__('entries.write_ai.bad_topic_missing')));
    awpOn(fn () => $panel->set('form.topic', 'Chọn thép')->call('start', $panel->get('seen'))
        ->assertSet('problem.field', 'links')->assertSet('more', true)->assertSee(__('entries.write_ai.bad_links_invalid'))->assertDontSeeHtml('<b>của tôi</b>'));
    awpOn(fn () => $panel->call('drop', 'links', 0)->set('form.notes', str_repeat('a', 4001))->call('start', $panel->get('seen'))
        ->assertSet('problem.field', 'notes')->assertSee(__('entries.write_ai.bad_too_long', ['given' => '4.001', 'limit' => '4.000'])));
    expect(awpRow())->toBeNull();
});

it('refuses a start without words left, says so, and leaves the brief as typed', function (): void {
    aiWordsPlan(50);
    app()->forgetScopedInstances();
    $panel = awpPanel($this->user);
    awpOn(fn () => $panel->set('form.topic', 'Chủ đề của tôi')->call('start', $panel->get('seen'))->assertSet('step', 'brief')->assertSet('form.topic', 'Chủ đề của tôi')->assertNotSet('notice', ''));
    expect(awpRow())->toBeNull();
});

it('waits for the outline with a cheap poll that draws nothing until something changed', function (): void {
    $panel = awpPanel($this->user);
    awpOn(fn () => $panel->call('start', $panel->get('seen'))->assertSeeHtml('data-aw-card="outlining"')->assertSeeHtml('wire:poll.2500ms.visible="poll"'));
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
    awpOn(fn () => $panel->call('addRow')->assertCount('order', 3)->call('write', $panel->get('seen'))
        ->assertSet('step', 'outline')->assertSet('problem.row', $panel->get('order')[2])->assertSee(__('entries.write_ai.bad_outline_heading_missing')));
    $new = $panel->get('order')[2];
    awpOn(fn () => $panel->set("rows.{$new}.heading", 'Bảo quản')->call('write', $panel->get('seen'))->assertSet('step', 'draft')->assertSeeHtml('data-aw-job="queued"'));

    expect(awpHeadings())->toBe(['Cách chọn', 'Vì sao thép tốt', 'Bảo quản'])
        ->and((int) DB::connection('pgsql_admin')->table('ai_usage_monthly')->sum('words_used'))->toBe($used);
});

it('takes no words or part of a row past the server', function (): void {
    $panel = awpOutlined($this->user);
    $key = $panel->get('order')[1];
    awpOn(fn () => $panel->set("rows.{$key}", 'x')->call('write', $panel->get('seen'))->assertSet('step', 'outline')->assertSet('problem.row', $key));
    expect(awpRow()->status)->toBe('outlined');

    // the words planned are the price: neither fewer nor more of them, nor another part, comes from the browser
    $stored = fn (): array => array_map(fn (array $row): array => [$row['words'], $row['part'] ?? null], json_decode((string) awpRow()->outline, true)['rows']);
    $before = $stored();
    awpOn(function () use ($panel, $key): void {
        foreach ($panel->get('order') as $row) {
            $panel->set("rows.{$row}.words", 20)->set("rows.{$row}.part", 'faq');
        }
        $panel->set("rows.{$key}.heading", 'Tiêu đề mới')->call('keepOutline')->assertSet('notice', '')
            ->assertSee(__('entries.write_ai.foot_outline', ['words' => '90', 'price' => '540', 'per' => '6', 'rows' => 3]))
            ->call('write', $panel->get('seen'))->assertSet('step', 'draft');
    });
    expect($stored())->toBe($before)->and(awpHeadings()[1])->toBe('Tiêu đề mới');
});

it('shows the text of a draft as text, and stops and goes on', function (): void {
    $panel = awpOutlined($this->user);
    awpOn(fn () => $panel->call('write', $panel->get('seen')));
    awpWork(1);
    awpOn(fn () => $panel->call('poll')->assertSee(__('entries.write_ai.job_running', ['done' => 1, 'all' => 3]))
        ->assertSee('<img src=x onerror=a()>')->assertDontSeeHtml('<img src=x')->assertDontSeeHtml('href="javascript')
        ->call('stop')->assertSeeHtml('data-aw-job="stopped"')
        ->call('goTo', 'outline')->assertSet('step', 'draft')          // a row is written: the outline stands
        ->call('goOn', $panel->get('seen'))->assertSeeHtml('data-aw-job="queued"'));
    awpWork();
    awpOn(fn () => $panel->call('poll')->assertSeeHtml('data-aw-job="done"')->assertSee(__('entries.write_ai.job_done', ['all' => 3])));
});

it('asks what to do with a draft from another time, and clears it only by starting the new one', function (): void {
    awpOutlined($this->user);
    $old = awpRow()->ulid;
    $panel = awpPanel($this->user)->assertSeeHtml('data-aw-card="waiting"')->assertDontSeeHtml('id="aw-topic"')->assertDontSeeHtml('data-aw-main="');
    awpOn(fn () => $panel->call('resumeDraft')->assertSet('step', 'outline')->assertSet('fresh', false)->assertCount('order', 3));

    $panel = awpPanel($this->user, ['title' => 'Bài khác']);
    // until the new one is there, the old draft is not this post's to take along
    awpOn(fn () => $panel->call('startOver')->assertSet('fresh', true)->assertSet('step', 'brief')->assertSet('form.topic', 'Bài khác')->assertSeeHtml('data-aw-card="waiting_brief"'));
    expect(awpRow())->status->toBe('outlined')->ulid->toBe($old);
    awpOn(fn () => $panel->call('start', $panel->get('seen'))->assertSet('fresh', false)->assertSeeHtml('data-aw-card="outlining"'));
    expect(awpRow())->status->toBe('outline_queued')->and(json_decode(awpRow()->brief, true)['topic'])->toBe('Bài khác');
});

it('keeps the brief typed here when a draft was begun in another tab meanwhile', function (): void {
    $here = awpPanel($this->user);
    awpOn(fn () => $here->set('form.topic', 'Chủ đề gõ ở đây')->call('shut'));
    awpOutlined($this->user);

    awpOn(fn () => $here->call('open')->assertSet('asks', true)->call('startOver')->assertSet('step', 'brief')->assertSet('form.topic', 'Chủ đề gõ ở đây'));

    // the brief of a draft that was open here is not taken for a new post
    awpOn(fn () => $here->call('resumeDraft')->assertSet('step', 'outline')->call('startOver')->assertSet('form.topic', 'Chọn thép làm nhà xưởng'));
});

it('drops no written draft by the keyboard shortcut of the brief, only by its button', function (): void {
    $panel = awpWritten($this->user);
    $run = awpRow()->run;
    awpOn(fn () => $panel->call('goTo', 'brief')->assertSeeHtml('data-aw-card="waiting_brief"')->call('runStep', $panel->get('seen'))->assertSet('step', 'brief'));
    expect(awpRow()->run)->toBe($run);

    awpOn(fn () => $panel->call('start', $panel->get('seen')));
    expect(awpRow()->status)->toBe('outline_queued');
});

it('starts over no draft that went on in another tab: it asks about that one, and says so', function (): void {
    awpOutlined($this->user);
    $here = awpPanel($this->user);
    awpOn(fn () => $here->call('startOver')->set('form.topic', 'Chủ đề ở đây'));
    $there = awpPanel($this->user);
    awpOn(fn () => $there->call('resumeDraft')->call('write', $there->get('seen')));
    awpWork();

    awpOn(fn () => $here->call('start', $here->get('seen'))->assertSet('step', 'brief')->assertSet('asks', true)->assertSet('notice', __('entries.write_ai.err_changed'))
        ->assertSeeHtml('data-aw-card="waiting"')->assertSet('form.topic', 'Chủ đề ở đây'));
    awpOn(fn () => $here->call('resumeDraft')->assertSet('step', 'draft')->assertSee(__('entries.write_ai.job_done', ['all' => 3])));
    expect(awpRow()->status)->toBe('done');
});

/** Two panels at one outline; its last heading was changed in the other one. */
function awpEditedElsewhere(User $user): Testable
{
    $here = awpOutlined($user);
    $there = awpPanel($user);
    awpOn(fn () => $there->call('resumeDraft'));
    awpOn(fn () => $there->set('rows.'.$there->get('order')[2].'.heading', 'Ở tab kia')->call('keepOutline')->assertSet('notice', ''));

    return $here;
}

it('writes no outline over one edited in another tab, and none the person has not looked at', function (string $road): void {
    $here = awpEditedElsewhere($this->user);
    $pressed = $here->get('seen');
    $mine = 'rows.'.$here->get('order')[2].'.heading';
    $edit = ['method' => 'keepOutline', 'params' => [], 'path' => ''];
    $press = ['method' => $road === 'main key' ? 'runStep' : 'write', 'params' => [$pressed], 'path' => ''];
    awpOn(fn () => $road === 'two requests'
        ? $here->update([$edit], [$mine => 'Ở tab này'])->update([$press])
        : $here->update([$edit, $press], [$mine => 'Ở tab này']));

    awpOn(fn () => $here->assertSet('step', 'outline')->assertSet('notice', __('entries.write_ai.err_changed'))->assertSee(__('entries.write_ai.err_changed'))
        ->assertSeeHtml('data-aw-row')->assertSet('rows.'.$here->get('order')[2].'.heading', 'Ở tab kia'));
    expect(awpHeadings()[2])->toBe('Ở tab kia')->and(awpRow()->status)->toBe('outlined');

    // looked at, it is written
    awpOn(fn () => $here->call('write', $here->get('seen'))->assertSet('step', 'draft'));
    expect(awpRow()->status)->toBe('queued');
})->with(['one request', 'two requests', 'main key']);

it('writes at once after the person\'s own edits, though each of them raised the run', function (string $road): void {
    $panel = awpOutlined($this->user);
    $pressed = $panel->get('seen');
    [$first, $second] = $panel->get('order');
    $edits = [['method' => 'keepOutline', 'params' => [], 'path' => ''], ['method' => 'moveRow', 'params' => [$second, -1], 'path' => '']];
    $press = ['method' => 'write', 'params' => [$pressed], 'path' => ''];
    awpOn(fn () => $road === 'two requests'
        ? $panel->update($edits, ["rows.{$first}.heading" => 'Của tôi'])->update([$press])
        : $panel->update([...$edits, $press], ["rows.{$first}.heading" => 'Của tôi']));

    awpOn(fn () => $panel->assertSet('step', 'draft')->assertSet('notice', '')->assertSeeHtml('data-aw-job="queued"'));
    expect(awpHeadings()[1])->toBe('Của tôi')->and(awpRow())->status->toBe('queued')->run->toBe($pressed['run'] + 3);
})->with(['one request', 'two requests']);

it('puts nothing into the post at a main key pressed at an outline that was written out meanwhile', function (): void {
    $panel = awpOutlined($this->user);
    $pressed = $panel->get('seen');
    awpOn(fn () => $panel->call('write', $pressed));
    awpWork();
    awpOn(fn () => $panel->call('poll')->assertSet('step', 'draft'));

    awpOn(fn () => $panel->call('runStep', $pressed)->assertNotDispatched('ai-writer-insert')->assertSet('inserted', [])->assertNotSet('notice', ''));
    // the main key of a finished draft opens its checks; there it puts the parts into the post
    awpOn(fn () => $panel->call('runStep', $panel->get('seen'))->assertNotDispatched('ai-writer-insert')->assertSet('step', 'check'));
    awpOn(fn () => $panel->call('runStep', $panel->get('seen'))->assertDispatched('ai-writer-insert'));
});

it('does nothing at a second press of the main key while the first one is being answered', function (): void {
    $panel = awpOutlined($this->user);
    $pressed = $panel->get('seen');
    awpOn(fn () => $panel->call('runStep', $pressed)->assertSet('step', 'draft'));
    $run = awpRow()->run;

    awpOn(fn () => $panel->call('runStep', $pressed)->assertSet('notice', '')->assertNotDispatched('ai-writer-insert'));
    expect(awpRow()->run)->toBe($run);
});

it('says another draft is being written, not that it ended, while the old one still is', function (): void {
    $panel = awpOutlined($this->user);
    awpOn(fn () => $panel->call('write', $panel->get('seen')));
    $seen = $panel->get('seen');
    awpOn(fn () => $panel->call('startOver'));
    // the step moved on since the panel read it: no longer waiting, not ended either
    DB::connection('pgsql_admin')->table('ai_post_drafts')->update(['status' => 'writing']);
    awpOn(fn () => $panel->set('form.topic', 'Bài khác')->call('start', $seen)
        ->assertSet('notice', __('entries.write_ai.err_one'))->assertSet('form.topic', 'Bài khác'));
    expect(awpRow())->status->toBe('writing')->run->toBe($seen['run']);
});

it('marks the sub-points that are too long, and no other', function (): void {
    $panel = awpOutlined($this->user);
    $key = $panel->get('order')[1];
    $html = awpOn(fn (): string => $panel->set("rows.{$key}.points", ['Vừa phải', str_repeat('a', 201)])->call('keepOutline')->html());
    preg_match_all('/<input[^>]*points\.(\d)[^>]*>/', $html, $boxes);
    $marked = array_map(fn (string $box): bool => str_contains($box, 'aria-invalid="true"'), array_combine($boxes[1], $boxes[0]));

    expect($boxes[0])->not->toBeEmpty()->and(array_filter($marked))->toBe([1 => true]);
});

it('starts nothing for a press that names no state, or another one', function (): void {
    $panel = awpOutlined($this->user);
    $seen = $panel->get('seen');
    foreach ([null, 'x', [], [...$seen, 'run' => $seen['run'] - 1], [...$seen, 'status' => 'done'], [...$seen, 'words_charged' => 0], [...$seen, 'ulid' => (string) Str::ulid()]] as $at) {
        awpOn(fn () => $panel->call('write', $at)->assertSet('step', 'outline')->assertNotSet('notice', ''));
        awpOn(fn () => $panel->call('runStep', $at)->call('goOn', $at)->assertSet('step', 'outline')->assertNotSet('notice', ''));
    }
    awpOn(fn () => $panel->call('goTo', 'brief')->call('start')->assertSet('step', 'brief')->assertSet('notice', __('entries.write_ai.err_changed')));
    expect(awpRow())->status->toBe('outlined')->run->toBe($seen['run']);

    DB::connection('pgsql_admin')->table('ai_post_drafts')->delete();
    $panel = awpWritten($this->user);
    awpOn(fn () => $panel->call('rewrite', 1)->assertSet('notice', __('entries.write_ai.err_changed'))->assertSeeHtml('data-aw-job="done"'));
    expect(awpRow()->status)->toBe('done');
});

/** The step queued is run, and «stop» is pressed on $panel while the AI answers. */
function awpStopUnderWay(Testable $panel): void
{
    // in the website's context, but with the job's own instances left in place: it goes on afterwards
    app()->instance(PostWriter::class, new AwpWriter(during: function () use ($panel): void {
        app(Tenancy::class)->enter(1, fn () => $panel->call('poll')->call('stop')->assertSet('seen.status', 'stopped'));
        app(TeamContext::class)->forget();
    }));
    awpWork(1);
    app()->instance(PostWriter::class, new AwpWriter);
}

it('shows an outline that came in after the stop instead of writing the post from it', function (): void {
    $panel = awpPanel($this->user);
    awpOn(fn () => $panel->call('start', $panel->get('seen')));
    awpStopUnderWay($panel);
    awpOn(fn () => $panel->assertSeeHtml('data-aw-card="stopped"')->assertSee(__('entries.write_ai.retry_price', ['price' => '120'])));
    $asked = Queue::pushed(WritePostStep::class)->count();
    expect([awpRow()->status, awpUsed()])->toBe(['outlined', 120]);

    awpOn(fn () => $panel->call('goOn', $panel->get('seen'))->assertSet('step', 'outline')->assertCount('order', 3)
        ->assertSet('notice', __('entries.write_ai.err_landed'))->assertSeeHtml('data-aw-main'));
    expect(awpRow()->status)->toBe('outlined')->and(Queue::pushed(WritePostStep::class)->count())->toBe($asked)->and(awpUsed())->toBe(120);
});

it('looks for a text that was under way at the stop, then rests, and never says it came from elsewhere', function (): void {
    $panel = awpOutlined($this->user);
    awpOn(fn () => $panel->call('write', $panel->get('seen')));
    awpWork(1);
    awpStopUnderWay($panel);
    expect(awpRow()->status)->toBe('stopped');
    // handed over before the panel looked again: nothing goes in, and the sentence is true
    awpOn(fn () => $panel->assertSeeHtml('wire:poll')->assertNotSet('seen.words_charged', awpRow()->words_charged)
        ->call('insert')->assertNotDispatched('ai-writer-insert')->assertSet('notice', __('entries.write_ai.err_landed'))
        ->assertSee(__('entries.write_ai.job_stopped', ['done' => 2, 'all' => 3]))->assertDontSeeHtml('wire:poll'));

    // the poll finds it by itself, without a word; one that finds nothing ends
    awpOn(fn () => $panel->call('goOn', $panel->get('seen')));
    awpStopUnderWay($panel);
    awpOn(fn () => $panel->call('poll')->assertSet('notice', '')->assertSee(__('entries.write_ai.job_stopped', ['done' => 3, 'all' => 3]))->assertDontSeeHtml('wire:poll'));
    awpOn(function () use ($panel): void {
        $panel->call('goOn', $panel->get('seen'))->call('stop')->assertSeeHtml('wire:poll');
        for ($i = 0; $i < 30; $i++) {
            $panel->call('poll');
        }
        $panel->assertSet('settling', 0)->call('$refresh')->assertDontSeeHtml('wire:poll');
    });
});

it('keeps the outline on screen when it is refused after a stop, and says why', function (): void {
    $panel = awpOutlined($this->user);
    awpOn(fn () => $panel->call('write', $panel->get('seen'))->call('stop')->call('goTo', 'outline')->assertSet('step', 'outline')->call('addRow'));
    $new = $panel->get('order')[3];
    awpOn(fn () => $panel->call('write', $panel->get('seen'))->assertSet('step', 'outline')->assertCount('order', 4)
        ->assertSet('problem.row', $new)->assertSee(__('entries.write_ai.bad_outline_heading_missing')));

    // back at the brief its row is not on the screen: the general sentence stands on top
    awpOn(fn () => $panel->set("rows.{$new}.heading", str_repeat('a', 2000))->call('goTo', 'brief')
        ->assertSet('step', 'brief')->assertSeeHtml('data-aw-notice')->assertSee(__('entries.write_ai.err_outline_refused')));
    expect(awpRow()->status)->toBe('stopped');
});

it('asks the category of an unsaved post again before every step that spends words', function (string $step, string $why): void {
    config(['tenancy.writes_by_plan' => true]);
    awpFeature('sections.news', true);
    $news = awpCategory('news');
    $panel = $step === 'write' ? awpOutlined($this->user, ['category' => $news['ulid']]) : awpWritten($this->user, ['category' => $news['ulid']]);
    if ($step === 'goOn') {
        DB::connection('pgsql_admin')->table('ai_post_drafts')->update(['status' => 'stopped', 'step' => 'finish', 'finish' => null]);
        awpOn(fn () => $panel->call('resumeDraft')->assertSet('seen.status', 'stopped'));
    }
    [$row, $asked] = [awpRow(), Queue::pushed(WritePostStep::class)->count()];
    $turn = function (bool $closed) use ($why, $news): void {
        match ($why) {
            'legal' => DB::connection('pgsql_admin')->table('content_sections')->where('taxonomy_id', $news['id'])->update(['key' => $closed ? LegalDocumentSection::KEY : 'news']),
            'plan' => awpFeature('sections.news', ! $closed),
            'reach' => $closed
                ? DB::connection('pgsql_admin')->table('member_category_scopes')->insert(['site_id' => 1, 'user_id' => $this->user->id, 'taxonomy_id' => awpCategory()['id']])
                : DB::connection('pgsql_admin')->table('member_category_scopes')->where('user_id', $this->user->id)->delete(),
        };
        cache()->flush();
        app()->forgetScopedInstances();
    };
    $press = fn (): Testable => $panel->call($step, ...($step === 'rewrite' ? [1] : []), ...[$panel->get('seen')]);

    $turn(true);
    awpOn(fn () => $press()->assertNotSet('notice', '')->assertNotSet('notice', __('entries.write_ai.err_changed')));
    expect(awpRow())->toEqual($row)->and(Queue::pushed(WritePostStep::class)->count())->toBe($asked);

    // filed where it may be again, the same press starts the step
    $turn(false);
    awpOn(fn () => $press()->assertSet('notice', ''));
    expect(awpRow()->status)->toBe('queued');
})->with(['write', 'goOn', 'rewrite'])->with(['legal', 'plan', 'reach']);

it('does not poll behind the card of a waiting draft or behind the brief', function (): void {
    awpOutlined($this->user);
    $there = awpPanel($this->user);
    awpOn(fn () => $there->call('resumeDraft')->call('write', $there->get('seen'))->assertSeeHtml('wire:poll'));

    $panel = awpPanel($this->user)->assertSeeHtml('data-aw-card="waiting"')->assertSet('seen.status', 'queued')->assertDontSeeHtml('wire:poll');
    awpOn(fn () => $panel->call('startOver')->assertSet('step', 'brief')->assertDontSeeHtml('wire:poll'));
    // the way forward is the step the draft is at
    expect($panel->viewData('reachable'))->toBe(['brief', 'draft']);
    awpOn(fn () => $panel->call('resumeDraft')->assertSet('step', 'draft')->assertSeeHtml('wire:poll'));
});

it('marks the row the writer is at, whichever it is', function (string $status, string $state): void {
    $panel = awpOutlined($this->user);
    awpOn(fn () => $panel->call('write', $panel->get('seen')));
    DB::connection('pgsql_admin')->table('ai_post_drafts')->update(['status' => $status, 'step' => 'row:1', 'error_code' => $status === 'failed' ? 'answer' : null]);
    awpOn(fn () => $panel->call('poll')->assertSeeHtmlInOrder(['data-aw-text="0" data-aw-state="waiting"', 'data-aw-text="1" data-aw-state="'.$state.'"', 'data-aw-text="2" data-aw-state="waiting"']));
})->with([['writing', 'writing'], ['failed', 'fault']]);

it('leaves every field of the outline at its place when a sub-point is emptied', function (): void {
    $panel = awpOutlined($this->user);
    $key = $panel->get('order')[1];
    awpOn(fn () => $panel->set("rows.{$key}.points.0", ' ')->call('keepOutline')->assertSet('notice', '')->assertSet("rows.{$key}.points", [' ', 'Giá'])
        ->assertSeeHtml('wire:model="rows.'.$key.'.points.1"'));
    expect(json_decode(awpRow()->outline, true)['rows'][1]['points'])->toBe(['Giá']);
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
        ->call('open')->assertSet('form.topic', 'Đang gõ dở')->assertSeeHtml('id="aw-topic"'));
    awpOn(fn () => $panel->call('runStep', $panel->get('seen'))->assertSet('step', 'outline'));      // ⌘/Ctrl + Enter
    awpWork();
    awpOn(fn () => $panel->call('poll'));
    $key = $panel->get('order')[1];
    // Escape leaves the field with no change event: what was typed goes with the closing
    awpOn(fn () => $panel->set("rows.{$key}.heading", 'Gõ rồi đóng')->call('shut'));
    expect(awpHeadings()[1])->toBe('Gõ rồi đóng');
    awpOn(fn () => $panel->call('open')->assertSet('asks', false)->assertSet('step', 'outline')->assertSet("rows.{$key}.heading", 'Gõ rồi đóng'));
});

it('says that a draft cleared elsewhere is gone, and goes back to the brief as typed', function (): void {
    $panel = awpOutlined($this->user);
    DB::connection('pgsql_admin')->table('ai_post_drafts')->delete();
    awpOn(fn () => $panel->call('write', $panel->get('seen'))->assertSet('step', 'brief')->assertSet('seen', null)->assertSet('notice', __('entries.write_ai.err_gone'))->assertSet('form.topic', 'Chọn thép làm nhà xưởng'));
});

/** A panel whose post is written out. */
function awpWritten(User $user, array $with = []): Testable
{
    $panel = awpOutlined($user, $with);
    awpOn(fn () => $panel->call('write', $panel->get('seen')));
    awpWork();
    awpOn(fn () => $panel->call('poll')->assertSeeHtml('data-aw-job="done"'));

    return $panel;
}

function awpUsed(): int
{
    return (int) DB::connection('pgsql_admin')->table('ai_usage_monthly')->sum('words_used');
}

/** The editor's answer to the last hand-over. @param  list<string>  $kept */
function awpAnswer(Testable $panel, mixed $done, array $kept = [], ?int $no = null, array $same = []): Testable
{
    return awpOn(fn () => $panel->dispatch('ai-writer-inserted', no: $no ?? $panel->get('handNo'), done: $done, kept: $kept, same: $same));
}

/** What a screen reader is told as it changes: the words of the panel's live lines that hold any now. @return list<string> */
function awpReadOut(Testable $panel): array
{
    preg_match_all('~<p[^>]*role="status"[^>]*>(.*?)</p>~su', $panel->html(), $m);

    return array_values(array_filter(array_map(fn (string $words): string => trim(html_entity_decode(strip_tags($words), ENT_QUOTES)), $m[1])));
}

it('hands over only what is ticked, by name and never a text, and says what went in only once the editor did it', function (): void {
    $panel = awpWritten($this->user, ['marks' => ['title' => 'm1', 'excerpt' => '', 'body' => 'm3']]);
    $said = __('entries.write_ai.inserted', ['parts' => mb_strtolower(__('entries.write_ai.part_title').', '.__('entries.write_ai.part_excerpt'))]);
    awpOn(fn () => $panel->assertSeeHtml('data-aw-part="title"')->set('pick', ['title', 'excerpt', 'evil', ['x']])->set('titleAt', '1')->call('insert')
        ->assertDispatched('ai-writer-insert', function (string $name, array $sent) use ($panel): bool {
            expect($sent)->toBe(['no' => 1, 'draft' => $panel->get('seen'), 'parts' => ['title' => ['mode' => 'replace', 'at' => 1], 'excerpt' => ['mode' => 'replace']], 'saw' => ['title' => 'm1', 'excerpt' => '']]);

            return true;
        })->assertSet('inserted', [])->assertSet('ask', '')->assertSeeHtml('data-aw-handed')->assertSee(__('entries.write_ai.insert_lost'))->assertDontSee($said));
    // no answer after a while is said aloud by the one live line that waits for it
    expect(substr_count($panel->html(), 'x-text="lost ?'))->toBe(1);
    // an answer to another hand-over, or about a part not asked for, says nothing
    awpAnswer($panel, ['title'], no: 9)->assertSet('inserted', []);
    awpAnswer($panel, ['title', 'body', 'excerpt', ['x']])->assertSet('inserted', ['title', 'excerpt'])->assertSet('handed', null)->assertSee($said)->assertDontSeeHtml('data-aw-handed');
    // the editor's own message says it aloud, not the panel as well
    expect(awpReadOut($panel))->toBe([]);
    awpAnswer($panel, ['body'])->assertSet('inserted', ['title', 'excerpt']);
    awpOn(fn () => $panel->dispatch('ai-writer-undone', part: 'title')->assertSet('inserted', ['excerpt']));

    // one part by its own button, whatever is ticked; a title that is not there is the first
    awpOn(fn () => $panel->set('titleAt', '99')->call('insert', 'title')
        ->assertDispatched('ai-writer-insert', fn (string $name, array $sent): bool => $sent['parts'] === ['title' => ['mode' => 'replace', 'at' => 0]]));
    awpOn(fn () => $panel->call('insert', 'body')
        ->assertDispatched('ai-writer-insert', fn (string $name, array $sent): bool => $sent['parts'] === ['body' => ['mode' => 'replace']]));
});

it('never says a part went in that the page held already', function (): void {
    $panel = awpWritten($this->user);
    awpOn(fn () => $panel->set('pick', ['title', 'body'])->call('insert'));
    awpAnswer($panel, ['title'], same: ['body'])->assertSet('inserted', ['title'])
        ->assertSet('notice', __('entries.write_ai.insert_same', ['parts' => mb_strtolower(__('entries.write_ai.part_body'))]));
    awpOn(fn () => $panel->set('pick', ['excerpt'])->call('insert'));
    awpAnswer($panel, [], same: ['excerpt'])->assertSet('inserted', ['title'])
        ->assertDontSee(__('entries.write_ai.inserted', ['parts' => mb_strtolower(__('entries.write_ai.part_excerpt'))]));
});

it('knows that the page holds all the draft holds, and only as long as that is so', function (): void {
    $panel = awpWritten($this->user);
    $all = ['title', 'excerpt', 'body'];
    awpOn(fn () => $panel->assertSet('inPage', false)->call('insert', '', true));
    awpAnswer($panel, [], same: $all)->assertSet('inPage', true)->assertSet('inserted', [])->assertSet('shown', true);
    // one of them taken back out
    awpOn(fn () => $panel->dispatch('ai-writer-undone', part: 'title')->assertSet('inPage', false));
    // one of them kept back, or not answered for
    foreach ([['title'], []] as $kept) {
        awpOn(fn () => $panel->call('insert'));
        awpAnswer($panel, [], $kept, same: ['excerpt', 'body'])->assertSet('inPage', false);
    }
    // the title alone: the page was not found to hold the other two
    awpOn(fn () => $panel->call('insert', 'title'));
    awpAnswer($panel, [], same: ['title'])->assertSet('inPage', false)->assertSet('inserted', []);
    // another run may hold other texts
    awpOn(fn () => $panel->call('insert'));
    awpAnswer($panel, [], same: $all)->assertSet('inPage', true);
    awpOn(fn () => $panel->call('rewrite', 0, $panel->get('seen'))->assertSet('inPage', false));
});

it('sends what the fields held when the question was put, not when it was answered', function (): void {
    $panel = awpWritten($this->user, ['filled' => ['title'], 'marks' => ['title' => 'm1', 'excerpt' => '', 'body' => '']]);
    awpOn(fn () => $panel->set('pick', ['title'])->call('insert')->assertSet('ask', 'conflict')->assertSet('askedAt', ['title' => 'm1', 'excerpt' => '', 'body' => ''])
        ->call('resolve', 'replace')->assertDispatched('ai-writer-insert', fn (string $name, array $sent): bool => $sent['saw'] === ['title' => 'm1'])
        ->assertSet('askedAt', []));

    // the editor drew the panel anew in between, with what was typed meanwhile
    awpOn(fn () => $panel->set('pick', ['title'])->call('insert')->assertSet('ask', 'conflict'));
    $late = $panel->instance();
    (function (): void {
        $this->marks = ['title' => 'm2', 'excerpt' => '', 'body' => ''];
    })->call($late);
    awpOn(fn () => $late->resolve('replace'));
    $sent = collect(store($late)->get('dispatched', []))->map(fn ($event): array => $event->serialize())->firstWhere('name', 'ai-writer-insert');
    expect($sent['params']['saw'])->toBe(['title' => 'm1']);

    expect(fn () => awpOn(fn () => $panel->set('askedAt', ['title' => 'x'])))->toThrow(CannotUpdateLockedPropertyException::class)
        ->and(fn () => awpOn(fn () => $panel->set('marks', ['title' => 'x'])))->toThrow(CannotMutateReactivePropException::class);
});

it('says what the editor kept or refused, and keeps the draft', function (): void {
    $panel = awpWritten($this->user);
    awpOn(fn () => $panel->call('insert', '', true));
    awpAnswer($panel, ['title'], ['excerpt'])->assertSet('inserted', ['title'])->assertSet('shown', true)
        ->assertSet('notice', __('entries.write_ai.insert_kept', ['parts' => mb_strtolower(__('entries.write_ai.part_excerpt'))])
            .' '.__('entries.write_ai.insert_failed', ['parts' => mb_strtolower(__('entries.write_ai.part_body'))]));
    awpOn(fn () => $panel->call('insert'));
    awpAnswer($panel, 'evil')->assertSet('inserted', ['title'])->assertNotSet('notice', '');
    expect(awpRow())->not->toBeNull();
});

it('hands over nothing when nothing is ticked, the name is no part, or the post is being written', function (): void {
    $panel = awpWritten($this->user);
    awpOn(fn () => $panel->set('pick', [])->call('insert')->assertNotDispatched('ai-writer-insert')->assertSet('notice', __('entries.write_ai.pick_none')));
    awpOn(fn () => $panel->call('insert', 'seo')->assertNotDispatched('ai-writer-insert'));
    awpOn(fn () => $panel->set('pick', ['title'])->call('rewrite', 2, $panel->get('seen'))->call('insert')->assertNotDispatched('ai-writer-insert')->assertDontSeeHtml('data-aw-main="'));
});

it('asks before a part of the post that holds text is touched, and does what is answered', function (string $answer, array $modes): void {
    $panel = awpWritten($this->user, ['filled' => ['title', 'body']]);
    awpOn(fn () => $panel->call('insert')->assertNotDispatched('ai-writer-insert')->assertSet('ask', 'conflict')
        ->assertSee(__('entries.write_ai.conflict_many', ['n' => 2])));
    awpOn(fn () => $panel->call('resolve', $answer)->assertSet('ask', '')->assertSet('asked', [])
        ->assertDispatched('ai-writer-insert', fn (string $name, array $sent): bool => array_map(fn (array $part): string => $part['mode'], $sent['parts']) === $modes));
    // the question is answered once
    awpOn(fn () => $panel->call('resolve', $answer)->assertNotDispatched('ai-writer-insert'));
})->with([
    'replace' => ['replace', ['title' => 'replace', 'excerpt' => 'replace', 'body' => 'replace']],
    'append' => ['append', ['excerpt' => 'replace', 'body' => 'append']],
    'skip' => ['skip', ['excerpt' => 'replace']],
]);

it('takes no other answer, and none about a draft that changed meanwhile', function (): void {
    $panel = awpWritten($this->user, ['filled' => ['title']]);
    awpOn(fn () => $panel->call('insert')->call('resolve', 'evil')->assertNotDispatched('ai-writer-insert')->assertSet('ask', ''));
    awpOn(fn () => $panel->set('ask', 'conflict')->assertSet('ask', '')->call('resolve', 'replace')->assertNotDispatched('ai-writer-insert'));

    awpOn(fn () => $panel->call('insert')->assertSet('ask', 'conflict'));
    $there = awpPanel($this->user);
    awpOn(fn () => $there->call('resumeDraft')->call('rewrite', 1, $there->get('seen')));
    awpWork();
    awpOn(fn () => $panel->call('resolve', 'replace')->assertNotDispatched('ai-writer-insert')->assertSet('notice', __('entries.write_ai.err_changed')));
});

it('writes one row anew: names its price, charges it once, and touches no other row', function (): void {
    $panel = awpWritten($this->user);
    [$before, $used] = [json_decode(awpRow()->sections, true), awpUsed()];
    app()->instance(PostWriter::class, new AwpWriter('Viết lại lần hai'));
    awpOn(fn () => $panel->assertSee(__('entries.write_ai.rewrite', ['price' => '180']))
        ->call('rewrite', 1, $panel->get('seen'))->assertSeeHtml('data-aw-job="queued"')->assertSee(__('entries.write_ai.job_again', ['n' => 2]))
        ->call('rewrite', 2, $panel->get('seen'))->call('rewrite', 1, $panel->get('seen')));
    awpWork();
    awpOn(fn () => $panel->call('poll')->assertSee('Viết lại lần hai'));
    $after = json_decode(awpRow()->sections, true);

    expect($after[1]['blocks'][0]['text'])->toBe('Viết lại lần hai')
        ->and([$after[0], $after[2]])->toEqual([$before[0], $before[2]])
        ->and(awpUsed() - $used)->toBe(4 * 6)
        ->and(awpRow()->status)->toBe('done');
    awpOn(fn () => $panel->call('rewrite', 9, $panel->get('seen'))->assertSet('notice', __('entries.write_ai.err_no_row')));
});

it('writes nothing anew without the words for it, or for a person who lost the right meanwhile', function (): void {
    $panel = awpWritten($this->user);
    $row = awpRow();
    aiWordsPlan(awpUsed() + 10);
    app()->forgetScopedInstances();
    awpOn(fn () => $panel->call('rewrite', 1, $panel->get('seen'))->assertNotSet('notice', '')->assertSeeHtml('data-aw-job="done"'));
    aiWordsPlan(10_000);
    truncateRbac();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    awpOn(fn () => $panel->call('rewrite', 1, $panel->get('seen'))->assertNotDispatched('ai-writer-insert'));
    awpOn(fn () => $panel->call('insert')->assertNotDispatched('ai-writer-insert'));

    expect(awpRow())->toEqual($row);
});

it('shows a panel of another person or another website no draft to act on', function (): void {
    awpWritten($this->user);
    $row = awpRow();
    $theirs = awpPanel(awpMember(role: 'second-awp'));
    awpOn(fn () => $theirs->call('rewrite', 0, $theirs->get('seen'))->call('insert')->call('discard')->assertNotDispatched('ai-writer-insert'));
    awpFeature('ai.write_post', true, 2);
    awpOn(fn () => grantRole($this->user, 'editor-awp-two', ['entries.view', 'entries.create', 'entries.edit.any']), 2);
    $there = awpPanel($this->user, site: 2);
    awpOn(fn () => $there->call('rewrite', 0, $there->get('seen'))->call('insert')->call('discard')->assertNotDispatched('ai-writer-insert'), 2);

    expect(awpRow())->toEqual($row);
});

it('acts on no draft that is not the signed-in person\'s or not the website\'s, though the panel still names it', function (): void {
    awpWritten($this->user);
    $row = awpRow();
    $other = awpMember(role: 'second-awp');
    awpFeature('ai.write_post', true, 2);
    awpOn(fn () => grantRole($this->user, 'editor-awp-two', ['entries.view', 'entries.create', 'entries.edit.any']), 2);
    foreach (['rewrite', 'goOn', 'insert', 'discard', 'stop'] as $method) {
        // the panel stayed open on this draft, and somebody else signed in, or the request is another website's
        foreach ([[$other, 1], [$this->user, 2]] as [$who, $site]) {
            $this->actingAs($this->user);
            $panel = awpPanel($this->user);
            awpOn(fn () => $panel->call('resumeDraft')->assertSet('seen.ulid', $row->ulid)->assertSet('step', 'draft'));
            $this->actingAs($who);
            awpOn(fn () => $panel->call($method, ...match ($method) {
                'rewrite' => [1, $panel->get('seen')], 'goOn' => [$panel->get('seen')], default => [],
            })->assertNotDispatched('ai-writer-insert')->assertSet('seen', null)->assertSet('notice', __('entries.write_ai.err_gone'))->assertDontSee('Mô tả ngắn'), $site);
            expect(awpRow())->toEqual($row);
        }
    }
});

it('clears the draft only as the person saw it, and closes', function (): void {
    $panel = awpWritten($this->user);
    $there = awpPanel($this->user);
    awpOn(fn () => $there->call('resumeDraft')->call('rewrite', 1, $there->get('seen')));
    awpWork();
    awpOn(fn () => $panel->call('discard')->assertSet('shown', true)->assertSet('notice', __('entries.write_ai.err_changed')));
    expect(awpRow())->not->toBeNull();

    awpOn(fn () => $panel->call('discard')->assertSet('shown', false)->assertSet('seen', null)->assertSet('step', 'brief'));
    expect(awpRow())->toBeNull();
});

it('closes after the parts were put in when that was the answer', function (): void {
    $panel = awpWritten($this->user, ['filled' => ['title']]);
    awpOn(fn () => $panel->call('insert', '', true)->assertSet('shown', true)->assertSet('ask', 'conflict'));
    awpOn(fn () => $panel->call('resolve', 'skip')->assertDispatched('ai-writer-insert')->assertSet('shown', true));
    awpAnswer($panel, ['excerpt', 'body'])->assertSet('shown', false);
    expect(awpRow())->not->toBeNull();
});

it('stays open after that answer while a part was in the page already, and says so', function (): void {
    $panel = awpWritten($this->user, ['filled' => ['title']]);
    awpOn(fn () => $panel->call('insert', '', true)->call('resolve', 'skip'));
    awpAnswer($panel, ['excerpt'], same: ['body'])->assertSet('shown', true)
        ->assertSee(__('entries.write_ai.insert_same', ['parts' => mb_strtolower(__('entries.write_ai.part_body'))]));
});

it('has a hint for every length, and a name for every part a kind offers', function (): void {
    $panel = awpPanel($this->user);
    awpOn(fn () => $panel->assertSee(__('entries.write_ai.length_guide_med'))->assertSee(__('entries.write_ai.extra_tbl'))
        ->call('choose', 'kind', 'product')->assertSee(__('entries.write_ai.length_product_med'))->assertSee(__('entries.write_ai.extra_product_tbl')));
    foreach (PostKind::cases() as $kind) {
        foreach (PostLength::cases() as $length) {
            expect(Lang::has('entries.write_ai.length_'.$kind->value.'_'.$length->value))->toBeTrue();
        }
    }
});
