<?php

use App\Modules\Admin\Jobs\EditTextStep;
use App\Modules\Admin\Livewire\Entries\AiTextUpgrade;
use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Models\AiPostDraft;
use App\Modules\Admin\Support\Ai\AiSeoRun;
use App\Modules\Admin\Support\Ai\AiTextJob;
use App\Modules\Admin\Support\Ai\AiTextOffer;
use App\Modules\Admin\Support\Ai\AiTextRuns;
use App\Modules\Admin\Support\Ai\AiTextSource;
use App\Modules\Admin\Support\Builder\PageTemplateLibrary;
use App\Modules\Admin\Support\Builder\TemplateMedia;
use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\EntryProseBody;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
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
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Workflow\Actions\InstantiateWorkflow;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Features\SupportReactiveProps\SupportReactiveProps;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The box «Nâng cấp bài viết / trang» in the post and page editor: its button, the prices it shows, the start of a
 * run on the text as the form holds it, and what is kept of it put into the form. The runs themselves have their
 * own tests (AiTextRunsTest); here the editor and the box stand together as in the browser: the box gets what the
 * editor hands it (aubBox, aubRedrawn), and the editor what the box was shown (aubSeen).
 */

/** Answers every passage asked for with «mới N», in the paragraph it was sent in if any; $during runs while a part is being written. */
final class AubEditor implements TextEditor
{
    /** @var list<string> */
    public array $asked = [];

    public ?Closure $during = null;

    public function edit(EditRequest $request, ?AiUsageMeter $meter = null): EditedText
    {
        $this->asked[] = $request->instruction->value;
        $meter?->add(1000, 500);
        if ($this->during !== null) {
            ($this->during)($request->instruction->value);
        }
        $place = $request->instruction->place();
        $kind = $request->instruction === EditInstruction::Headings ? PassageKind::Heading : PassageKind::Text;

        return new EditedText(array_values(array_map(
            fn (int $n): EditedPassage => $place === EditPlace::Instead
                ? new EditedPassage($n, $place, $request->asked()[$n]->kind, str_starts_with($request->asked()[$n]->text, '<p>') ? "<p>mới{$n}</p>" : "mới{$n}")
                : new EditedPassage($n, $place, $kind, "mới{$n}"),
            array_keys($request->asked()),
        )));
    }

    public function check(CheckRequest $request, ?AiUsageMeter $meter = null): TextVerdict
    {
        return new TextVerdict([], [], CallVerdict::General, 0);
    }
}

/** $n words, the first of them $first. */
function aubWords(string $first, int $n): string
{
    return $first.str_repeat(' chữ', $n - 1);
}

/** An opening of 30 words, a heading of 2, two paragraphs of 25 and 20. */
function aubText(): string
{
    return '<p>'.aubWords('mở', 30).'</p><h2>Mục một</h2><p>'.aubWords('hai', 25).'</p><p>'.aubWords('ba', 20).'</p>';
}

/** One request in website $site, nothing kept after it. */
function aubOn(Closure $do, int $site = 1): mixed
{
    try {
        return app(Tenancy::class)->enter($site, $do);
    } finally {
        app(TeamContext::class)->forget();
        app()->forgetScopedInstances();
    }
}

/** @param  list<string>  $can */
function aubMember(array $can = ['entries.view', 'entries.create', 'entries.edit.any'], int $site = 1): User
{
    $user = User::factory()->create();
    aubOn(fn () => grantRole($user, 'editor-aub-'.count($can), $can), $site);

    return $user;
}

function aubFeature(string $key, bool $value): void
{
    DB::connection('pgsql_admin')->table('site_features')->upsert(
        [['site_id' => 1, 'feature_key' => $key, 'value' => json_encode($value), 'created_at' => now(), 'updated_at' => now()]],
        ['site_id', 'feature_key'], ['value', 'updated_at'],
    );
    app()->forgetScopedInstances();
}

/**
 * A saved entry whose body is $texts, each a block of text or a block as given. Blocks of text alone open as one
 * written body; with another block among them the entry opens as a layout.
 *
 * @param  list<string|array<string, mixed>>|null  $texts
 */
function aubEntry(string $type = 'post', ?array $texts = null, int $site = 1): string
{
    return aubOn(function () use ($type, $texts): string {
        $entry = Entry::query()->create(['type' => $type, 'status' => 'draft', 'meta' => []]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Tiêu đề', 'slug' => 'aub-'.strtolower((string) Str::ulid()), 'status' => 'draft',
            'body' => ['blocks' => array_map(static fn (string|array $one): array => is_array($one) ? $one : ['type' => EntryProseBody::TYPE, 'props' => ['html' => $one]], $texts ?? [aubText()])]]);

        return $entry->ulid;
    }, $site);
}

/** File the post in a new category that the section $key is made of. */
function aubFile(string $post, string $key): void
{
    aubOn(function () use ($post, $key): void {
        $category = Taxonomy::query()->create(['ulid' => (string) Str::ulid(), 'vocabulary' => 'post_cat', 'position' => 0]);
        ContentSection::query()->create(['key' => $key, 'label' => $key, 'entry_type' => 'post', 'taxonomy_id' => $category->id, 'permission_prefix' => 'entries', 'sort_order' => 2]);
        Entry::query()->where('ulid', $post)->firstOrFail()->assignCategories([$category->id]);
    });
}

/** The category of a section whose posts take no text of AI. */
function aubLegal(): int
{
    return aubOn(function (): int {
        $category = Taxonomy::query()->create(['ulid' => (string) Str::ulid(), 'vocabulary' => 'post_cat', 'position' => 0]);
        ContentSection::query()->create(['key' => LegalDocumentSection::KEY, 'label' => 'Văn bản', 'entry_type' => 'post', 'taxonomy_id' => $category->id, 'permission_prefix' => 'entries', 'sort_order' => 2]);

        return $category->id;
    });
}

/** The editor as it opens. @param  array<string, mixed>  $with */
function aubEditor(User $user, array $with): Testable
{
    return aubOn(fn (): Testable => Livewire::actingAs($user)->test(Editor::class, $with));
}

/** The editor with the button pressed. */
function aubPressed(User $user, string $ulid): Testable
{
    $editor = aubEditor($user, ['ulid' => $ulid]);
    aubOn(fn () => $editor->call('openBodyAi')->assertHasNoErrors()->assertNotSet('upgrade', null));

    return $editor;
}

/** The box as the browser mounts it: with what the editor hands it now, opened. */
function aubBox(Testable $editor, User $user): Testable
{
    return aubOn(fn (): Testable => Livewire::actingAs($user)->test(AiTextUpgrade::class, [
        'ulid' => $editor->get('ulid'), 'locale' => 'vi', 'type' => $editor->get('type'), 'answer' => $editor->get('upgrade'),
    ])->call('open')->assertSet('shown', true));
}

/** The box after the editor answered: drawn with the new answer, told by $event. */
function aubRedrawn(Testable $editor, Testable $box, string $event = 'ai-upgrade-answered'): Testable
{
    $editor->assertDispatched($event);
    SupportReactiveProps::$pendingChildParams[$box->instance()->getId()] = ['ulid' => $editor->get('ulid'), 'answer' => $editor->get('upgrade')];

    return aubOn(fn (): Testable => $box->dispatch($event));
}

/** @param  list<string>  $jobs  started on the offer the editor shows, by a person who was shown $saw */
function aubStart(Testable $editor, array $jobs, mixed $saw = null): Testable
{
    return aubOn(fn (): Testable => $editor->call('startUpgrade', $jobs, $editor->get('upgrade')['offer']['mark'], $saw));
}

/** @return array{ulid: string, run: int, status: string, words_charged: int}|null the state of the run the box was shown */
function aubSeen(Testable $box): ?array
{
    return json_decode((string) json_encode($box->get('seen')), true);
}

/** Run the jobs queued and not run yet, $most parts of them. */
function aubWork(int $most = PHP_INT_MAX): void
{
    static $done = null;
    $done ??= new WeakMap;
    while ($most-- > 0 && ($next = Queue::pushed(EditTextStep::class)->first(fn (EditTextStep $job): bool => ! isset($done[$job]))) !== null) {
        $done[$next] = true;
        app()->forgetScopedInstances();
        app()->call([$next, 'handle']);
        app()->forgetScopedInstances();
    }
}

/**
 * A run of $jobs that has ended while the box was open.
 *
 * @param  list<string>  $jobs
 * @return array{Testable, Testable} the editor and its box
 */
function aubDone(User $user, string $ulid, array $jobs): array
{
    $editor = aubPressed($user, $ulid);
    $box = aubBox($editor, $user);
    aubStart($editor, $jobs);
    aubRedrawn($editor, $box);
    aubWork();
    aubOn(fn () => $box->call('poll')->assertDispatched('ai-upgrade-landed'));
    aubOn(fn () => $editor->dispatch('ai-upgrade-landed'));

    return [$editor, $box];
}

function aubPut(Testable $editor, Testable $box): Testable
{
    return aubOn(fn (): Testable => $editor->call('putUpgrade', aubSeen($box)));
}

/**
 * A run of «intro» and «polish» stopped while the first was being asked, by a worker that is not back yet.
 *
 * @return array{Testable, Testable} the editor and its box
 */
function aubStopped(User $user, string $ulid): array
{
    $editor = aubPressed($user, $ulid);
    $box = aubBox($editor, $user);
    aubStart($editor, ['intro', 'polish']);
    DB::connection('pgsql_admin')->table('ai_text_runs')->update(['status' => 'running', 'step_started_at' => now()]);
    aubRedrawn($editor, $box);
    aubOn(fn () => $box->call('stop')->assertSet('notice', ''));

    return [$editor, $box];
}

/** A layout of one block of text, none of whose words a run was about. */
function aubLayout(): string
{
    return (string) json_encode([['type' => EntryProseBody::TYPE, 'props' => ['html' => '<p>chữ khác hẳn</p>']]], JSON_UNESCAPED_UNICODE);
}

/** The button pressed again, and the box as it opens on that; the box stays mounted when it is given. */
function aubReopened(Testable $editor, User $user, ?Testable $box = null): Testable
{
    aubOn(fn () => $editor->call('openBodyAi'));

    return $box === null ? aubBox($editor, $user) : aubRedrawn($editor, $box, 'ai-upgrade-open');
}

function aubRow(): ?stdClass
{
    return DB::connection('pgsql_admin')->table('ai_text_runs')->orderBy('id')->first();
}

function aubUsed(): int
{
    return (int) DB::connection('pgsql_admin')->table('ai_usage_monthly')->sum('words_used');
}

/** The tag of the bar's button; null without one. */
function aubButton(Testable $editor): ?string
{
    return preg_match('~<button\b(?:[^<>"]|"[^"]*")*\sid="entry-ai-write"(?:[^<>"]|"[^"]*")*>~', $editor->html(), $found) === 1 ? $found[0] : null;
}

/** Whether the button is drawn hidden: its own class, not the one Alpine binds. */
function aubHidden(?string $button): bool
{
    // a plain `hidden` loses to the button's own inline-flex: only the important form hides it
    expect($button)->not->toBeNull()->not->toMatch('~(?<![\w:-])class="[^"]*(?<![\w-])hidden(?![\w!-])~');

    return preg_match('~(?<![\w:-])class="[^"]*(?<![\w-])hidden!~', (string) $button) === 1;
}

/** What the box asks for $chosen, added up from the offer as resources/js/admin-ai-upgrade.js does. */
function aubSum(array $offer, array $chosen): int
{
    return array_sum(array_map(static fn (string $key): int => $offer['jobs'][$key][$key === 'polish' && in_array('intro', $chosen, true) ? 'beside' : 'most'], $chosen));
}

/** @return list<string> the queries of opening $with in the editor */
function aubQueries(User $user, array $with): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    aubEditor($user, $with);
    DB::disableQueryLog();

    return array_column(DB::getQueryLog(), 'query');
}

/** A text the writer's panel wrote, put into the form by the panel's own event. */
function aubWritten(Testable $editor, User $user, string $post, string $text = 'Dòng của trợ lý'): void
{
    $ulid = (string) Str::ulid();
    aubOn(function () use ($user, $post, $ulid, $text): void {
        AiPostDraft::query()->where('user_id', $user->id)->delete();   // one per person and post
        $outline = (new PostOutline([new PostOutlineRow('Vì sao chọn', '', [], 30)]))->toStorage();
        (new AiPostDraft(['ulid' => $ulid, 'site_id' => 1, 'user_id' => $user->id, 'locale' => 'vi', 'entry_id' => Entry::query()->where('ulid', $post)->value('id')]))->put([
            'status' => 'done', 'run' => 1, 'step' => 'finish', 'step_started_at' => null, 'error_code' => null, 'words_charged' => 700,
            'brief' => (new PostBrief(kind: PostKind::Guide, audience: PostAudience::Retail, tone: PostTone::Professional, length: PostLength::Medium, topic: 'Chọn thép', language: 'vi'))->toStorage(),
            'outline_written' => ['outline' => $outline, 'to_read' => []], 'outline' => $outline,
            'sections' => [(new WrittenSection([new PostBlock(PostBlockKind::Paragraph, $text)], []))->toStorage()],
            'finish' => (new WrittenFinish(['Tựa một', 'Tựa hai', 'Tựa ba'], 'Mô tả'))->toStorage(),
        ]);
    });
    aubOn(fn () => $editor->call('openWriter')->assertSet('writer.on', true));
    aubOn(fn () => $editor->dispatch('ai-writer-insert', no: 1, draft: ['ulid' => $ulid, 'run' => 1, 'status' => 'done', 'words_charged' => 700],
        parts: ['body' => ['mode' => 'replace']], saw: $editor->viewData('aiWriter')['marks']));
}

function aubSchedule(string $ulid): void
{
    DB::connection('pgsql_admin')->table('entries')->where('ulid', $ulid)->update(['status' => 'scheduled', 'published_at' => now()->addDay()]);
}

/** A published post whose section has reviews, and a member whose changes of it are sent for one. @return array{User, string} */
function aubGoverned(): array
{
    $author = aubMember(['entries.view', 'entries.create', 'entries.edit.any', 'entries.submit']);
    $chief = aubMember(['entries.view', 'entries.create', 'entries.edit.any', 'entries.submit', 'entries.review', 'entries.approve', 'entries.publish']);
    $post = aubEntry();
    aubFile($post, 'posts');
    aubOn(function () use ($post, $chief): void {
        Entry::query()->where('ulid', $post)->firstOrFail()->primaryCategory()?->translations()->create(['locale' => 'vi', 'name' => 'Bài viết', 'slug' => 'bai-viet']);
        app(PublishEntry::class)->handle(Entry::query()->where('ulid', $post)->firstOrFail(), 'vi', $chief->fresh());
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
    });

    return [$author, $post];
}

/** Take the entry, whose run has ended, to where it takes no text of AI: $road is how. */
function aubShut(string $road, string $ulid, User $user): void
{
    match ($road) {
        'review' => aubOn(fn () => Livewire::actingAs($user)->test(Editor::class, ['ulid' => $ulid])->set('title', 'Bản sửa')->call('save')->call('submitChange')->assertHasNoErrors()),
        'schedule' => aubSchedule($ulid),
        'plan', 'invited' => (function () use ($road): void {
            aubFeature('ai.write_post', false);
            aubOn(fn () => app(UpgradeInvitation::class)->set($road === 'invited'));
        })(),
        'section' => (function () use ($ulid): void {
            aubFile($ulid, 'news');
            aubFeature('sections.news', false);
            config(['tenancy.writes_by_plan' => true]);
        })(),
    };
    app()->forgetScopedInstances();
}

/** That the box shows the texts of the run for reading: under $why, with none of the ways to change something. */
function aubReads(Testable $box, string $why): void
{
    $html = $box->html();
    expect($box->viewData('step'))->toBe('done')->and($html)->toContain('data-up-why', e($why), e(__('admin.close')), 'tabindex="0" role="region"');
    foreach ($box->viewData('view')['changes'] as $change) {
        expect($html)->toContain(e(trim($change['was'])), e(trim($change['now'])));
    }
    // one by one: a list under `not` passes as soon as one of it is missing
    foreach (['x-on:click="put()"', 'x-on:click="keep(', 'wire:click="again(', 'data-up-run', 'data-up-notice', e(__('entries.upgrade_ai.lock_title'))] as $way) {
        expect($html)->not->toContain($way);
    }
}

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    resetAiLedger();
    DB::connection('pgsql_admin')->table('ai_text_runs')->delete();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    cache()->flush();
    app()->setLocale('vi');
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key', 'bs-ai.write_post.enabled' => true, 'bs-ai.rewrite.enabled' => true]);
    aiWordsPlan(10_000);
    aubFeature('ai.write_post', true);
    Queue::fake();
    $this->ai = new AubEditor;
    app()->instance(TextEditor::class, $this->ai);
    $this->user = aubMember();
});

it('opens the box for a text that is there, and the writer for a post without one', function (): void {
    $full = aubEditor($this->user, ['ulid' => aubEntry()]);
    expect(aubButton($full))->toContain('wire:click="openBodyAi"')->not->toContain(' hidden')
        ->and($full->html())->toContain(e(__('entries.upgrade_ai.open')))->not->toContain('data-ai-upgrade');
    aubOn(fn () => $full->call('openBodyAi')->assertSeeHtml('data-ai-upgrade')->assertSet('writer.on', false)->assertNotDispatched('ai-upgrade-open'));
    // mounted already: the second press opens it
    aubOn(fn () => $full->call('openBodyAi')->assertDispatched('ai-upgrade-open'));

    $empty = aubEditor($this->user, ['ulid' => aubEntry(texts: [])]);
    aubOn(fn () => $empty->call('openBodyAi')->assertSet('upgrade', null)->assertSet('writer.on', true));
    // a text typed and not saved yet is a text
    $typed = aubEditor($this->user, ['ulid' => aubEntry(texts: [])]);
    aubOn(fn () => $typed->set('bodyHtml', aubText())->call('openBodyAi')->assertSet('writer.on', false)->assertSet('upgrade.offer.words', 77));
});

it('has no writer for a page: its button is there with a text and hidden without one', function (): void {
    $full = aubButton(aubEditor($this->user, ['ulid' => aubEntry('page')]));
    $empty = aubButton(aubEditor($this->user, ['ulid' => aubEntry('page', [])]));
    expect($full)->toContain('wire:click="openBodyAi"')->and(aubHidden($full))->toBeFalse()->and(aubHidden($empty))->toBeTrue()
        // the typing shows and hides it by the same class
        ->and(html_entity_decode((string) $empty, ENT_QUOTES))->toContain("x-bind:class=\"{ 'hidden!': ! (");
});

it('leaves nothing in the page and asks nothing more while AI edits no texts', function (): void {
    [$post, $page] = [aubEntry(), aubEntry('page')];
    // warm the member's rights and the website's settings first: whichever opens first reads them
    aubEditor($this->user, ['ulid' => $post]);
    aubEditor($this->user, ['ulid' => $page]);
    $on = aubQueries($this->user, ['ulid' => $post]);
    $pageOn = aubQueries($this->user, ['ulid' => $page]);
    config(['bs-ai.rewrite.enabled' => false]);
    $off = aubQueries($this->user, ['ulid' => $post]);
    $pageOff = aubQueries($this->user, ['ulid' => $page]);
    config(['bs-ai.write_post.enabled' => false]);

    // a post asks the writer's rule already; a page asks the website's status, its plan and the page's category,
    // of the entry the form has read, and nothing of a run
    expect(count($on))->toBe(count($off), implode("\n", array_diff($on, $off)))
        ->and($pageOff)->toBe(aubQueries($this->user, ['ulid' => $page]))
        ->and(count($pageOn) - count($pageOff))->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual(3, implode("\n", array_diff($pageOn, $pageOff)))
        ->and(implode("\n", [...$on, ...$pageOn]))->not->toContain('ai_text_runs');

    config(['bs-ai.write_post.enabled' => true]);
    $editor = aubEditor($this->user, ['ulid' => $page]);
    expect(aubButton($editor))->toBeNull()->and($editor->get('writer'))->toBeNull();
    aubOn(fn () => $editor->call('openBodyAi')->assertSet('upgrade', null));
    $editor = aubEditor($this->user, ['ulid' => $post]);
    expect(aubButton($editor))->toContain('wire:click="openWriter"');
    aubOn(fn () => $editor->call('startUpgrade', ['polish'], null, null)->call('putUpgrade', null)->assertSet('upgrade', null));
    expect(aubRow())->toBeNull();
});

it('shows the most a choice costs as the server prices it, and holds exactly that', function (array $chosen): void {
    $editor = aubPressed($this->user, aubEntry());
    $box = aubBox($editor, $this->user);
    $offer = $editor->get('upgrade')['offer'];
    $jobs = array_map(static fn (string $key): AiTextJob => new AiTextJob(EditInstruction::from($key), ['sections' => 130, 'outro' => 55][$key] ?? 0), $chosen);
    $price = aubOn(fn (): array => app(AiTextRuns::class)->price(AiTextSource::written($editor->get('bodyHtml')), $jobs, 'vi'));

    expect($offer)->toMatchArray(['words' => 77, 'sections' => 1, 'images' => 0, 'long' => 0])
        ->and($offer['jobs']['headings'])->toMatchArray(['most' => 0, 'why' => 'nothing'])
        ->and($price['why'])->toBe([])
        ->and(aubSum($offer, $chosen))->toBe($price['most'])->toBeGreaterThan(0)
        // left: the website's own number of words
        ->and($box->html())->toContain('data-up-view="pick"', 'left: 10000');
    aubStart($editor, $chosen)->assertSet('upgrade.code', '')->assertSet('upgrade.said', '');
    aubRedrawn($editor, $box);
    expect(array_sum(array_column($box->viewData('view')['jobs'], 'most')))->toBe($price['most'])
        ->and($box->viewData('step'))->toBe('run');
})->with([[['polish']], [['intro']], [['intro', 'polish']], [['rewrite']], [['sections', 'outro']], [['outro', 'intro', 'polish']], [['outro', 'rewrite']]]);

it('starts one run for a press made twice, and none over a run the person was not shown', function (): void {
    $post = aubEntry();
    $editor = aubPressed($this->user, $post);
    $tab = aubPressed($this->user, $post);
    $box = aubBox($editor, $this->user);
    aubStart($editor, ['polish']);
    aubStart($editor, ['polish'])->assertSet('upgrade.code', 'one');
    aubStart($tab, ['outro'])->assertSet('upgrade.code', 'one');
    Queue::assertPushed(EditTextStep::class, 1);
    // the run under way is on the screen: that it is there is not told as a fault
    expect(aubRedrawn($editor, $box)->viewData('said'))->toBe('')->and($box->viewData('step'))->toBe('run');

    aubWork();
    $row = aubRow();
    aubStart($tab, ['outro'])->assertSet('upgrade.code', 'changed')->assertSet('upgrade.said', __('entries.upgrade_ai.err_changed', ['noun' => 'bài']));
    expect(aubRow())->ulid->toBe($row->ulid)->run->toBe($row->run);
});

it('starts nothing the person did not choose at this price', function (mixed $jobs, ?string $mark, string $code): void {
    $editor = aubPressed($this->user, aubEntry());
    aubOn(fn () => $editor->call('startUpgrade', $jobs, $mark ?? $editor->get('upgrade')['offer']['mark'], null))->assertSet('upgrade.code', $code)
        ->assertSet('upgrade.said', __('entries.upgrade_ai.err_'.$code, ['noun' => 'bài']))->assertDispatched('ai-upgrade-answered');
    expect(aubRow())->toBeNull();
})->with([
    'another text than the one priced' => [['polish'], 'x', 'text'],
    'no job' => [[], null, 'nothing'],
    'a job nobody knows' => [['polish', 'evil'], null, 'nothing'],
    'a job the box does not offer' => [['rhythm'], null, 'nothing'],
    'a job the text has no use for' => [['headings'], null, 'nothing'],
    'both edits of the whole' => [['polish', 'rewrite'], null, 'nothing'],
    'no list' => ['polish-', null, 'nothing'],
]);

it('prices a text typed since again before it starts', function (): void {
    $editor = aubPressed($this->user, aubEntry());
    $mark = $editor->get('upgrade')['offer']['mark'];
    aubOn(fn () => $editor->set('bodyHtml', aubText().'<p>'.aubWords('thêm', 10).'</p>')->call('startUpgrade', ['polish'], $mark, null))
        ->assertSet('upgrade.code', 'text')->assertSet('upgrade.offer.words', 87);
    expect(aubRow())->toBeNull();
    aubStart($editor, ['polish'])->assertSet('upgrade.code', '');
});

it('says why a start is refused, and why the button is off', function (string $change, string $type, string $why): void {
    $ulid = aubEntry($type);
    $editor = aubPressed($this->user, $ulid);
    $box = aubBox($editor, $this->user);
    match ($change) {
        'plan' => aubFeature('ai.write_post', false),
        'schedule' => DB::connection('pgsql_admin')->table('entries')->where('ulid', $ulid)->update(['status' => 'scheduled', 'published_at' => now()->addDay()]),
        'legal' => aubFile($ulid, LegalDocumentSection::KEY),
        'section' => (function () use ($ulid): void {
            aubFile($ulid, 'news');
            aubFeature('sections.news', false);
            config(['tenancy.writes_by_plan' => true]);
        })(),
    };
    app()->forgetScopedInstances();
    $why = __($why, ['noun' => 'trang']);

    aubStart($editor, ['polish'])->assertSet('upgrade.said', $why);
    expect(aubRow())->toBeNull()->and(aubRedrawn($editor, $box)->html())->toContain(e($why));
    aubOn(fn () => $editor->call('openBodyAi'))->assertDispatched('bs-toast', text: $why)->assertNotDispatched('ai-upgrade-open');
    $fresh = aubEditor($this->user, ['ulid' => $ulid]);
    aubOn(fn () => $fresh->call('openBodyAi')->assertSet('upgrade', null)->assertDispatched('bs-toast', text: $why));
})->with([
    ['plan', 'post', 'entries.write_ai.err_plan'], ['plan', 'page', 'entries.upgrade_ai.err_plan'],
    ['schedule', 'post', 'entries.write_ai.err_scheduled_later'], ['schedule', 'page', 'entries.upgrade_ai.err_scheduled_later'],
    ['legal', 'post', 'entries.write_ai.err_legal'], ['section', 'post', 'entries.write_ai.err_section'],
]);

it('names how many words are missing', function (): void {
    aiWordsPlan(100);
    $editor = aubPressed($this->user, aubEntry());
    aubStart($editor, ['intro', 'polish'])->assertSet('upgrade.code', 'quota')
        ->assertSet('upgrade.said', __('entries.ai.err_quota_month', ['words' => AiSeoRun::number(77 * 6), 'left' => '100']));
    expect(aubRow())->toBeNull();
});

it('puts the kept texts into the form, keeps what was typed since, and charges nothing for it', function (): void {
    [$editor, $box] = aubDone($this->user, aubEntry(), ['intro', 'polish']);
    $used = aubUsed();
    $rows = collect($box->viewData('view')['changes']);
    // the opening, the heading and the two paragraphs, one new word each
    expect($rows->pluck('now')->all())->toBe(['mới1', 'mới2', 'mới3', 'mới4'])->and($used)->toBe(24)
        ->and($box->viewData('step'))->toBe('done')
        ->and($box->html())->toContain(e(__('entries.upgrade_ai.charged', ['n' => '24'])));

    aubOn(fn () => $box->call('keep', $rows[1]['key'], false));
    // the third passage typed over since
    $typed = str_replace(aubWords('hai', 25), 'chữ của tôi', $editor->get('bodyHtml'));
    aubOn(fn () => $editor->set('bodyHtml', $typed));
    aubPut($editor, $box)->assertDispatched('ai-upgrade-answered')->assertNotDispatched('ai-upgrade-put')->assertSet('upgrade.clash', [$rows[2]['key']]);
    $body = '<p>mới1</p><h2>Mục một</h2><p>chữ của tôi</p><p>mới4</p>';
    expect($editor->get('bodyHtml'))->toBe($body)
        ->and(aubRedrawn($editor, $box)->html())->toContain(e(__('entries.upgrade_ai.clash')), e(__('entries.upgrade_ai.charged', ['n' => '24'])));

    // read now, the next press closes it, and nothing goes in twice
    aubPut($editor, $box)->assertDispatched('ai-upgrade-put');
    aubPut($editor, $box);
    expect($editor->get('bodyHtml'))->toBe($body)->and(aubUsed())->toBe($used)
        ->and(aubRedrawn($editor, $box, 'ai-upgrade-put')->get('shown'))->toBeFalse();
    // nothing was saved by it
    expect(aubOn(fn () => json_encode(Entry::query()->where('ulid', $editor->get('ulid'))->firstOrFail()->translations()->firstOrFail()->body, JSON_UNESCAPED_UNICODE)))->not->toContain('mới1');

    aubOn(fn () => $editor->call('undoAiInsert', 'body'));
    expect($editor->get('bodyHtml'))->toBe($typed);
    // out of the form again, the run waits in the box
    aubOn(fn () => $editor->call('openBodyAi'));
    expect(aubBox($editor, $this->user)->viewData('step'))->toBe('done');
});

it('takes a text given back after it went in out of the form again', function (): void {
    [$editor, $box] = aubDone($this->user, aubEntry(), ['polish']);
    $before = $editor->get('bodyHtml');
    aubPut($editor, $box)->assertDispatched('ai-upgrade-put');
    expect($editor->get('bodyHtml'))->toBe('<p>mới1</p><h2>mới2</h2><p>mới3</p><p>mới4</p>');
    aubOn(fn () => $box->call('keep', '3', false));
    aubPut($editor, $box);
    expect($editor->get('bodyHtml'))->toBe('<p>mới1</p><h2>mới2</h2><p>mới3</p><p>'.aubWords('ba', 20).'</p>');
    // the rest too, one by one as the box gives them back
    foreach (['0', '1', '2'] as $change) {
        aubOn(fn () => $box->call('keep', $change, false)->assertSet('notice', ''));
    }
    aubPut($editor, $box);
    expect($editor->get('bodyHtml'))->toBe($before)->and($editor->get('writer')['undo'])->toBe([])->and(aubUsed())->toBe(24);
});

it('leads back to a text of the writer first, then to what stood before that', function (): void {
    $post = aubEntry(texts: ['<p>chữ của tôi</p>']);
    $editor = aubEditor($this->user, ['ulid' => $post]);
    aubWritten($editor, $this->user, $post);
    $written = $editor->get('bodyHtml');
    expect($written)->toContain('Dòng của trợ lý');
    aubOn(fn () => $editor->call('openBodyAi')->assertNotSet('upgrade', null));
    $box = aubBox($editor, $this->user);
    aubStart($editor, ['outro'])->assertSet('upgrade.code', '');
    aubRedrawn($editor, $box);
    aubWork();
    aubOn(fn () => $box->call('poll'));
    aubPut($editor, $box);
    expect($editor->get('bodyHtml'))->toStartWith($written)->toContain('mới');

    aubOn(fn () => $editor->call('undoAiInsert', 'body'));
    expect($editor->get('bodyHtml'))->toBe($written);
    aubOn(fn () => $editor->call('undoAiInsert', 'body'));
    expect($editor->get('bodyHtml'))->toBe('<p>chữ của tôi</p>');
});

it('edits a page in its blocks and leaves the others', function (): void {
    $page = aubEntry('page', ['<p>'.aubWords('một', 30).'</p>', ['type' => 'cta', 'props' => ['heading' => 'Gọi ngay']], '<p>'.aubWords('hai', 30).'</p>']);
    [$editor, $box] = aubDone($this->user, $page, ['polish']);
    $before = $editor->get('blocks');
    expect($editor->get('prose'))->toBeFalse()->and($box->html())->toContain(e(__('entries.upgrade_ai.title', ['noun' => 'trang'])));
    expect(array_column($box->viewData('view')['changes'], 'now'))->toBe(['mới1', 'mới2', 'mới3']);
    aubOn(fn () => $box->call('keep', '2', false));
    aubPut($editor, $box)->assertDispatched('ai-upgrade-put');
    $blocks = $editor->get('blocks');
    expect($blocks)->toHaveCount(3)->and($blocks[0]['props']['html'])->toBe('<p>mới1</p>')->and($blocks[1]['props']['heading'])->toBe('mới2')
        ->and($blocks[2])->toBe($before[2])->and(array_column($blocks, 'id'))->toBe(array_column($before, 'id'));
    aubOn(fn () => $editor->call('undoAiInsert', 'body'));
    expect($editor->get('blocks'))->toBe($before);
});

it('shows a run that ended while the box was closed, also after the page was loaded anew, until it is settled', function (): void {
    $post = aubEntry();
    $editor = aubPressed($this->user, $post);
    aubStart($editor, ['polish'])->assertSet('upgrade.code', '');
    // closed box: a run goes on
    aubWork();
    $editor = aubPressed($this->user, $post);
    $box = aubBox($editor, $this->user);
    expect($box->viewData('step'))->toBe('done')->and($box->viewData('startedAt'))->not->toBeNull()
        ->and($box->html())->toContain('mới3', e(aubWords('hai', 25)))->not->toContain('wire:poll');
    aubPut($editor, $box)->assertDispatched('ai-upgrade-put');
    // settled: the next press offers the jobs, of the text as it is now
    aubOn(fn () => $editor->call('openBodyAi')->assertSet('upgrade.settled', true));
    expect(aubBox($editor, $this->user)->viewData('step'))->toBe('pick');
    // and the next run may take its place
    $box = aubBox($editor, $this->user);
    aubStart($editor, ['outro'], aubSeen($box))->assertSet('upgrade.code', '');
});

it('polls only a run under way in an open box', function (): void {
    $editor = aubPressed($this->user, aubEntry());
    $box = aubBox($editor, $this->user);
    expect($box->html())->not->toContain('wire:poll');
    aubStart($editor, ['polish']);
    expect(aubRedrawn($editor, $box)->html())->toContain('wire:poll');
    // closed while the run goes on: nothing of it is drawn, also when the editor answers
    aubOn(fn () => $box->call('shut'));
    expect($box->viewData('step'))->toBe('shut')->and($box->html())->not->toContain('data-up-view="')->not->toContain('wire:poll');
    expect(aubRedrawn($editor, $box)->viewData('step'))->toBe('shut')->and($box->html())->not->toContain('wire:poll');
    aubWork();
    aubOn(fn () => $box->call('poll')->assertNotDispatched('ai-upgrade-landed'));
    expect(aubSeen($box)['status'])->toBe('queued');
});

it('goes back to the choice when a run leaves the queue, and costs nothing', function (): void {
    $editor = aubPressed($this->user, aubEntry());
    $box = aubBox($editor, $this->user);
    aubStart($editor, ['polish']);
    aubRedrawn($editor, $box);
    aubOn(fn () => $box->call('stop')->assertDispatched('bs-toast', text: __('entries.upgrade_ai.toast_unqueued')));
    aubWork();
    expect($box->viewData('step'))->toBe('pick')->and($box->html())->not->toContain('wire:poll')
        ->and($this->ai->asked)->toBe([])->and(aubUsed())->toBe(0);
    aubStart($editor, ['polish'], aubSeen($box))->assertSet('upgrade.code', '');
});

it('shows and charges the part under way at a stop, and puts in nothing for a box that has not shown it yet', function (): void {
    $editor = aubPressed($this->user, aubEntry());
    $box = aubBox($editor, $this->user);
    aubStart($editor, ['intro', 'polish']);
    aubRedrawn($editor, $box);
    // the job goes on after it: its own scope is not dropped, as aubOn would
    $this->ai->during = fn () => app(Tenancy::class)->enter(1, fn () => $box->call('stop'));
    aubWork();
    $this->ai->during = null;
    $early = aubSeen($box);
    expect($early)->toMatchArray(['status' => 'stopped', 'words_charged' => 0])->and($box->html())->toContain('wire:poll')
        ->and($this->ai->asked)->toBe(['intro'])->and(aubUsed())->toBe(6);
    $before = $editor->get('bodyHtml');
    aubOn(fn () => $editor->call('putUpgrade', $early)->assertSet('upgrade.code', 'changed')->assertDispatched('ai-upgrade-answered'));
    expect($editor->get('bodyHtml'))->toBe($before);

    aubOn(fn () => $box->call('poll')->assertDispatched('ai-upgrade-landed'));
    expect($box->html())->toContain(e(__('entries.upgrade_ai.charged', ['n' => '6'])), 'mới1', "again('polish')")->not->toContain("again('intro')");
    // the job that was stopped, for the price of what is left of it
    expect(collect($box->viewData('view')['jobs'])->firstWhere('key', 'polish'))->toMatchArray(['state' => 'left', 'rest' => 47 * 6, 'charged' => 0]);
    aubOn(fn () => $box->call('again', 'polish')->assertSet('notice', ''));
    aubWork();
    aubOn(fn () => $box->call('poll'));
    expect($box->viewData('view'))->toMatchArray(['status' => 'done', 'words_charged' => 24])->and(aubUsed())->toBe(24);
});

it('opens on the part that landed after «Xong», with its charge, and lets no start clear it unseen', function (): void {
    $editor = aubPressed($this->user, aubEntry());
    $box = aubBox($editor, $this->user);
    aubStart($editor, ['intro', 'polish'])->assertSet('upgrade.code', '');
    aubRedrawn($editor, $box);
    // the first part has landed, the second is stopped while it is being written, and the box closed with «Xong»
    $early = null;
    $this->ai->during = function (string $job) use ($editor, $box, &$early): void {
        if ($job === 'polish') {
            app(Tenancy::class)->enter(1, function () use ($editor, $box, &$early): void {
                $box->call('poll')->call('stop');
                $early = aubSeen($box);
                $editor->call('putUpgrade', $early)->assertDispatched('ai-upgrade-put');
            });
        }
    };
    aubWork();
    $this->ai->during = null;
    // the opening went in; the texts of the second part came later and are charged
    expect($early['status'])->toBe('stopped')->and(aubRow()->words_charged)->toBeGreaterThan($early['words_charged'])
        ->and($editor->get('upgrade')['passed'])->toEqual($early);

    $row = aubRow();
    $box = aubReopened($editor, $this->user);
    $keys = array_column($box->viewData('view')['changes'], 'key');
    expect($box->viewData('step'))->toBe('done')->and($editor->get('upgrade')['settled'])->toBeFalse()
        ->and($editor->get('upgrade')['there'])->toBe([$keys[0]])->and(count($keys))->toBeGreaterThan(1)
        ->and(substr_count($box->html(), 'data-up-there'))->toBe(1)
        ->and($box->html())->toContain(e(__('entries.upgrade_ai.charged', ['n' => (string) $row->words_charged])));
    // a tab that still shows the state before it is told so
    aubStart($editor, ['outro'], $early)->assertSet('upgrade.code', 'changed');
    expect(aubRow())->toEqual($row);

    // seen and closed: now the jobs are offered again
    aubPut($editor, $box)->assertDispatched('ai-upgrade-put');
    expect(aubReopened($editor, $this->user)->viewData('step'))->toBe('pick');
});

it('offers no jobs on the word of an editor that looked before the part landed', function (): void {
    [$editor] = aubDone($this->user, aubEntry(), ['polish']);
    $state = ['ulid' => aubRow()->ulid, 'run' => aubRow()->run, 'status' => 'stopped', 'words_charged' => 0];
    $answer = [...$editor->get('upgrade'), 'settled' => true, 'passed' => $state, 'state' => $state];
    $box = aubOn(fn (): Testable => Livewire::actingAs($this->user)->test(AiTextUpgrade::class, ['ulid' => $editor->get('ulid'), 'locale' => 'vi', 'type' => 'post', 'answer' => $answer])->call('open'));
    $box->assertDispatched('ai-upgrade-landed');
    expect($box->viewData('step'))->toBe('done')->and($box->html())->toContain('mới1');
});

it('says that the part under way still comes in and is charged for as long as it may, also in a box opened again', function (): void {
    [$editor, $box] = aubStopped($this->user, aubEntry());
    $coming = fn (Testable $box) => expect($box->viewData('step'))->toBe('done')
        ->and($box->html())->toContain('wire:poll.2500ms', e(__('entries.upgrade_ai.state_coming')), e(__('entries.upgrade_ai.stopped_coming')), e(__('entries.upgrade_ai.charged_coming', ['n' => '0'])))
        // of the job that had not begun it is true at once
        ->and(substr_count($box->html(), e(__('entries.upgrade_ai.state_stopped'))))->toBe(1);
    $box->assertDispatched('bs-toast', text: __('entries.upgrade_ai.toast_coming'));
    $coming($box);

    $slot = AiGateway::lockSeconds(AiTask::Rewrite);
    $this->travel($slot - 20)->seconds();
    aubOn(fn () => $box->call('poll'));
    $coming($box);
    $coming(aubReopened($editor, $this->user));
    // closed with «Xong» meanwhile: the same
    aubPut($editor, $box)->assertDispatched('ai-upgrade-put');
    $late = aubReopened($editor, $this->user);
    $coming($late);

    $this->travel(40)->seconds();
    aubOn(fn () => $late->call('poll'));
    expect($late->viewData('step'))->toBe('pick')->and($late->html())->not->toContain('wire:poll');
    // nothing was charged and nothing can be any more: a page loaded anew offers the jobs too
    $editor = aubPressed($this->user, $editor->get('ulid'));
    $open = aubBox($editor, $this->user);
    expect($open->viewData('step'))->toBe('pick')->and($open->html())->not->toContain('wire:poll', e(__('entries.upgrade_ai.stopped_coming')))
        ->and(aubUsed())->toBe(0);
    aubStart($editor, ['polish'], aubSeen($open))->assertSet('upgrade.code', '');
});

it('ends its poll and tells the stopped work as free once the part under way can no longer come in', function (): void {
    [, $box] = aubStopped($this->user, aubEntry());
    $this->travel(AiGateway::lockSeconds(AiTask::Rewrite) + 1)->seconds();
    aubOn(fn () => $box->call('poll'));
    expect($box->viewData('step'))->toBe('done')->and($box->html())->not->toContain('wire:poll', e(__('entries.upgrade_ai.state_coming')))
        ->toContain(e(__('entries.upgrade_ai.state_stopped')), e(__('entries.upgrade_ai.charged', ['n' => '0'])));
});

it('shows the texts again once they are out of the form', function (Closure $out): void {
    $post = aubEntry();
    // a text of the form alone: the saved one has no passage the run was about
    $editor = aubEditor($this->user, ['ulid' => $post]);
    $typed = '<p>'.aubWords('riêng', 30).'</p><p>'.aubWords('khác', 25).'</p>';
    aubOn(fn () => $editor->set('bodyHtml', $typed)->call('openBodyAi'));
    $box = aubBox($editor, $this->user);
    aubStart($editor, ['polish'])->assertSet('upgrade.code', '');
    aubRedrawn($editor, $box);
    aubWork();
    aubOn(fn () => $box->call('poll'));
    aubPut($editor, $box)->assertDispatched('ai-upgrade-put');
    expect(aubReopened($editor, $this->user)->viewData('step'))->toBe('pick');
    $row = aubRow();

    $out($editor, $this->user, $post);
    expect($editor->get('bodyHtml'))->not->toContain('mới1');
    $box = aubReopened($editor, $this->user);
    expect($box->viewData('step'))->toBe('done')->and($box->html())->toContain('mới1', e(__('entries.upgrade_ai.charged', ['n' => (string) $row->words_charged])));
})->with([
    'the way back' => [fn (Testable $editor) => aubOn(fn () => $editor->call('undoAiInsert', 'body'))],
    'the changes dropped' => [fn (Testable $editor) => aubOn(fn () => $editor->call('discardChanges'))],
    'the saved text loaded' => [fn (Testable $editor) => aubOn(fn () => $editor->call('resetChanges'))],
    'the copy of this device put back' => [fn (Testable $editor) => aubOn(fn () => $editor->call('restoreKept', ['bodyHtml' => aubText()]))],
    'a text of the writer in its place' => [fn (Testable $editor, User $user, string $post) => aubWritten($editor, $user, $post)],
    'the whole text deleted, another typed' => [fn (Testable $editor) => aubOn(fn () => $editor->call('clearProse')->set('bodyHtml', '<p>chữ khác</p>'))],
    'the builder\'s way back' => [fn (Testable $editor) => aubOn(fn () => $editor->call('restoreLayout', aubLayout(), $editor->get('layoutVersion'))->assertReturned(fn (mixed $version): bool => is_int($version)))],
    'its own text taken back in the writing area' => [fn (Testable $editor) => aubOn(fn () => $editor->set('bodyHtml', '<p>'.aubWords('riêng', 30).'</p><p>'.aubWords('khác', 25).'</p>'))],
]);

it('shows the texts of a page again once a pasted page code or a template stands in their place', function (Closure $out): void {
    $page = aubEntry('page', [aubText(), ['type' => 'cta', 'props' => ['heading' => 'Gọi ngay']]]);
    [$editor, $box] = aubDone($this->user, $page, ['polish']);
    aubPut($editor, $box)->assertDispatched('ai-upgrade-put');
    expect(aubReopened($editor, $this->user)->viewData('step'))->toBe('pick');

    $out($editor);
    expect((string) json_encode($editor->get('blocks'), JSON_UNESCAPED_UNICODE))->not->toContain('mới1');
    expect(aubReopened($editor, $this->user)->viewData('step'))->toBe('done');
})->with([
    'page code' => [fn (Testable $editor) => aubOn(fn () => $editor->call('applyPageCode', str_replace('mới1', 'chữ khác', (string) $editor->call('pageCode')->effects['returns'][0]['text']))->assertReturned(fn (array $done): bool => $done['ok']))],
    'a template' => [function (Testable $editor): void {
        $library = app(PageTemplateLibrary::class);
        $plain = array_find(array_column($library->templates(), 'key'), fn (string $key): bool => TemplateMedia::slotsIn($library->template($key)['blocks']) === []);
        aubOn(fn () => $editor->call('applyPageTemplate', $plain, 'replace', $editor->get('layoutVersion')));
        expect($editor->effects['returns'][0] ?? null)->toBe(['at' => 0]);
    }],
]);

it('offers the jobs, not the closed texts, to a person who went on typing in one of them', function (string $job): void {
    [$editor, $box] = aubDone($this->user, $post = aubEntry(), [$job]);
    $was = $editor->get('bodyHtml');
    aubPut($editor, $box)->assertDispatched('ai-upgrade-put');
    $new = trim((string) json_decode((string) aubRow()->results, true)[0]['now']);
    $word = strtok($new, " \n");
    expect($word)->toBeString()->not->toBe('')->and($editor->get('bodyHtml'))->not->toBe($was)->toContain($word);
    $typed = str_replace($word, $word.' nhé', $editor->get('bodyHtml'));
    aubOn(fn () => $editor->set('bodyHtml', $typed));
    expect($editor->get('bodyHtml'))->toContain($word.' nhé')->and(aubReopened($editor, $this->user)->viewData('step'))->toBe('pick');

    // the page loaded anew, that text saved: «Xong» puts it in no second time
    $next = aubEditor($this->user, ['ulid' => $post]);
    aubOn(fn () => $next->set('bodyHtml', $typed)->call('openBodyAi'));
    $box = aubBox($next, $this->user);
    aubPut($next, $box);
    expect($next->get('bodyHtml'))->toBe($typed)->and($next->get('upgrade')['clash'])->not->toBe([]);
})->with(['polish', 'outro']);

it('asks the editor again when the run went on before its answer was read', function (): void {
    [$editor, $box] = aubDone($this->user, aubEntry(), ['polish']);
    aubReopened($editor, $this->user, $box)->assertNotDispatched('ai-upgrade-landed');
    aubOn(fn () => $box->dispatch('ai-upgrade-answered')->assertNotDispatched('ai-upgrade-landed'));
    DB::connection('pgsql_admin')->table('ai_text_runs')->increment('words_charged');
    aubOn(fn () => $box->dispatch('ai-upgrade-answered')->assertDispatched('ai-upgrade-landed'));
});

it('runs nothing again while the part under way at the stop may still come in', function (): void {
    [, $box] = aubStopped($this->user, aubEntry());
    $row = aubRow();
    expect($box->html())->not->toContain('wire:click="again(');
    aubOn(fn () => $box->call('again', 'polish')->assertSet('notice', ''));
    expect(aubRow())->toEqual($row);

    $this->travel(AiGateway::lockSeconds(AiTask::Rewrite) + 1)->seconds();
    aubOn(fn () => $box->call('poll'));
    expect($box->html())->toContain("again('intro')", "again('polish')");
});

it('says of no text of another run that it is in the form', function (): void {
    [$editor, $box] = aubDone($this->user, $post = aubEntry(), ['polish']);
    aubPut($editor, $box);
    $box = aubReopened($editor, $this->user);
    $in = e(__('entries.upgrade_ai.in_form', ['noun' => 'bài']));
    expect($editor->get('upgrade')['there'])->toContain('0');
    // the same person, another tab: the next run, begun and ended there
    $other = aubPressed($this->user, $post);
    aubStart($other, ['intro'], aubSeen(aubBox($other, $this->user)))->assertSet('upgrade.code', '');
    aubWork();
    aubOn(fn () => $box->call('keep', '0', false)->assertDispatched('ai-upgrade-landed'));
    expect($box->viewData('view')['changes'][0]['job'])->toBe('intro')->and($box->html())->not->toContain($in);
});

it('says that a run ended while the box was closed only to somebody who had not seen its end, with its day when that is not today', function (): void {
    // yesterday's: a ulid made for a later moment than now leaves that moment on every ulid this process makes next
    $began = CarbonImmutable::now('Asia/Ho_Chi_Minh')->subDay()->setTime(23, 30);
    $this->travelTo($began);
    $post = aubEntry();
    [$editor, $box] = aubDone($this->user, $post, ['polish']);
    $told = fn (Testable $box, string $time): bool => str_contains($box->html(), e(__('entries.upgrade_ai.back', ['time' => $time, 'noun' => 'bài'])));
    // watched to its end, closed, opened again: in the same page, and in one loaded anew
    aubOn(fn () => $box->call('shut'));
    expect(aubReopened($editor, $this->user, $box)->viewData('startedAt'))->toBeNull()
        ->and(aubBox(aubPressed($this->user, $post), $this->user)->viewData('startedAt'))->toBeNull();

    // the next one ends behind the closed box, after midnight on the website's clock
    aubPut($editor, $box);
    $box = aubReopened($editor, $this->user);
    aubStart($editor, ['outro'], aubSeen($box))->assertSet('upgrade.code', '');
    aubWork();
    // a ulid is made from the real clock
    DB::connection('pgsql_admin')->table('ai_text_runs')->update(['ulid' => (string) Str::ulid($began)]);
    $this->travel(5)->minutes();
    $box = aubBox(aubPressed($this->user, $post), $this->user);
    expect($box->viewData('step'))->toBe('done')->and($told($box, '23:30'))->toBeTrue();
    session()->forget('ai-upgrade-shown');
    $this->travel(30)->minutes();
    $box = aubBox(aubPressed($this->user, $post), $this->user);
    expect($told($box, '23:30 '.$began->format('d/m/Y')))->toBeTrue();
});

it('leads back to the person\'s own text from a text of the writer over those of the box', function (): void {
    $post = aubEntry(texts: ['<p>chữ của tôi</p>']);
    $editor = aubEditor($this->user, ['ulid' => $post]);
    aubWritten($editor, $this->user, $post);
    $written = $editor->get('bodyHtml');
    aubOn(fn () => $editor->call('openBodyAi'));
    $box = aubBox($editor, $this->user);
    aubStart($editor, ['outro'])->assertSet('upgrade.code', '');
    aubRedrawn($editor, $box);
    aubWork();
    aubOn(fn () => $box->call('poll'));
    aubPut($editor, $box)->assertDispatched('ai-upgrade-put');
    aubWritten($editor, $this->user, $post, 'Bản thứ hai');
    expect($editor->get('bodyHtml'))->toContain('Bản thứ hai')->not->toContain('Dòng của trợ lý');

    aubOn(fn () => $editor->call('undoAiInsert', 'body'));
    expect($editor->get('bodyHtml'))->toBe($written);
    aubOn(fn () => $editor->call('undoAiInsert', 'body'));
    expect($editor->get('bodyHtml'))->toBe('<p>chữ của tôi</p>')->and($editor->get('writer')['undo'])->toBe([]);
});

it('keeps the ticked jobs over a refused start, and begins with the safe ones otherwise', function (): void {
    $editor = aubPressed($this->user, aubEntry());
    $box = aubBox($editor, $this->user);
    expect($box->html())->toContain('this.pick = bsUpgrade.safe(this.jobs)')->not->toContain('bsUpgrade.still(');
    aubOn(fn () => $editor->call('startUpgrade', ['polish'], 'x', null)->assertSet('upgrade.code', 'text'));
    expect(aubRedrawn($editor, $box)->html())->toContain('this.pick = bsUpgrade.still(this.jobs, this.pick)');
});

it('prints the most a job run again costs in its button, and holds «Xong» while a text is kept or given back', function (): void {
    $this->ai->during = fn (string $job) => $job === 'intro' ? throw new TextEditorException(TextEditorFailure::Unusable) : null;
    [, $box] = aubDone($this->user, aubEntry(), ['intro', 'polish']);
    $button = preg_match('~<button\b(?:[^<>"]|"[^"]*")*"again\(\'intro\'\)"(?:[^<>"]|"[^"]*")*>(.*?)</button>~s', $box->html(), $found) === 1 ? $found : ['', ''];
    expect($button[1])->toContain(__('entries.upgrade_ai.again', ['most' => '180']))->and($button[0])->not->toContain('title=')
        ->and($box->html())->toContain('x-bind:disabled="sending || keeping > 0"')->not->toContain('wire:click="keep(');
});

it('puts in no text that landed between the look at the run and the insert', function (): void {
    [$editor, $box] = aubDone($this->user, aubEntry(), ['polish']);
    $before = $editor->get('bodyHtml');
    $row = aubRow();
    $results = json_decode($row->results, true);
    $admin = DB::connection('pgsql_admin')->table('ai_text_runs');
    $admin->clone()->update(['results' => json_encode(array_slice($results, 0, 2)), 'words_charged' => 12]);
    aubOn(fn () => $box->dispatch('ai-upgrade-answered'));
    $done = false;
    DB::listen(function (QueryExecuted $query) use ($admin, $row, &$done): void {
        if (! $done && $query->connectionName !== 'pgsql_admin' && str_starts_with($query->sql, 'select') && str_contains($query->sql, '"ai_text_runs"')) {
            $done = true;
            $admin->clone()->update(['results' => $row->results, 'words_charged' => $row->words_charged]);
        }
    });
    aubPut($editor, $box)->assertSet('upgrade.code', 'changed')->assertNotDispatched('ai-upgrade-put');
    expect($done)->toBeTrue()->and($editor->get('bodyHtml'))->toBe($before);
});

it('runs a job that failed again, and says what is missing when the words ran out', function (): void {
    $this->ai->during = fn (string $job) => $job === 'intro' ? throw new TextEditorException(TextEditorFailure::Unusable) : null;
    [, $box] = aubDone($this->user, aubEntry(), ['intro', 'polish']);
    $this->ai->during = null;
    expect($box->html())->toContain(e(__('entries.upgrade_ai.failed')), "again('intro')")->not->toContain("again('polish')");

    aiWordsPlan(100);
    aubOn(fn () => $box->call('again', 'intro'))
        ->assertSet('notice', __('entries.upgrade_ai.job_intro').': '.__('entries.ai.err_quota_month', ['words' => '180', 'left' => (string) (100 - 18)]));
    aiWordsPlan(10_000);
    aubOn(fn () => $box->call('again', 'evil')->assertNotSet('notice', ''));
    aubOn(fn () => $box->call('again', 'intro')->assertSet('notice', ''));
    aubWork();
    expect(aubUsed())->toBe(24);
});

it('changes a run only at the number the person was shown', function (): void {
    $this->ai->during = fn (string $job) => $job === 'intro' ? throw new TextEditorException(TextEditorFailure::Unusable) : null;
    [$editor, $box] = aubDone($this->user, aubEntry(), ['intro', 'polish']);
    $other = aubBox($editor, $this->user);
    aubOn(fn () => $other->call('again', 'intro'));
    $run = aubRow()->run;
    aubOn(fn () => $box->call('again', 'intro')->assertSet('notice', __('entries.upgrade_ai.job_intro').': '.__('entries.upgrade_ai.err_changed')));
    expect(aubRow()->run)->toBe($run)->and($box->viewData('step'))->toBe('run');
});

it('gives nobody the run of another person or another website', function (): void {
    $post = aubEntry();
    [, $box] = aubDone($this->user, $post, ['polish']);
    $saw = aubSeen($box);
    $row = aubRow();
    $other = aubMember();
    $editor = aubPressed($other, $post);
    $theirs = aubBox($editor, $other);
    expect($theirs->get('seen'))->toBeNull()->and($theirs->viewData('step'))->toBe('pick')->and($theirs->html())->not->toContain('mới1');
    aubOn(fn () => $theirs->call('stop')->call('again', 'polish')->call('keep', '0', false));
    $before = $editor->get('bodyHtml');
    aubOn(fn () => $editor->call('putUpgrade', $saw)->assertSet('upgrade.code', 'changed'));
    aubStart($editor, ['polish'], $saw)->assertSet('upgrade.code', 'changed');
    expect($editor->get('bodyHtml'))->toBe($before)->and(aubRow())->toEqual($row);

    // an entry of another website is none here
    $away = aubEntry(site: 2);
    $box = aubOn(fn (): Testable => Livewire::actingAs($this->user)->test(AiTextUpgrade::class, ['ulid' => $away, 'locale' => 'vi', 'type' => 'post', 'answer' => $editor->get('upgrade')])->call('open'));
    expect($box->get('refusal'))->toBe('right')->and($box->viewData('step'))->toBe('locked');
});

it('refuses every action to somebody who may no longer edit the entry', function (): void {
    [$editor, $box] = aubDone($this->user, aubEntry(), ['polish']);
    $row = aubRow();
    $before = $editor->get('bodyHtml');
    $saw = aubSeen($box);
    DB::connection('pgsql_admin')->table('model_has_roles')->where('model_id', $this->user->id)->delete();
    app(TeamContext::class)->forget();
    $this->actingAs($this->user->fresh());
    $right = __('entries.write_ai.err_right');

    aubStart($editor, ['polish'], $saw)->assertSet('upgrade.said', $right);
    aubOn(fn () => $editor->call('putUpgrade', $saw)->assertDispatched('bs-toast', text: $right));
    expect($editor->get('bodyHtml'))->toBe($before);
    foreach ([['keep', '0', false], ['again', 'polish'], ['stop']] as $press) {
        aubOn(fn () => $box->call(...$press));
        expect(aubRow())->toEqual($row)->and($box->viewData('step'))->toBe('locked')->and($box->html())->not->toContain('mới1');
    }
    aubOn(fn () => $box->call('open')->assertSet('refusal', 'right')->assertSet('seen', null));
    // on a copy: a refused request leaves the editor in the test without a state to go on from
    aubOn(fn () => (clone $editor)->call('openBodyAi')->assertForbidden());
    aubOn(fn () => $editor->dispatch('ai-upgrade-landed')->assertForbidden());
});

it('has a sentence for every code in the four languages, naming a page a page', function (): void {
    aubOn(function (): void {
        foreach (['vi', 'en', 'ja', 'zh'] as $locale) {
            app()->setLocale($locale);
            foreach (['off', 'site', 'plan', 'right', 'legal', 'language', 'section', 'change_locked', 'scheduled_later', 'approved_later', 'text', 'quota_run', ...AiTextRuns::CODES] as $code) {
                foreach (['post', 'page'] as $type) {
                    expect(AiTextOffer::sentence($code, $type))->not->toBe('')->not->toContain('err_', ':noun', ':Noun', 'entries.');
                }
            }
            expect(AiTextOffer::sentence('right', 'page'))->not->toBe(AiTextOffer::sentence('right', 'post'));
        }
    });
});

it('opens the texts that were charged where the entry takes no more of them, for reading only', function (string $road, string $type, string $code): void {
    [$user, $post] = $road === 'review' ? aubGoverned() : [$this->user, aubEntry($type)];
    $this->ai->during = fn (string $job) => $job === 'intro' ? throw new TextEditorException(TextEditorFailure::Unusable) : null;
    aubDone($user, $post, ['intro', 'polish']);
    $this->ai->during = null;
    $row = aubRow();
    expect($row->words_charged)->toBe(18);
    aubShut($road, $post, $user);
    $why = __('entries.upgrade_ai.err_'.$code, ['noun' => $type === 'post' ? 'bài' : 'trang']);

    $editor = aubEditor($user, ['ulid' => $post]);
    $button = aubButton($editor);
    expect(aubHidden($button))->toBeFalse()->and($button)->toContain('wire:click="openBodyAi"', 'aria-describedby="entry-ai-why"')->not->toContain('aria-disabled="true"')
        ->and($editor->html())->toContain('id="entry-ai-why"');
    aubOn(fn () => $editor->call('openBodyAi')->assertNotDispatched('bs-toast')->assertNotSet('upgrade', null)->assertSet('writer.on', false));
    $box = aubBox($editor, $user);
    expect($box->viewData('view')['changes'])->toHaveCount(3)->and($box->html())->toContain(e(__('entries.upgrade_ai.charged', ['n' => '18'])));
    aubReads($box, $why);

    // each action called by hand
    $before = $editor->get('bodyHtml');
    $key = $box->viewData('view')['changes'][0]['key'];
    $saw = aubSeen($box);
    aubOn(fn () => $box->call('keep', $key, false));
    aubReads($box, $why);
    aubOn(fn () => $box->call('again', 'intro'));
    aubReads($box, $why);
    aubPut($editor, $box)->assertNotDispatched('ai-upgrade-put');
    aubStart($editor, ['polish'], $saw)->assertSet('upgrade.code', 'no');
    aubReads(aubRedrawn($editor, $box), $why);
    expect(aubRow())->toEqual($row)->and($editor->get('bodyHtml'))->toBe($before);
})->with([
    'sent for review' => ['review', 'post', 'change_locked'],
    'scheduled' => ['schedule', 'post', 'scheduled_later'], 'a page scheduled' => ['schedule', 'page', 'scheduled_later'],
    'a plan without it' => ['plan', 'post', 'plan'], 'a page of a plan without it' => ['plan', 'page', 'plan'], 'with the invitation to upgrade' => ['invited', 'post', 'plan'],
    'a section the plan closed' => ['section', 'post', 'section'],
]);

it('keeps the texts on the screen when the entry stops taking them while the box is open', function (string $press, string $why): void {
    [$editor, $box] = aubDone($this->user, $post = aubEntry(), ['polish']);
    $before = $editor->get('bodyHtml');
    $row = aubRow();
    aubSchedule($post);
    match ($press) {
        'keep' => aubOn(fn () => $box->call('keep', '0', false)),
        'again' => aubOn(fn () => $box->call('again', 'polish')),
        'put' => aubRedrawn(aubPut($editor, $box)->assertDispatched('bs-toast', text: __($why)), $box),
        'start' => aubRedrawn(aubStart($editor, ['polish'], aubSeen($box)), $box),
    };
    expect($box->viewData('view')['changes'])->toHaveCount(4);
    aubReads($box, __($why, ['noun' => 'bài']));
    expect(aubRow())->toEqual($row)->and($editor->get('bodyHtml'))->toBe($before);
})->with([
    ['keep', 'entries.upgrade_ai.err_scheduled_later'], ['again', 'entries.upgrade_ai.err_scheduled_later'],
    ['put', 'entries.write_ai.err_scheduled_later'], ['start', 'entries.write_ai.err_scheduled_later'],
]);

it('shows a run under way that the entry will take no more of, lets it be stopped, and shows what it wrote once it ends', function (bool $stop): void {
    $editor = aubPressed($this->user, $post = aubEntry());
    $box = aubBox($editor, $this->user);
    aubStart($editor, ['intro', 'polish'])->assertSet('upgrade.code', '');
    aubRedrawn($editor, $box);
    aubWork(1);
    aubSchedule($post);
    $box = aubReopened($editor, $this->user);
    expect($box->viewData('step'))->toBe('run')->and($box->html())->toContain('data-up-why', 'wire:click="stop"', 'wire:poll');
    expect($box->html())->not->toContain(e(__('entries.upgrade_ai.note_running')));

    if ($stop) {
        aubOn(fn () => $box->call('stop')->assertSet('notice', ''));
    }
    aubWork();
    if (! $stop) {
        aubOn(fn () => $box->call('poll')->assertDispatched('ai-upgrade-landed'));
    }
    expect(aubRow())->status->toBe($stop ? 'stopped' : 'failed')->words_charged->toBe(6)
        ->and($this->ai->asked)->toBe(['intro'])->and($box->viewData('view')['changes'])->toHaveCount(1)
        // the reason stands once: what ended the run is not told beside it
        ->and($box->viewData('rested'))->toBe('');
    aubReads($box, __('entries.upgrade_ai.err_scheduled_later', ['noun' => 'bài']));
})->with(['stopped' => [true], 'left to end' => [false]]);

it('says of a run under way that it goes on only where the stored entry still takes texts', function (string $case): void {
    [$goesOn, $lines] = $case === 'the form files it elsewhere' ? [true, ['note_running']] : [false, ['queued', 'note_queued']];
    $first = aubPressed($this->user, $post = aubEntry());
    $choosing = aubBox($first, $this->user);
    $editor = aubPressed($this->user, $post);
    aubStart($editor, ['intro', 'polish'])->assertSet('upgrade.code', '');
    if ($goesOn) {
        aubWork(1);
        $legal = aubLegal();
        aubOn(fn () => $editor->set('categoryId', $legal));
    } else {
        aubSchedule($post);
    }
    // the last case: a tab that was still at the choice, told of both by its start
    $box = $case === 'scheduled, in another tab' ? aubRedrawn(aubStart($first, ['polish'])->assertSet('upgrade.code', 'no'), $choosing) : aubReopened($editor, $this->user);
    $html = $box->html();
    expect($box->viewData('step'))->toBe('run')->and($box->viewData('reads'))->toBeTrue()->and($html)->toContain('data-up-why', 'wire:click="stop"');
    foreach ($lines as $line) {
        expect(str_contains($html, e(__("entries.upgrade_ai.{$line}"))))->toBe($goesOn, $line);
    }
    // and so it does: the job asks the stored entry
    aubWork();
    expect($this->ai->asked)->toBe($goesOn ? ['intro', 'polish'] : []);
})->with(['scheduled', 'scheduled, in another tab', 'the form files it elsewhere']);

it('turns to reading when a run ends in an open box because the entry takes no more', function (): void {
    $editor = aubPressed($this->user, $post = aubEntry());
    $box = aubBox($editor, $this->user);
    aubStart($editor, ['intro', 'polish'])->assertSet('upgrade.code', '');
    aubRedrawn($editor, $box);
    aubWork(1);
    aubSchedule($post);
    aubWork();
    aubOn(fn () => $box->call('poll')->assertDispatched('ai-upgrade-landed'));
    aubOn(fn () => $editor->dispatch('ai-upgrade-landed')->assertSet('upgrade.code', 'no'));
    // the browser hands the box the editor's answer with that request
    $box = aubOn(fn (): Testable => Livewire::actingAs($this->user)->test(AiTextUpgrade::class, ['ulid' => $post, 'locale' => 'vi', 'type' => 'post', 'answer' => $editor->get('upgrade')])->set('shown', true));
    expect($box->get('refusal'))->toBe('');
    aubReads($box, __('entries.write_ai.err_scheduled_later'));
});

it('shows a run closed with «Xong» again while the entry takes no texts, and offers the jobs once it does', function (): void {
    [$editor, $box] = aubDone($this->user, $post = aubEntry(), ['polish']);
    aubPut($editor, $box)->assertDispatched('ai-upgrade-put');
    expect(aubReopened($editor, $this->user)->viewData('step'))->toBe('pick');
    aubSchedule($post);
    aubReads(aubReopened($editor, $this->user), __('entries.upgrade_ai.err_scheduled_later', ['noun' => 'bài']));
    DB::connection('pgsql_admin')->table('entries')->where('ulid', $post)->update(['status' => 'draft', 'published_at' => null]);
    expect(aubReopened($editor, $this->user)->viewData('step'))->toBe('pick');
});

it('opens those texts also over an emptied body, and for nobody but the person whose run it is', function (): void {
    aubDone($this->user, $post = aubEntry(), ['polish']);
    aubShut('plan', $post, $this->user);
    $editor = aubEditor($this->user, ['ulid' => $post]);
    aubOn(fn () => $editor->call('clearProse')->call('openBodyAi')->assertNotSet('upgrade', null)->assertSet('writer.on', false)->assertNotDispatched('bs-toast'));

    $other = aubEditor(aubMember(), ['ulid' => $post]);
    expect(aubButton($other))->toBeNull();
    aubOn(fn () => $other->call('openBodyAi')->assertSet('upgrade', null)->assertDispatched('bs-toast', text: __('entries.write_ai.err_plan')));
});

it('reads as open where the form files the post under a category that takes no texts, and as off without texts to read', function (bool $has): void {
    $post = aubEntry();
    if ($has) {
        aubDone($this->user, $post, ['polish']);
    }
    $legal = aubLegal();
    $editor = aubEditor($this->user, ['ulid' => $post]);
    aubOn(fn () => $editor->set('categoryId', $legal));
    $button = aubButton($editor);
    expect(str_contains((string) $button, 'aria-disabled="true"'))->toBe(! $has);
    aubOn(fn () => $has ? $editor->call('openBodyAi')->assertNotSet('upgrade', null) : $editor->call('openBodyAi')->assertSet('upgrade', null)->assertDispatched('bs-toast'));
})->with(['with texts' => [true], 'without' => [false]]);

it('answers with the reason alone where a run has written nothing', function (): void {
    $editor = aubPressed($this->user, $post = aubEntry());
    aubStart($editor, ['polish'])->assertSet('upgrade.code', '');
    aubShut('plan', $post, $this->user);
    $fresh = aubEditor($this->user, ['ulid' => $post]);
    expect(aubButton($fresh))->toBeNull();
    aubOn(fn () => $fresh->call('openBodyAi')->assertSet('upgrade', null)->assertDispatched('bs-toast', text: __('entries.write_ai.err_plan')));
});
