<?php

use App\Modules\Admin\Jobs\WritePostStep;
use App\Modules\Admin\Livewire\Entries\AiPostWriter;
use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Models\AiPostDraft;
use App\Modules\Admin\Support\Ai\AiPostBody;
use App\Modules\Admin\Support\Ai\AiPostDrafts;
use App\Modules\Admin\Support\Ai\AiPostDraftStatus;
use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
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
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Workflow\Actions\InstantiateWorkflow;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportReactiveProps\SupportReactiveProps;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * «Trợ lý viết bài» in the post editor: who sees its button, when it is off and what that costs, a draft's texts
 * put into the form by the server, a field that changed meanwhile, the undo of each part, and the draft of a new
 * post at its first save. What is put in goes the whole way from the real panel's own press (eawPress) where the
 * two have to agree; the panel itself has its own tests (AiPostWriterTest).
 */

const EAW_BODY = '<h2>Vì sao &lt;b&gt;chọn&lt;/b&gt;</h2><p>Dòng một &lt;script&gt;a()&lt;/script&gt;</p>';

/** One request in website $site, nothing kept after it. */
function eawOn(Closure $do, int $site = 1): mixed
{
    try {
        return app(Tenancy::class)->enter($site, $do);
    } finally {
        app(TeamContext::class)->forget();
        app()->forgetScopedInstances();
    }
}

/** @param  list<string>  $can */
function eawMember(array $can = ['entries.view', 'entries.create', 'entries.edit.any'], string $role = 'editor-eaw', int $site = 1): User
{
    $user = User::factory()->create();
    eawOn(fn () => grantRole($user, $role, $can), $site);

    return $user;
}

function eawFeature(string $key, bool $value, int $site = 1): void
{
    DB::connection('pgsql_admin')->table('site_features')->upsert(
        [['site_id' => $site, 'feature_key' => $key, 'value' => json_encode($value), 'created_at' => now(), 'updated_at' => now()]],
        ['site_id', 'feature_key'], ['value', 'updated_at'],
    );
    app()->forgetScopedInstances();
}

/** A post category holding the section $key. */
function eawSection(string $key): int
{
    return eawOn(function () use ($key): int {
        $category = Taxonomy::query()->create(['ulid' => (string) Str::ulid(), 'vocabulary' => 'post_cat', 'position' => 0]);
        $category->translations()->create(['locale' => 'vi', 'name' => $key, 'slug' => Str::slug($key)]);
        ContentSection::query()->create(['key' => $key, 'label' => $key, 'entry_type' => 'post', 'taxonomy_id' => $category->id, 'permission_prefix' => 'entries', 'sort_order' => 2]);

        return $category->id;
    });
}

/** @param  list<array<string, mixed>>  $blocks */
function eawPost(array $blocks = [], array $text = [], int $site = 1): string
{
    return eawOn(function () use ($blocks, $text): string {
        $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => []]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Tiêu đề cũ', 'slug' => 'tieu-de-'.strtolower((string) Str::ulid()), 'status' => 'draft', 'body' => ['blocks' => $blocks], ...$text]);

        return $entry->ulid;
    }, $site);
}

/**
 * A draft written out, one row of one paragraph.
 *
 * @return array{ulid: string, run: int, status: string, words_charged: int} its state, as the panel hands it over
 */
function eawDraft(User $user, ?string $post = null, string $locale = 'vi', int $site = 1, AiPostDraftStatus $status = AiPostDraftStatus::Done): array
{
    $ulid = (string) Str::ulid();
    eawOn(function () use ($user, $post, $locale, $site, $status, $ulid): void {
        $outline = (new PostOutline([new PostOutlineRow('Vì sao <b>chọn</b>', '', [], 30)]))->toStorage();
        (new AiPostDraft(['ulid' => $ulid, 'site_id' => $site, 'user_id' => $user->id, 'locale' => $locale,
            'entry_id' => $post === null ? null : Entry::query()->where('ulid', $post)->value('id')]))->put([
                'status' => $status, 'run' => 3, 'step' => 'finish', 'step_started_at' => $status->isActive() ? now()->toImmutable() : null, 'error_code' => null, 'words_charged' => 700,
                'brief' => (new PostBrief(kind: PostKind::Guide, audience: PostAudience::Retail, tone: PostTone::Professional, length: PostLength::Medium, topic: 'Chọn thép', language: 'vi'))->toStorage(),
                'outline_written' => ['outline' => $outline, 'to_read' => []], 'outline' => $outline,
                'sections' => [(new WrittenSection([new PostBlock(PostBlockKind::Paragraph, 'Dòng một <script>a()</script>')], []))->toStorage()],
                'finish' => (new WrittenFinish(['Tựa một', 'Tựa <i>hai</i>', 'Tựa ba'], 'Mô tả của AI'))->toStorage(),
            ]);
    }, $site);

    return ['ulid' => $ulid, 'run' => 3, 'status' => $status->value, 'words_charged' => 700];
}

function eawRow(string $ulid): ?stdClass
{
    return DB::connection('pgsql_admin')->table('ai_post_drafts')->where('ulid', $ulid)->first();
}

/** The editor with the writer's panel open. @param  array<string, mixed>  $with */
function eawEditor(User $user, array $with): Testable
{
    return eawOn(fn (): Testable => Livewire::actingAs($user)->test(Editor::class, $with)->call('openWriter')->assertSet('writer.on', true));
}

/** A hand-over made by hand, decided on what the form holds now. @param  array<string, mixed>  $parts */
function eawInsert(Testable $editor, mixed $draft, array $parts, int $site = 1): Testable
{
    return eawSend($editor, ['no' => 7, 'draft' => $draft, 'parts' => $parts, 'saw' => $editor->viewData('aiWriter')['marks']], $site);
}

/** @param  array<string, mixed>  $sent */
function eawSend(Testable $editor, array $sent, int $site = 1): Testable
{
    return eawOn(fn (): Testable => $editor->dispatch('ai-writer-insert', ...$sent), $site)
        ->assertDispatched('ai-writer-inserted', fn (string $name, array $answer): bool => $answer['no'] === $sent['no']);
}

/** What the editor hands its panel now. @return array<string, mixed> */
function eawHanded(Testable $editor): array
{
    $card = $editor->viewData('aiWriter');

    return ['ulid' => $editor->get('ulid'), 'title' => $editor->get('title'), 'category' => $card['category'], 'filled' => $card['filled'], 'marks' => $card['marks'], 'page' => $card['page']];
}

/** The real panel of the editor, opened. */
function eawPanel(Testable $editor, User $user): Testable
{
    return eawOn(fn (): Testable => Livewire::actingAs($user)->test(AiPostWriter::class, [...eawHanded($editor), 'locale' => $editor->get('locale')])->call('open'));
}

/** The panel drawn anew with the editor, which hands it what the form holds now. */
function eawRedrawn(Testable $editor, Testable $panel): Testable
{
    SupportReactiveProps::$pendingChildParams[$panel->instance()->getId()] = eawHanded($editor);

    return eawOn(fn (): Testable => $panel->call('$refresh'))->assertSet('ulid', $editor->get('ulid'));
}

/** The first save of a new post by itself, its form naming no draft. */
function eawFirstSave(Testable $editor): int
{
    eawOn(fn () => $editor->assertSet('ulid', null)->assertSet('writerDraft', null)->call('autosave')->assertHasNoErrors()->assertNotSet('ulid', null));

    return eawEntryId($editor->get('ulid'));
}

/**
 * The real panel, mounted with what the editor hands it now, on the draft that waits there: what its press sends
 * for the parts $pick, as it comes back from the browser.
 *
 * @param  list<string>  $pick
 * @return array<string, mixed>
 */
function eawPanelSends(Testable $editor, User $user, array $pick, string $mode = 'replace'): array
{
    $panel = eawPanel($editor, $user);
    eawOn(fn () => $panel->call('resumeDraft')->assertSet('step', 'draft'));
    eawOn(fn () => $panel->set('pick', $pick)->set('titleAt', '1')->call('insert'));
    if ($panel->get('ask') === 'conflict') {
        eawOn(fn () => $panel->call('resolve', $mode));
    }
    $sent = collect($panel->effects['dispatches'] ?? [])->firstWhere('name', 'ai-writer-insert');
    expect($sent)->not->toBeNull();

    return json_decode((string) json_encode($sent['params']), true);
}

/** The parts $pick from the real panel's press into the editor. @param  list<string>  $pick */
function eawPress(Testable $editor, User $user, array $pick, string $mode = 'replace'): Testable
{
    return eawSend($editor, eawPanelSends($editor, $user, $pick, $mode));
}

/** @param  list<string>  $done @param  list<string>  $kept @param  list<string>  $same */
function eawAnswered(Testable $editor, array $done, array $kept = [], array $same = []): Testable
{
    return $editor->assertDispatched('ai-writer-inserted', fn (string $name, array $sent): bool => [$sent['done'], $sent['kept'], $sent['same']] === [$done, $kept, $same]);
}

/** The editor as it opens, the writer's panel not mounted. @param  array<string, mixed>  $with */
function eawOpened(User $user, array $with): Testable
{
    return eawOn(fn (): Testable => Livewire::actingAs($user)->test(Editor::class, $with));
}

/** The button is there and off, with $why beside it; a press says it and mounts no panel. */
function eawOff(Testable $editor, string $why): void
{
    $html = $editor->html();
    expect($html)->toContain('id="entry-ai-write"', 'aria-describedby="entry-ai-why"', 'id="entry-ai-why"')
        ->and($html)->toMatch('~<button[^>]*id="entry-ai-write"[^>]*aria-disabled="true"|<button[^>]*aria-disabled="true"[^>]*id="entry-ai-write"~')
        ->and($editor->viewData('aiWriter')['why'])->toBe($why);
    eawOn(fn () => $editor->call('openWriter')->assertSet('writer.on', false)->assertDontSeeHtml('data-ai-writer')
        ->assertDispatched('bs-toast', text: $why));
}

function eawEntryId(string $ulid): int
{
    return (int) DB::connection('pgsql_admin')->table('entries')->where('ulid', $ulid)->value('id');
}

/** A published post whose section has an approval, by a member who may only send. @return array{User, string} */
function eawGoverned(): array
{
    $author = eawMember(['entries.view', 'entries.create', 'entries.edit.any', 'entries.submit'], 'author-eaw');
    $chief = eawMember(['entries.view', 'entries.create', 'entries.edit.any', 'entries.submit', 'entries.review', 'entries.approve', 'entries.publish'], 'chief-eaw');
    $category = eawSection('posts');
    $post = eawPost();
    eawOn(function () use ($post, $category, $chief): void {
        $entry = Entry::query()->where('ulid', $post)->firstOrFail();
        $entry->assignCategories([$category]);
        app(PublishEntry::class)->handle($entry->fresh(), 'vi', $chief->fresh());
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
    });

    return [$author, $post];
}

/** The tags of «Bắt đầu bài» and of the empty post's card as drawn, null for one that is not there. @return array{start: string|null, card: string|null} */
function eawDoors(Testable $editor): array
{
    $html = $editor->html();
    $tag = fn (string $mark): ?string => preg_match('~<div\b(?:[^<>"]|"[^"]*")*\s'.$mark.'\b(?:[^<>"]|"[^"]*")*>~', $html, $found) === 1 ? $found[0] : null;

    return ['start' => $tag('data-write-start'), 'card' => $tag('data-write-card')];
}

/** Whether a door is drawn and seen. */
function eawSeen(?string $tag): bool
{
    return $tag !== null && preg_match('~\sclass="[^"]*(?<![\w-])hidden(?![\w-])[^"]*"~', $tag) !== 1;
}

/** Each «Viết mới» of the two doors. @return list<string> */
function eawWriteButtons(Testable $editor): array
{
    preg_match_all('~<button\b(?:[^<>"]|"[^"]*")*\sdata-write-new\b(?:[^<>"]|"[^"]*")*>~', $editor->html(), $found);

    return $found[0];
}

const EAW_ALL = ['title' => ['mode' => 'replace', 'at' => 1], 'excerpt' => ['mode' => 'replace'], 'body' => ['mode' => 'replace']];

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
    eawFeature('ai.write_post', true);
    $this->user = eawMember();
});

it('shows the button on a post the writer can help with, and on nothing else', function (): void {
    $post = eawPost();
    $shows = fn (array $with): bool => str_contains(eawOpened($this->user, $with)->html(), 'id="entry-ai-write"');
    eawSection('news');
    $page = eawOn(function (): string {
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => []]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Trang', 'slug' => 'trang', 'status' => 'draft', 'body' => ['blocks' => []]]);

        return $entry->ulid;
    });

    expect($shows(['ulid' => $post]))->toBeTrue()
        ->and($shows(['section' => 'news']))->toBeTrue()
        ->and($shows(['ulid' => $page]))->toBeFalse()
        ->and(eawOpened($this->user, ['ulid' => $post])->html())->not->toContain('entry-ai-why');
    // AI buttons outside the plan are hidden while the website shows no invitation to upgrade
    eawFeature('ai.write_post', false);
    eawOn(fn () => app(UpgradeInvitation::class)->set(false));
    expect($shows(['ulid' => $post]))->toBeFalse();
    eawFeature('ai.write_post', true);
    config(['bs-ai.write_post.enabled' => false]);
    expect($shows(['ulid' => $post]))->toBeFalse();
});

it('says that the plan has no writer only on an empty post of a website that shows the invitation, with the plans for who may buy', function (): void {
    [$empty, $full] = [eawPost(), eawPost([['type' => 'richtext_html', 'props' => ['html' => '<p>Chữ</p>']]])];
    eawFeature('ai.write_post', false);
    $html = fn (string $post, ?User $who = null): string => eawOn(fn (): string => Livewire::actingAs($who ?? $this->user)->test(Editor::class, ['ulid' => $post])->html());
    eawOn(fn () => app(UpgradeInvitation::class)->set(false));
    expect($html($empty))->not->toContain('id="entry-ai-plan"');
    eawOn(fn () => app(UpgradeInvitation::class)->set(true));

    // the button is off, and says why: with the plan note, or in its own line where the post holds text
    expect($html($empty))->toContain('id="entry-ai-plan"', 'aria-describedby="entry-ai-plan"')->not->toContain(e(__('entries.write_ai.plan_see')))->not->toContain('id="entry-ai-why"')
        ->and($html($full))->not->toContain('id="entry-ai-plan"');
    eawOff(eawOpened($this->user, ['ulid' => $full]), __('entries.write_ai.err_plan'));
    eawOn(fn () => Livewire::actingAs($this->user)->test(Editor::class, ['ulid' => $empty])->call('openWriter')->assertSet('writer.on', false)->assertDontSeeHtml('data-ai-writer'));
});

it('leads the plan note to the plans, to the support desk or nowhere, by what the member may do', function (): void {
    $post = eawPost();
    eawFeature('ai.write_post', false);
    eawOn(fn () => app(UpgradeInvitation::class)->set(true));
    config(['support.mailbox' => 'hotro@example.test']);
    $can = ['entries.view', 'entries.create', 'entries.edit.any'];
    $owner = eawMember([...$can, 'billing.manage', 'settings.manage'], 'owner-eaw');
    $payer = eawMember([...$can, 'billing.manage'], 'payer-eaw');
    $admin = eawMember([...$can, 'settings.manage'], 'admin-eaw');
    $note = function (User $who) use ($post): string {
        $html = eawOn(fn (): string => Livewire::actingAs($who)->test(Editor::class, ['ulid' => $post])->html());
        expect(preg_match('~<div id="entry-ai-plan".*?</div>~s', $html, $found))->toBe(1);

        return $found[0];
    };

    expect($note($owner))->toContain('/admin/settings/plan-usage#pu-plans"', e(__('entries.write_ai.plan_see')))->not->toContain('mailto:')
        // the plans' screen is closed to them: the support mailbox, and the button says so
        ->and($note($payer))->toContain('href="mailto:hotro@example.test"', e(__('admin.pu.contact')))
        ->not->toContain(e(__('entries.write_ai.plan_see')))->not->toContain('#pu-plans')
        // who may not take a plan: the note alone
        ->and($note($admin))->toContain(e(__('entries.write_ai.plan_note')))->not->toContain('<a ');

    // no way to reach the support desk: nothing leads there
    config(['support.mailbox' => '', 'mail.from.address' => '']);
    expect($note($owner))->not->toContain('<a ')->and($note($payer))->not->toContain('<a ');
});

it('is off with the reason where the form would refuse the text, and no draft may be started there', function (Closure $lock): void {
    [$user, $post, $why] = $lock($this->user);
    Queue::fake();   // the category counted anew by the setting-up is not this test's
    eawOff(eawOpened($user, ['ulid' => $post]), $why);

    $brief = new PostBrief(kind: PostKind::Guide, audience: PostAudience::Retail, tone: PostTone::Professional, length: PostLength::Medium, topic: 'Chọn thép làm nhà xưởng', language: 'vi');
    $started = eawOn(fn (): array => app(AiPostDrafts::class)->start($user, $brief, eawEntryId($post)));
    expect($started['ok'])->toBeFalse()->and($started['message'])->toBe($why)
        ->and(DB::connection('pgsql_admin')->table('ai_post_drafts')->count())->toBe(0)
        ->and((int) DB::connection('pgsql_admin')->table('ai_usage_monthly')->sum('words_used'))->toBe(0);
    Queue::assertNothingPushed();
})->with([
    'a change waiting for review' => [function (User $user): array {
        [$author, $post] = eawGoverned();
        eawOn(fn () => Livewire::actingAs($author)->test(Editor::class, ['ulid' => $post])->set('title', 'Bản sửa')->call('save')->call('submitChange')->assertHasNoErrors());

        return [$author, $post, __('entries.write_ai.err_change_locked')];
    }],
    'a schedule' => [function (User $user): array {
        $post = eawPost();
        DB::connection('pgsql_admin')->table('entries')->where('ulid', $post)->update(['status' => 'scheduled', 'published_at' => now()->addDay()]);

        return [$user, $post, __('entries.write_ai.err_scheduled_later')];
    }],
    'the documents section' => [function (User $user): array {
        $post = eawPost();
        $category = eawSection(LegalDocumentSection::KEY);
        eawOn(fn () => Entry::query()->where('ulid', $post)->firstOrFail()->assignCategories([$category]));

        return [$user, $post, __('entries.write_ai.err_legal')];
    }],
    'a section the plan lets be read only' => [function (User $user): array {
        $post = eawPost();
        $category = eawSection('news');
        eawOn(fn () => Entry::query()->where('ulid', $post)->firstOrFail()->assignCategories([$category]));
        eawFeature('sections.news', false);
        config(['tenancy.writes_by_plan' => true]);

        return [$user, $post, __('entries.write_ai.err_section')];
    }],
]);

it('helps with a post whose change is open, until that change is sent for review', function (): void {
    [$author, $post] = eawGoverned();
    eawOn(fn () => Livewire::actingAs($author)->test(Editor::class, ['ulid' => $post])->set('title', 'Bản sửa')->call('save')->assertHasNoErrors());
    $draft = eawDraft($author, $post);
    expect(eawOpened($author, ['ulid' => $post])->viewData('aiWriter')['why'])->toBeNull();
    $editor = eawInsert(eawEditor($author, ['ulid' => $post]), $draft, EAW_ALL);
    eawAnswered($editor, ['title', 'excerpt', 'body']);
    // sent for review in this very page, it takes no more
    eawOn(fn () => $editor->call('save')->call('submitChange')->assertHasNoErrors());
    expect($editor->viewData('aiWriter')['why'])->toBe(__('entries.write_ai.err_change_locked'));
    eawAnswered(eawInsert($editor, $draft, EAW_ALL), []);
});

it('gives the section as the reason once the plan closes it under a post that takes no text already', function (): void {
    [$author, $post] = eawGoverned();
    config(['tenancy.writes_by_plan' => true]);
    eawFeature('sections.news', true);
    eawOn(fn () => Livewire::actingAs($author)->test(Editor::class, ['ulid' => $post])->set('title', 'Bản sửa')->call('save')->call('submitChange')->assertHasNoErrors());
    $editor = eawOpened($author, ['ulid' => $post]);
    expect($editor->viewData('aiWriter')['why'])->toBe(__('entries.write_ai.err_change_locked'));
    // the bar offers no save before and after, and the post's status stays: the section alone is another
    eawFeature('sections.news', false);
    cache()->flush();
    eawOn(fn () => $editor->call('takeNewer'));
    expect($editor->get('sectionShut'))->not->toBeNull();

    expect($editor->viewData('aiWriter')['why'])->toBe(__('entries.write_ai.err_section'));
});

it('is off while the form files the post where it takes no text, and refuses an insert decided before', function (bool $saved): void {
    eawSection('news');
    $legal = eawSection(LegalDocumentSection::KEY);
    $post = $saved ? eawPost() : null;
    $draft = eawDraft($this->user, $post);
    $editor = eawEditor($this->user, $saved ? ['ulid' => $post] : ['section' => 'news']);
    $sent = eawPanelSends($editor, $this->user, ['excerpt']);
    eawOn(fn () => $editor->set('categoryId', $legal));
    expect($editor->viewData('aiWriter'))->toMatchArray(['why' => __('entries.write_ai.err_legal'), 'category' => eawOn(fn () => Taxonomy::query()->whereKey($legal)->value('ulid'))]);

    eawAnswered(eawSend($editor, $sent), [])->assertSet('excerpt', '')->assertDispatched('bs-toast', text: __('entries.write_ai.err_legal'));
    expect(eawRow($draft['ulid']))->not->toBeNull();
})->with(['a saved post' => [true], 'a post not saved yet' => [false]]);

it('mounts the panel at the first press only, and asks nothing of it before', function (): void {
    $post = eawPost();
    eawOn(function () use ($post): void {
        DB::enableQueryLog();
        $c = Livewire::actingAs($this->user)->test(Editor::class, ['ulid' => $post])->assertDontSeeHtml('data-ai-writer');
        $drafts = array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains($q['query'], 'ai_post_drafts'));
        DB::disableQueryLog();
        expect($drafts)->toBe([]);
        $c->call('openWriter')->assertSeeHtml('data-ai-writer')->assertNotDispatched('ai-writer-open');
        $c->call('openWriter')->assertDispatched('ai-writer-open');
    });
});

it('asks who may use the writer once per opening of the editor', function (): void {
    $post = eawPost();
    $open = fn (): int => eawOn(fn (): int => countQueries(fn () => Livewire::actingAs($this->user)->test(Editor::class, ['ulid' => $post])));
    $open();
    $with = $open();
    config(['bs-ai.write_post.enabled' => false]);
    $without = $open();
    config(['bs-ai.write_post.enabled' => true]);
    // the website's status and plan, the post, its section and its change
    expect($with - $without)->toBeLessThanOrEqual(8);

    [$c, $off] = [eawOn(fn () => Livewire::actingAs($this->user)->test(Editor::class, ['ulid' => $post])), null];
    $again = eawOn(fn (): int => countQueries(fn () => $c->call('$refresh')));
    config(['bs-ai.write_post.enabled' => false]);
    $off = eawOn(fn () => Livewire::actingAs($this->user)->test(Editor::class, ['ulid' => $post]));
    expect($again)->toBe(eawOn(fn (): int => countQueries(fn () => $off->call('$refresh'))));
});

it('puts the stored texts into the form, escaped, and stores nothing', function (): void {
    $post = eawPost([], ['slug' => 'tieu-de-cu']);
    $draft = eawDraft($this->user, $post);
    $c = eawInsert(eawEditor($this->user, ['ulid' => $post]), $draft, [
        'title' => ['mode' => 'replace', 'at' => 1, 'value' => 'Chữ gửi từ trình duyệt'], 'excerpt' => ['mode' => 'replace', 'value' => 'x'], 'body' => ['mode' => 'replace', 'value' => '<script>a()</script>'], 'slug' => ['mode' => 'replace'],
    ]);
    // the title and the excerpt hold what they held at the last draw, so they are replaced
    eawAnswered($c, ['title', 'excerpt', 'body'])->assertSet('title', 'Tựa <i>hai</i>')->assertSet('excerpt', 'Mô tả của AI')->assertSet('bodyHtml', EAW_BODY)
        ->assertSet('slug', 'tieu-de-cu')
        ->assertDispatched('admin-editor-set-html', target: 'bodyHtml', html: EAW_BODY)
        ->assertDispatched('bs-toast', text: __('entries.write_ai.toast_in', ['parts' => 'tiêu đề, mô tả ngắn, nội dung chi tiết']))
        ->assertSeeHtml('data-ai-undo="title"')->assertSeeHtml('data-ai-undo="excerpt"')->assertSeeHtml('data-ai-undo="body"');

    $stored = DB::connection('pgsql_admin')->table('entry_translations')->where('slug', 'tieu-de-cu')->first();
    expect($stored->title)->toBe('Tiêu đề cũ')->and($stored->excerpt)->toBeNull()
        ->and(eawRow($draft['ulid'])->words_charged)->toBe(700)
        ->and((int) DB::connection('pgsql_admin')->table('ai_usage_monthly')->sum('words_used'))->toBe(0);
});

it('makes the link of a new post again from the title put in', function (): void {
    eawSection('news');
    $draft = eawDraft($this->user);
    $c = eawInsert(eawEditor($this->user, ['section' => 'news']), $draft, ['title' => ['mode' => 'replace', 'at' => 0]]);
    eawAnswered($c, ['title'])->assertSet('title', 'Tựa một')->assertSet('slug', 'tua-mot');
    eawOn(fn () => $c->call('undoAiInsert', 'title')->assertSet('title', '')->assertSet('slug', ''));
});

it('keeps a field somebody typed in since the panel was told of it, and says which', function (): void {
    $post = eawPost();
    $draft = eawDraft($this->user, $post);
    $editor = eawEditor($this->user, ['ulid' => $post]);
    $c = eawOn(fn (): Testable => $editor->update(
        calls: [['method' => '__dispatch', 'params' => ['ai-writer-insert', ['no' => 7, 'draft' => $draft, 'parts' => EAW_ALL, 'saw' => $editor->viewData('aiWriter')['marks']]], 'path' => '']],
        updates: ['title' => 'Vừa gõ thêm', 'bodyHtml' => '<p>Vừa gõ</p>'],
    ));
    eawAnswered($c, ['excerpt'], ['title', 'body'])->assertSet('title', 'Vừa gõ thêm')->assertSet('bodyHtml', '<p>Vừa gõ</p>')->assertSet('excerpt', 'Mô tả của AI');
    // asked again after the page showed it, the answer counts
    eawAnswered(eawInsert($c, $draft, EAW_ALL), ['title', 'body'], [], ['excerpt'])->assertSet('title', 'Tựa <i>hai</i>')->assertSet('bodyHtml', EAW_BODY);
});

it('puts in what the real panel sends for its own draft, in whatever order the browser gives it back', function (): void {
    $post = eawPost();
    $draft = eawDraft($this->user, $post);
    $editor = eawEditor($this->user, ['ulid' => $post]);
    $sent = eawPanelSends($editor, $this->user, ['title', 'excerpt', 'body']);
    expect($sent['draft'])->toEqualCanonicalizing($draft)->and(array_keys($sent['parts']))->toBe(['title', 'excerpt', 'body']);
    $sent['draft'] = array_reverse($sent['draft'], true);
    eawAnswered(eawSend($editor, $sent), ['title', 'excerpt', 'body'])->assertSet('title', 'Tựa <i>hai</i>')->assertSet('bodyHtml', EAW_BODY);
});

it('replaces nothing typed between the decision in the panel and the insert, however late it comes', function (): void {
    $post = eawPost([['type' => 'richtext_html', 'props' => ['html' => '<p>Chữ của tôi</p>']]]);
    eawDraft($this->user, $post);
    $editor = eawEditor($this->user, ['ulid' => $post]);
    $sent = eawPanelSends($editor, $this->user, ['title', 'excerpt', 'body']);
    // typed, and drawn anew with it, before the insert arrives
    eawOn(fn () => $editor->set('title', 'Vừa gõ')->set('excerpt', 'Vừa gõ')->set('bodyHtml', '<p>Vừa gõ</p>'));
    eawAnswered(eawSend($editor, $sent), [], ['title', 'excerpt', 'body'])->assertNotDispatched('bs-toast')
        ->assertSet('title', 'Vừa gõ')->assertSet('excerpt', 'Vừa gõ')->assertSet('bodyHtml', '<p>Vừa gõ</p>');
    // marks that are missing or no marks replace nothing that is filled
    foreach ([[], null, ['title' => ['x'], 'excerpt' => 1, 'body' => true]] as $saw) {
        eawAnswered(eawSend($editor, ['saw' => $saw] + $sent), [], ['title', 'excerpt', 'body']);
    }
    // a field emptied since may be filled
    eawOn(fn () => $editor->set('excerpt', ''));
    eawAnswered(eawSend($editor, $sent), ['excerpt'], ['title', 'body'])->assertSet('excerpt', 'Mô tả của AI');
});

it('says that a part is there already instead of putting it in again', function (): void {
    $post = eawPost();
    eawDraft($this->user, $post);
    $c = eawPress(eawEditor($this->user, ['ulid' => $post]), $this->user, ['title', 'excerpt', 'body']);
    $c = eawPress($c, $this->user, ['title', 'excerpt', 'body']);
    // the panel says it, once
    eawAnswered($c, [], [], ['title', 'excerpt', 'body'])->assertNotDispatched('bs-toast')
        ->assertSet('bodyHtml', EAW_BODY);
    // the first undo still leads back to the person's own text
    eawOn(fn () => $c->call('undoAiInsert', 'title')->assertSet('title', 'Tiêu đề cũ'));
});

it('says in one message what went in and what did not', function (): void {
    $post = eawPost(array_fill(0, ValidPageJson::MAX_BLOCKS, ['type' => 'heading', 'props' => ['level' => 2, 'text' => 'Mục']]));
    $draft = eawDraft($this->user, $post);
    $c = eawInsert(eawEditor($this->user, ['ulid' => $post]), $draft, ['title' => ['mode' => 'replace', 'at' => 1], 'body' => ['mode' => 'append']]);
    eawAnswered($c, ['title'])->assertDispatched('bs-toast', text: __('entries.write_ai.toast_in', ['parts' => 'tiêu đề'])
        .'. '.__('entries.pb.err_full', ['max' => ValidPageJson::MAX_BLOCKS]));
    expect(collect($c->effects['dispatches'])->where('name', 'bs-toast'))->toHaveCount(1);
});

it('puts the body in the place of all after it went under, and the undo leads back to the person\'s own', function (bool $layout): void {
    $mine = ['type' => 'richtext_html', 'props' => ['html' => '<p>Chữ của tôi</p>']];
    $post = eawPost($layout ? [['type' => 'hero', 'props' => ['heading' => 'Băng']], $mine] : [$mine]);
    eawDraft($this->user, $post);
    $c = eawEditor($this->user, ['ulid' => $post])->assertSet('prose', ! $layout);
    [$body, $blocks] = [$c->get('bodyHtml'), $c->get('blocks')];
    $c = eawPress($c, $this->user, ['body'], 'append');
    eawAnswered($c, ['body']);
    $c = eawPress($c, $this->user, ['body'], 'replace');
    eawAnswered($c, ['body']);
    if ($layout) {
        expect($c->get('blocks'))->toHaveCount(1)->and($c->get('blocks')[0]['props']['html'])->toBe(EAW_BODY);
    } else {
        $c->assertSet('bodyHtml', EAW_BODY);
    }
    eawOn(fn () => $c->call('undoAiInsert', 'body'));
    expect($c->get('bodyHtml'))->toBe($body)->and($c->get('blocks'))->toEqual($blocks);
})->with(['a written body' => [false], 'a layout' => [true]]);

it('leads the undo back to the person\'s own texts, however many AI texts went over them', function (bool $layout, string $first, string $second): void {
    $mine = ['type' => 'richtext_html', 'props' => ['html' => '<p>Chữ của tôi</p>']];
    $post = eawPost($layout ? [['type' => 'hero', 'props' => ['heading' => 'Băng']], $mine] : [$mine], ['excerpt' => 'Mô tả của tôi']);
    $draft = eawDraft($this->user, $post);
    $c = eawEditor($this->user, ['ulid' => $post])->assertSet('prose', ! $layout);
    [$body, $blocks] = [$c->get('bodyHtml'), $c->get('blocks')];
    $parts = static fn (int $at, string $mode): array => ['title' => ['mode' => 'replace', 'at' => $at], 'excerpt' => ['mode' => 'replace'], 'body' => ['mode' => $mode]];
    eawAnswered(eawInsert($c, $draft, $parts(0, $first)), ['title', 'excerpt', 'body']);
    // the draft holds other words now
    eawOn(fn () => AiPostDraft::query()->where('ulid', $draft['ulid'])->firstOrFail()->put([
        'sections' => [(new WrittenSection([new PostBlock(PostBlockKind::Paragraph, 'Dòng viết lại')], []))->toStorage()],
        'finish' => (new WrittenFinish(['Tựa một', 'Tựa <i>hai</i>', 'Tựa ba'], 'Mô tả viết lại'))->toStorage(),
    ]));
    eawAnswered(eawInsert($c, $draft, $parts(1, $second)), ['title', 'excerpt', 'body'])
        ->assertSet('title', 'Tựa <i>hai</i>')->assertSet('excerpt', 'Mô tả viết lại');
    $shown = fn (): string => $c->get('bodyHtml').json_encode($c->get('blocks'), JSON_UNESCAPED_UNICODE);
    expect($shown())->toContain('Dòng viết lại');
    // the same text once more, now in the place of all: what stands above it goes, whoever wrote it
    if ($second === 'append') {
        eawAnswered(eawInsert($c, $draft, ['body' => ['mode' => 'replace']]), ['body']);
        expect(substr_count($shown(), 'Dòng viết lại'))->toBe(1)->and($shown())->not->toContain('Chữ của tôi')
            ->and($layout ? count($c->get('blocks')) : 1)->toBe(1);
    }
    eawOn(fn () => $c->call('undoAiInsert', 'title')->call('undoAiInsert', 'excerpt')->call('undoAiInsert', 'body')
        ->assertSet('title', 'Tiêu đề cũ')->assertSet('excerpt', 'Mô tả của tôi'));
    expect($c->get('bodyHtml'))->toBe($body)->and($c->get('blocks'))->toEqual($blocks);
})->with(['a written body' => [false], 'a layout' => [true]])
    ->with(['replaced twice' => ['replace', 'replace'], 'replaced, then under' => ['replace', 'append'], 'under twice' => ['append', 'append'], 'under, then replaced' => ['append', 'replace']]);

it('puts the body under a written one, never twice, and takes back only that', function (): void {
    $post = eawPost([['type' => 'richtext_html', 'props' => ['html' => '<p>Chữ của tôi</p>']]]);
    $draft = eawDraft($this->user, $post);
    $under = ['body' => ['mode' => 'append']];
    $c = eawInsert(eawEditor($this->user, ['ulid' => $post]), $draft, $under);
    eawAnswered($c, ['body'])->assertSet('bodyHtml', '<p>Chữ của tôi</p>'.EAW_BODY);
    eawAnswered(eawInsert($c, $draft, $under), [], [], ['body'])->assertSet('bodyHtml', '<p>Chữ của tôi</p>'.EAW_BODY);
    eawOn(fn () => $c->call('undoAiInsert', 'body')->assertSet('bodyHtml', '<p>Chữ của tôi</p>')->assertDontSeeHtml('data-ai-undo="body"')->assertDispatched('ai-writer-undone', part: 'body'));
});

it('puts the body into a layout as one block of formatted text', function (string $mode, int $blocks): void {
    $post = eawPost([['type' => 'hero', 'props' => ['heading' => 'Băng']], ['type' => 'richtext_html', 'props' => ['html' => '<p>Hai</p>']], ['type' => 'hero', 'props' => ['heading' => 'Cuối']]]);
    $draft = eawDraft($this->user, $post);
    $editor = eawEditor($this->user, ['ulid' => $post])->assertSet('prose', false);
    $before = $editor->get('blocks');
    $c = eawInsert($editor, $draft, ['body' => ['mode' => $mode]]);
    $now = eawAnswered($c, ['body'])->get('blocks');
    expect($now)->toHaveCount($blocks)->and(end($now)['type'])->toBe('richtext_html')->and(end($now)['props']['html'])->toBe(EAW_BODY);
    eawOn(fn () => $c->call('undoAiInsert', 'body'));
    expect($c->get('blocks'))->toEqual($before);
})->with([['append', 4], ['replace', 1]]);

it('takes a part back only while it still stands as it was put', function (): void {
    $post = eawPost();
    $c = eawInsert(eawEditor($this->user, ['ulid' => $post]), eawDraft($this->user, $post), EAW_ALL);
    eawOn(fn () => $c->set('title', 'Sửa tiếp')->assertDontSeeHtml('data-ai-undo="title"')
        ->call('undoAiInsert', 'title')->assertSet('title', 'Sửa tiếp')->assertDispatched('bs-toast', text: __('entries.write_ai.undo_edited')));
    eawOn(fn () => $c->call('undoAiInsert', 'excerpt')->assertSet('excerpt', '')->call('undoAiInsert', 'evil')->call('undoAiInsert', ['x'])->assertSet('bodyHtml', EAW_BODY));
    expect(fn () => eawOn(fn () => $c->set('writer.undo', ['title' => ['was' => 'x', 'put' => md5('Sửa tiếp'), 'of' => '']])))->toThrow(CannotUpdateLockedPropertyException::class);
});

it('keeps the way back through a letter typed, sent and taken out again, for a whole body too', function (): void {
    $long = '<p>'.str_repeat('Chữ của tôi. ', 2000).'</p>';
    $post = eawPost([['type' => 'richtext_html', 'props' => ['html' => $long]]], ['excerpt' => 'Mô tả của tôi']);
    $c = eawEditor($this->user, ['ulid' => $post]);
    $mine = ['title' => $c->get('title'), 'excerpt' => $c->get('excerpt'), 'bodyHtml' => $c->get('bodyHtml')];
    expect(strlen($mine['bodyHtml']))->toBeGreaterThan(20000);
    eawInsert($c, eawDraft($this->user, $post), EAW_ALL);
    foreach (['title' => 'title', 'excerpt' => 'excerpt', 'body' => 'bodyHtml'] as $part => $field) {
        $put = $c->get($field);
        expect($put)->not->toBe($mine[$field]);
        eawOn(fn () => $c->set($field, $put.'x')->assertDontSeeHtml('data-ai-undo="'.$part.'"')->call('undoAiInsert', $part)->assertSet($field, $put.'x')
            ->assertDispatched('bs-toast', text: __('entries.write_ai.undo_edited'))
            ->set($field, $put)->assertSeeHtml('data-ai-undo="'.$part.'"')->call('undoAiInsert', $part)->assertSet($field, $mine[$field]));
    }
});

it('answers an undo with nothing left to undo, and changes nothing', function (): void {
    $post = eawPost();
    $c = eawInsert(eawEditor($this->user, ['ulid' => $post]), eawDraft($this->user, $post), EAW_ALL);
    eawOn(fn () => $c->call('undoAiInsert', 'title')->assertSet('title', 'Tiêu đề cũ')
        ->call('undoAiInsert', 'title')->assertSet('title', 'Tiêu đề cũ')->assertDispatched('bs-toast', text: __('entries.write_ai.undo_edited'))
        ->call('undoAiInsert', 'evil')->assertNotDispatched('bs-toast'));
});

it('takes no draft that is another person\'s, another website\'s, of another post or language, still being written, or that went on', function (): void {
    $post = eawPost();
    $mine = eawDraft($this->user, $post);
    $refused = [
        'another person\'s' => eawDraft(eawMember(role: 'second-eaw'), $post),
        'another website\'s' => eawDraft($this->user, null, 'vi', 2),
        'of a post not saved yet' => eawDraft($this->user),
        'of another language' => eawDraft($this->user, $post, 'en'),
        'of an earlier run' => array_replace($mine, ['run' => 2]),
        'with other words' => array_replace($mine, ['words_charged' => 1]),
        'nothing' => null,
        'a name only' => $mine['ulid'],
    ];
    foreach ($refused as $draft) {
        $c = eawInsert(eawEditor($this->user, ['ulid' => $post]), $draft, EAW_ALL);
        eawAnswered($c, [])->assertSet('title', 'Tiêu đề cũ')->assertSet('bodyHtml', '')->assertDispatched('bs-toast', text: __('entries.write_ai.err_changed'));
    }
    // the same hand-over with the person's own draft goes in
    eawAnswered(eawInsert(eawEditor($this->user, ['ulid' => $post]), $mine, EAW_ALL), ['title', 'excerpt', 'body']);
    DB::connection('pgsql_admin')->table('ai_post_drafts')->where('ulid', $mine['ulid'])->update(['status' => AiPostDraftStatus::Writing->value, 'step_started_at' => now()]);
    eawAnswered(eawInsert(eawEditor($this->user, ['ulid' => $post]), array_replace($mine, ['status' => AiPostDraftStatus::Writing->value]), EAW_ALL), [])->assertSet('title', 'Tiêu đề cũ');
});

it('asks the right, the plan and the post\'s lock again at the insert, and keeps the draft', function (Closure $lose): void {
    $post = eawPost();
    $draft = eawDraft($this->user, $post);
    // what is refused below goes in while nothing is lost
    eawAnswered(eawInsert(eawEditor($this->user, ['ulid' => $post]), $draft, EAW_ALL), ['title', 'excerpt', 'body']);
    $editor = eawEditor($this->user, ['ulid' => $post]);
    $lose($this->user, $post);
    $c = eawInsert($editor, $draft, EAW_ALL);
    eawAnswered($c, [])->assertSet('title', 'Tiêu đề cũ')->assertSet('excerpt', '')->assertSet('bodyHtml', '');
    expect(eawRow($draft['ulid']))->not->toBeNull();
})->with([
    'the plan' => [fn () => eawFeature('ai.write_post', false)],
    'the writer switched off' => [fn () => config(['bs-ai.write_post.enabled' => false])],
    'the right' => [function (User $user): void {
        truncateRbac();
        test()->artisan('rbac:sync')->assertSuccessful();
        app(TeamContext::class)->forget();
        $user->unsetRelations();
    }],
    'a schedule the person may not change' => [fn (User $user, string $post) => DB::connection('pgsql_admin')->table('entries')->where('ulid', $post)->update(['status' => 'scheduled', 'published_at' => now()->addDay()])],
    'the documents section' => [function (User $user, string $post): void {
        $category = eawSection(LegalDocumentSection::KEY);
        eawOn(fn () => Entry::query()->where('ulid', $post)->firstOrFail()->assignCategories([$category]));
    }],
]);

it('gives a new post\'s draft to that post at its first save, once', function (): void {
    eawSection('news');
    $draft = eawDraft($this->user);
    $theirs = eawDraft(eawMember(role: 'second-eaw'));
    $c = eawInsert(eawEditor($this->user, ['section' => 'news']), $draft, EAW_ALL);

    // a save that is refused leaves it with no post
    eawOn(fn () => $c->set('title', '')->call('save')->assertHasErrors('title')->assertSet('ulid', null));
    expect(eawRow($draft['ulid'])->entry_id)->toBeNull();

    eawOn(fn () => $c->set('title', 'Bài đầu')->call('save')->assertHasNoErrors()->assertSet('writerDraft', null));
    $id = DB::connection('pgsql_admin')->table('entries')->where('ulid', $c->get('ulid'))->value('id');
    expect(eawRow($draft['ulid'])->entry_id)->toBe($id)->and(eawRow($draft['ulid'])->run)->toBe(3)
        ->and(eawRow($theirs['ulid'])->entry_id)->toBeNull();
    // the panel of the saved post finds it, and the next new post does not
    eawOn(function () use ($id, $draft): void {
        expect(app(AiPostDrafts::class)->open($this->user, $id, 'vi')['ulid'] ?? null)->toBe($draft['ulid'])
            ->and(app(AiPostDrafts::class)->open($this->user, null, 'vi'))->toBeNull();
    });

    // a second new post whose panel still names it changes nothing
    $second = eawEditor($this->user, ['section' => 'news']);
    eawOn(fn () => $second->set('writerDraft', $draft['ulid'])->set('title', 'Bài hai')->call('save')->assertHasNoErrors());
    expect(eawRow($draft['ulid'])->entry_id)->toBe($id);
});

it('saves the post when its draft cannot go with it, and reports that', function (): void {
    eawSection('news');
    $draft = eawDraft($this->user);
    $c = eawInsert(eawEditor($this->user, ['section' => 'news']), $draft, EAW_ALL);
    Exceptions::fake();
    // a failed statement, which would leave the save's own transaction unusable
    Event::listen('eloquent.updating: '.AiPostDraft::class, fn () => DB::statement('select 1 / 0'));
    eawOn(fn () => $c->set('title', 'Bài vẫn còn')->call('save')->assertHasNoErrors()->assertSet('writerDraft', null));

    $saved = DB::connection('pgsql_admin')->table('entry_translations')->where('title', 'Bài vẫn còn')->first();
    expect($saved)->not->toBeNull()->and($c->get('ulid'))->not->toBeNull()
        ->and(eawRow($draft['ulid'])->entry_id)->toBeNull();
    Exceptions::assertReported(RuntimeException::class);
});

it('ties no draft the panel does not show, and none that is not the person\'s own of this language', function (): void {
    eawSection('news');
    $mine = eawDraft($this->user);
    $theirs = eawDraft(eawMember(role: 'second-eaw'));
    $english = eawDraft($this->user, null, 'en');
    foreach ([null, 'x', ['x'], [$mine['ulid']], $mine, $theirs['ulid'], $english['ulid']] as $i => $named) {
        $c = eawEditor($this->user, ['section' => 'news']);
        eawOn(fn () => $c->set('writerDraft', $named)->set('title', 'Bài '.$i)->call('save')->assertHasNoErrors());
    }
    foreach ([$mine, $theirs, $english] as $draft) {
        expect(eawRow($draft['ulid'])->entry_id)->toBeNull();
    }
});

it('gives the post a draft whose start was answered only after the first save had gone out', function (): void {
    eawSection('news');
    Queue::fake();
    $c = eawEditor($this->user, ['section' => 'news']);
    eawOn(fn () => $c->set('title', 'Chọn thép làm nhà xưởng'));
    $panel = eawPanel($c, $this->user);
    eawOn(fn () => $panel->call('start', null)->assertSet('notice', '')->assertSet('step', 'outline'));
    $seen = $panel->get('seen');
    $post = eawFirstSave($c);
    expect(eawRow($seen['ulid'])->entry_id)->toBeNull();

    // the panel hears of the post: it goes on where it was, and no second outline is asked for
    eawRedrawn($c, $panel)->assertSet('step', 'outline')->assertSet('seen', $seen)->assertSet('notice', '');
    expect(eawRow($seen['ulid'])->entry_id)->toBe($post);
    eawOn(fn () => $panel->call('poll')->assertSet('seen', $seen)->assertSet('notice', ''));
    expect(DB::connection('pgsql_admin')->table('ai_post_drafts')->count())->toBe(1);
});

it('gives the post no draft that is not the person\'s own, of its language and still without a post', function (Closure $other): void {
    eawSection('news');
    Queue::fake();
    $c = eawEditor($this->user, ['section' => 'news']);
    eawOn(fn () => $c->set('title', 'Chọn thép làm nhà xưởng'));
    $panel = eawPanel($c, $this->user);
    eawOn(fn () => $panel->call('start', null)->assertSet('step', 'outline'));
    $draft = $panel->get('seen')['ulid'];
    DB::connection('pgsql_admin')->table('ai_post_drafts')->where('ulid', $draft)->update($other());
    $before = eawRow($draft);
    eawFirstSave($c);

    eawRedrawn($c, $panel)->assertSet('step', 'brief')->assertSet('seen', null)->assertSet('notice', __('entries.write_ai.err_gone'));
    expect(eawRow($draft))->toEqual($before);
})->with([
    'another person\'s' => [fn () => ['user_id' => eawMember(role: 'second-eaw')->id]],
    'another website\'s' => [fn () => ['site_id' => 2]],
    'of another language' => [fn () => ['locale' => 'en']],
    'of another post' => [fn () => ['entry_id' => eawEntryId(eawPost())]],
]);

it('gives the post a draft from another time only once the person goes on with it', function (string $choice): void {
    eawSection('news');
    Queue::fake();
    $draft = eawDraft($this->user);
    $c = eawEditor($this->user, ['section' => 'news']);
    eawOn(fn () => $c->set('title', 'Bài đầu'));
    $panel = eawPanel($c, $this->user)->assertSet('asks', true);
    if ($choice === 'another one') {
        eawOn(fn () => $panel->call('startOver'));
    }
    $post = eawFirstSave($c);
    eawRedrawn($c, $panel);
    if ($choice === 'another one') {
        eawOn(fn () => $panel->call('shut')->call('open')->assertSet('step', 'brief')->assertSet('asks', false)->assertSet('seen', null));
    }
    expect(eawRow($draft['ulid'])->entry_id)->toBeNull();
    if ($choice === 'this one') {
        eawOn(fn () => $panel->call('resumeDraft')->assertSet('step', 'draft')->assertSet('seen', $draft)->assertSet('notice', ''));
        expect(eawRow($draft['ulid'])->entry_id)->toBe($post);
    }
})->with(['this one', 'another one']);

it('leaves a draft started over for another new post with that one when the first post is saved', function (bool $named): void {
    eawSection('news');
    Queue::fake();
    $draft = eawDraft($this->user);
    $first = eawEditor($this->user, ['section' => 'news']);
    eawOn(fn () => $first->set('title', 'Bài đầu'));
    $firstPanel = eawPanel($first, $this->user);
    eawOn(fn () => $firstPanel->call('resumeDraft')->assertSet('step', 'draft')->assertSet('seen', $draft));

    $second = eawEditor($this->user, ['section' => 'news']);
    eawOn(fn () => $second->set('title', 'Chọn thép làm nhà xưởng'));
    $secondPanel = eawPanel($second, $this->user)->assertSet('asks', true);
    eawOn(fn () => $secondPanel->call('startOver')->call('start', $draft)->assertSet('notice', '')->assertSet('step', 'outline'));
    $seen = $secondPanel->get('seen');
    // the same row, under a name of its own
    expect($seen['ulid'])->not->toBe($draft['ulid'])->and($seen['run'])->toBe(4)
        ->and(DB::connection('pgsql_admin')->table('ai_post_drafts')->count())->toBe(1);

    // the first post's save names the draft its own panel last showed, or names none; that panel then looks
    eawOn(fn () => $first->set('writerDraft', $named ? $draft['ulid'] : null)->call('autosave')->assertHasNoErrors()->assertNotSet('ulid', null));
    expect(eawRow($seen['ulid'])->entry_id)->toBeNull();
    eawRedrawn($first, $firstPanel)->assertSet('asks', true)->assertSet('seen', $seen)->assertSet('notice', __('entries.write_ai.err_changed'));
    expect(eawRow($seen['ulid'])->entry_id)->toBeNull();

    // the second goes on with the outline it asked for, once, and takes it along at its own save
    eawOn(fn () => $secondPanel->call('poll')->assertSet('step', 'outline')->assertSet('seen', $seen)->assertSet('notice', ''));
    eawOn(fn () => $second->set('writerDraft', $seen['ulid'])->call('autosave')->assertHasNoErrors()->assertNotSet('ulid', null));
    expect(eawRow($seen['ulid'])->entry_id)->toBe(eawEntryId($second->get('ulid')));
    eawRedrawn($second, $secondPanel)->assertSet('step', 'outline')->assertSet('seen', $seen)->assertSet('notice', '');
    Queue::assertPushed(WritePostStep::class, 1);
})->with(['named by the save' => [true], 'known to the panel only' => [false]]);

it('stands on no draft of another new post unasked, so the first save takes none away', function (string $road): void {
    eawSection('news');
    Queue::fake();
    $draft = eawDraft($this->user, status: $road === 'a redraw' ? AiPostDraftStatus::Done : AiPostDraftStatus::Writing);
    $c = eawEditor($this->user, ['section' => 'news']);
    $panel = eawPanel($c, $this->user)->assertSet('asks', true);
    if ($road === 'a redraw') {
        // this panel is at its draft when another new post starts over in the same row
        eawOn(fn () => $panel->call('resumeDraft')->assertSet('step', 'draft'));
        $started = eawOn(fn (): array => app(AiPostDrafts::class)->start($this->user, new PostBrief(kind: PostKind::Guide, audience: PostAudience::Retail, tone: PostTone::Professional, length: PostLength::Medium, topic: 'Của bài kia', language: 'vi'), null, $draft));
        expect($started['ok'])->toBeTrue();
        $theirs = $started['draft']['ulid'];
        eawOn(fn () => $panel->call('$refresh')->assertSet('notice', __('entries.write_ai.err_changed')));
    } else {
        // the other post's draft is still written, and went on a row, when this one asks for an outline
        $theirs = $draft['ulid'];
        eawOn(fn () => $panel->call('startOver')->set('form.topic', 'Của bài này'));
        DB::connection('pgsql_admin')->table('ai_post_drafts')->where('ulid', $theirs)->update(['words_charged' => 900]);
        eawOn(fn () => $panel->call('start', $draft)->assertSet('step', 'brief')->assertSet('form.topic', 'Của bài này')
            ->assertSet('notice', __('entries.write_ai.err_one')));
    }
    // asked about: what the page names at its first save is none (claim)
    $panel->assertSet('asks', true)->assertSet('seen.ulid', $theirs)->assertSet('rows', [])->assertSet('step', 'brief');
    eawOn(fn () => $c->set('title', 'Bài này'));
    eawFirstSave($c);
    eawRedrawn($c, $panel);
    expect(eawRow($theirs)->entry_id)->toBeNull();
})->with(['a refused start', 'a redraw']);

it('asks about the outline whose answer was lost before the post was saved, and charges no second one', function (string $press): void {
    eawSection('news');
    Queue::fake();
    $draft = eawDraft($this->user);
    $c = eawEditor($this->user, ['section' => 'news']);
    eawOn(fn () => $c->set('title', 'Bài đầu'));
    $panel = eawPanel($c, $this->user);
    eawOn(fn () => $panel->call('resumeDraft')->call('goTo', 'brief')->assertSet('fresh', false));
    // the start reached the server; the panel never heard of it
    $new = eawOn(fn (): array => app(AiPostDrafts::class)->start($this->user, new PostBrief(kind: PostKind::Guide, audience: PostAudience::Retail, tone: PostTone::Professional, length: PostLength::Medium, topic: 'Chọn thép', language: 'vi'), null, $draft))['draft'];
    eawOn(fn () => $c->set('writerDraft', $draft['ulid'])->call('autosave')->assertHasNoErrors()->assertNotSet('ulid', null));
    expect(eawRow($new['ulid'])->entry_id)->toBeNull();

    eawRedrawn($c, $panel);
    if ($press === 'the same button') {
        eawOn(fn () => $panel->call('start', $draft)->assertSet('notice', __('entries.write_ai.err_changed')));
    } else {
        eawOn(fn () => $panel->call('goTo', 'draft'));
    }
    $panel->assertSet('asks', true)->assertSet('seen.ulid', $new['ulid'])->assertSet('form.topic', 'Chọn thép');
    // the question stays while the panel is closed
    eawOn(fn () => $panel->call('shut')->call('open')->assertSet('asks', true)->assertSet('seen.ulid', $new['ulid']));
    eawOn(fn () => $panel->call('resumeDraft')->assertSet('asks', false)->assertSet('step', 'outline'));
    expect(eawRow($new['ulid'])->entry_id)->toBe(eawEntryId($c->get('ulid')));
    Queue::assertPushed(WritePostStep::class, 1);
})->with(['the same button', 'the way back']);

it('asks about the first outline of a new post whose answer was lost before the post was saved, and charges no second one', function (string $press, bool $over): void {
    eawSection('news');
    Queue::fake();
    $draft = $over ? eawDraft($this->user) : null;
    $c = eawEditor($this->user, ['section' => 'news']);
    eawOn(fn () => $c->set('title', 'Bài đầu'));
    $panel = eawPanel($c, $this->user)->assertSet('asks', $over);
    if ($over) {
        eawOn(fn () => $panel->call('startOver'));
    }
    eawOn(fn () => $panel->set('form.topic', 'Gõ ở đây'));
    // the start reached the server; the panel never heard of it
    $new = eawOn(fn (): array => app(AiPostDrafts::class)->start($this->user, new PostBrief(kind: PostKind::Guide, audience: PostAudience::Retail, tone: PostTone::Professional, length: PostLength::Medium, topic: 'Gõ ở đây', language: 'vi'), null, $draft))['draft'];
    $post = eawFirstSave($c);
    eawRedrawn($c, $panel)->assertSet('asks', false);

    eawOn(fn () => $press === 'the same button' ? $panel->call('start', $draft) : $panel->call('shut')->call('open'));
    $panel->assertSet('asks', true)->assertSet('seen.ulid', $new['ulid'])->assertSet('form.topic', 'Gõ ở đây');
    expect(eawRow($new['ulid'])->entry_id)->toBeNull();
    eawOn(fn () => $panel->call('resumeDraft')->assertSet('asks', false)->assertSet('step', 'outline'));
    expect(eawRow($new['ulid'])->entry_id)->toBe($post);
    Queue::assertPushed(WritePostStep::class, 1);
})->with(['the same button', 'closed and opened'])->with(['no draft before it' => [false], 'one started over' => [true]]);

it('waits for a start under way at the first save before it says no draft waits', function (): void {
    eawSection('news');
    Queue::fake();
    $c = eawEditor($this->user, ['section' => 'news']);
    eawOn(fn () => $c->set('title', 'Bài đầu'));
    $panel = eawPanel($c, $this->user);
    eawFirstSave($c);
    $new = eawDraft($this->user);
    $admin = DB::connection('pgsql_admin')->table('ai_post_drafts')->where('ulid', $new['ulid']);
    $admin->clone()->update(['locale' => 'en']);
    // seen only from the moment the person's turn is given: that start has committed by then
    DB::listen(function (QueryExecuted $query) use ($admin): void {
        if (str_contains($query->sql, 'pg_advisory_xact_lock')) {
            $admin->clone()->update(['locale' => 'vi']);
        }
    });
    eawRedrawn($c, $panel)->assertSet('unfiled', true);

    eawOn(fn () => $panel->call('start', null)->assertSet('asks', true)->assertSet('seen.ulid', $new['ulid']));
    Queue::assertNothingPushed();
});

it('starts at one press where the draft chosen not to go on with is not of the post saved since', function (): void {
    eawSection('news');
    Queue::fake();
    $draft = eawDraft($this->user);
    $c = eawEditor($this->user, ['section' => 'news']);
    eawOn(fn () => $c->set('title', 'Bài đầu'));
    $panel = eawPanel($c, $this->user);
    eawOn(fn () => $panel->call('startOver')->set('form.topic', 'Gõ ở đây'));
    $post = eawFirstSave($c);
    eawRedrawn($c, $panel);
    eawOn(fn () => $panel->call('start', $draft)->assertSet('asks', false)->assertSet('notice', '')->assertSet('step', 'outline'));
    expect(eawRow($panel->get('seen')['ulid'])->entry_id)->toBe($post)
        ->and(eawRow($draft['ulid'])->entry_id)->toBeNull();
    Queue::assertPushed(WritePostStep::class, 1);
});

it('offers a saved post whose own draft is gone no draft of a new post', function (string $first): void {
    eawSection('news');
    Queue::fake();
    $c = eawEditor($this->user, ['section' => 'news']);
    eawOn(fn () => $c->set('title', 'Bài có sẵn'));
    if ($first === 'saved before') {
        eawFirstSave($c);
        $own = eawDraft($this->user, $c->get('ulid'));
        $panel = eawPanel($c, $this->user);
        eawOn(fn () => $panel->call('resumeDraft')->assertSet('step', 'draft'));
    } else {
        $own = eawDraft($this->user);
        $panel = eawPanel($c, $this->user);
        eawOn(fn () => $panel->call('resumeDraft')->assertSet('step', 'draft'));
        eawOn(fn () => match ($first) {
            'first saved here, closed' => $panel->call('shut'),
            'first saved here, at the brief' => $panel->call('goTo', 'brief'),
            default => $panel,
        });
        eawOn(fn () => $c->set('writerDraft', $own['ulid'])->call('autosave')->assertHasNoErrors()->assertNotSet('ulid', null));
        eawRedrawn($c, $panel)->assertSet('unfiled', false);
    }
    DB::connection('pgsql_admin')->table('ai_post_drafts')->where('ulid', $own['ulid'])->delete();
    $theirs = eawDraft($this->user);

    eawOn(fn () => match ($first) {
        'first saved here, closed' => $panel->call('open'),
        'first saved here, at the brief' => $panel->call('start', $panel->get('seen'))->assertSet('notice', __('entries.write_ai.err_gone')),
        default => $panel->call('$refresh')->assertSet('notice', __('entries.write_ai.err_gone')),
    });
    $panel->assertSet('asks', false)->assertSet('step', 'brief')->assertSet('seen', null);
    expect(eawRow($theirs['ulid'])->entry_id)->toBeNull();
})->with(['saved before', 'first saved here', 'first saved here, closed', 'first saved here, at the brief']);

it('keeps what was typed in the brief, and takes none of the other post\'s, when another new post starts over', function (string $does): void {
    eawSection('news');
    Queue::fake();
    $draft = eawDraft($this->user, status: AiPostDraftStatus::Stopped);
    DB::connection('pgsql_admin')->table('ai_post_drafts')->where('ulid', $draft['ulid'])->update(['sections' => '[]']);
    $c = eawEditor($this->user, ['section' => 'news']);
    $panel = eawPanel($c, $this->user);
    eawOn(fn () => $panel->call('resumeDraft'));
    if ($does === 'redraws') {
        eawOn(fn () => $panel->set('form.topic', 'Gõ ở đây'));
    }
    $started = eawOn(fn (): array => app(AiPostDrafts::class)->start($this->user, new PostBrief(kind: PostKind::Guide, audience: PostAudience::Retail, tone: PostTone::Professional, length: PostLength::Medium, topic: 'Của bài kia', language: 'vi'), null, $draft));
    expect($started['ok'])->toBeTrue();

    eawOn(fn () => match ($does) {
        'goes back to the brief' => $panel->call('goTo', 'brief'),
        'adds a row' => $panel->call('addRow'),
        default => $panel->call('$refresh'),
    });
    $panel->assertSet('asks', true)->assertSet('step', 'brief')->assertSet('rows', [])->assertSet('order', []);
    expect($panel->get('form.topic'))->not->toBe('Của bài kia');
    if ($does === 'redraws') {
        eawOn(fn () => $panel->call('startOver')->assertSet('form.topic', 'Gõ ở đây'));
    }
})->with(['goes back to the brief', 'adds a row', 'redraws']);

it('gives the post its draft at the first save although a press on it is not answered yet', function (): void {
    eawSection('news');
    Queue::fake();
    $draft = eawDraft($this->user);
    $c = eawEditor($this->user, ['section' => 'news']);
    eawOn(fn () => $c->set('title', 'Bài đầu'));
    $panel = eawPanel($c, $this->user);
    eawOn(fn () => $panel->call('resumeDraft')->call('rewrite', 0, $draft)->assertSet('notice', ''));
    $seen = $panel->get('seen');
    expect($seen['run'])->toBe(4);
    eawOn(fn () => $c->set('writerDraft', $draft['ulid'])->call('autosave')->assertHasNoErrors()->assertNotSet('ulid', null));
    expect(eawRow($draft['ulid'])->entry_id)->toBe(eawEntryId($c->get('ulid')));
    eawRedrawn($c, $panel)->assertSet('step', 'draft')->assertSet('seen', $seen)->assertSet('notice', '');
});

it('keeps the panel and its request whole when the draft cannot go to the saved post, and tries again', function (): void {
    eawSection('news');
    Queue::fake();
    $c = eawEditor($this->user, ['section' => 'news']);
    eawOn(fn () => $c->set('title', 'Chọn thép làm nhà xưởng'));
    $panel = eawPanel($c, $this->user);
    eawOn(fn () => $panel->call('start', null)->assertSet('step', 'outline'));
    $seen = $panel->get('seen');
    $post = eawFirstSave($c);
    Exceptions::fake();
    // a failed statement, which would leave the request's own transaction unusable
    $fault = 'eloquent.updating: '.AiPostDraft::class;
    Event::listen($fault, fn () => DB::statement('select 1 / 0'));
    eawRedrawn($c, $panel)->assertSet('step', 'outline')->assertSet('seen', $seen)->assertSet('notice', '');
    Exceptions::assertReported(RuntimeException::class);
    expect(eawRow($seen['ulid'])->entry_id)->toBeNull();

    Event::forget($fault);
    eawOn(fn () => $panel->call('poll')->assertSet('seen', $seen)->assertSet('notice', ''));
    expect(eawRow($seen['ulid'])->entry_id)->toBe($post);
});

it('offers no later draft of another new post where the draft went before the first save', function (string $at): void {
    eawSection('news');
    Queue::fake();
    $draft = eawDraft($this->user);
    $c = eawEditor($this->user, ['section' => 'news']);
    eawOn(fn () => $c->set('title', 'Bài đầu'));
    $panel = eawPanel($c, $this->user);
    eawOn(fn () => $panel->call('resumeDraft'));
    eawOn(fn () => $at === 'closed' ? $panel->call('shut') : $panel->call('goTo', 'brief'));
    DB::connection('pgsql_admin')->table('ai_post_drafts')->where('ulid', $draft['ulid'])->delete();
    eawFirstSave($c);
    eawRedrawn($c, $panel)->assertSet('unfiled', false);
    $theirs = eawDraft($this->user);

    eawOn(fn () => $at === 'closed' ? $panel->call('open') : $panel->call('start', $draft)->assertSet('notice', __('entries.write_ai.err_gone')));
    $panel->assertSet('asks', false)->assertSet('step', 'brief');
    expect(eawRow($theirs['ulid'])->entry_id)->toBeNull();
})->with(['closed', 'at the brief']);

it('asks about the draft that cannot go to the saved post at a new outline, and calls it not gone', function (): void {
    eawSection('news');
    Queue::fake();
    $draft = eawDraft($this->user);
    $c = eawEditor($this->user, ['section' => 'news']);
    eawOn(fn () => $c->set('title', 'Bài đầu'));
    $panel = eawPanel($c, $this->user);
    eawOn(fn () => $panel->call('resumeDraft')->call('goTo', 'brief'));
    $post = eawFirstSave($c);
    Exceptions::fake();
    $fault = 'eloquent.updating: '.AiPostDraft::class;
    Event::listen($fault, fn () => DB::statement('select 1 / 0'));
    eawRedrawn($c, $panel);
    eawOn(fn () => $panel->call('start', $draft)->assertSet('asks', true)->assertSet('seen', $draft)->assertSet('notice', ''));
    Queue::assertNothingPushed();

    Event::forget($fault);
    eawOn(fn () => $panel->call('resumeDraft')->assertSet('step', 'draft')->assertSet('notice', ''));
    expect(eawRow($draft['ulid'])->entry_id)->toBe($post);
});

it('starts over the draft of a post saved meanwhile, not beside it', function (): void {
    eawSection('news');
    Queue::fake();
    $draft = eawDraft($this->user);
    $c = eawEditor($this->user, ['section' => 'news']);
    eawOn(fn () => $c->set('title', 'Bài đầu'));
    $panel = eawPanel($c, $this->user);
    eawOn(fn () => $panel->call('resumeDraft')->call('goTo', 'brief')->assertSet('step', 'brief'));
    $post = eawFirstSave($c);
    eawRedrawn($c, $panel)->assertSet('step', 'brief');
    eawOn(fn () => $panel->call('start', $draft)->assertSet('notice', '')->assertSet('step', 'outline'));
    $now = eawRow($panel->get('seen')['ulid']);
    expect($now->entry_id)->toBe($post)->and($now->run)->toBe(4)
        ->and(DB::connection('pgsql_admin')->table('ai_post_drafts')->count())->toBe(1);
});

it('makes every kind of block into markup of its own, with only web addresses as links', function (): void {
    $row = fn (array ...$blocks): array => ['heading' => 'Mục & 1', 'written' => true, 'blocks' => $blocks];
    $html = AiPostBody::html([
        $row(
            ['kind' => 'heading', 'text' => 'Nhỏ'], ['kind' => 'definition', 'text' => "Một\nHai"], ['kind' => 'key_points', 'items' => ['<b>a</b>', '']],
            ['kind' => 'questions', 'pairs' => [['question' => 'Hỏi?', 'answer' => 'Đáp']]], ['kind' => 'table', 'head' => ['A'], 'rows' => [['<td>']]],
            ['kind' => 'sources', 'links' => [['title' => 'Nguồn', 'url' => 'https://a.test/?a=1&b=2'], ['title' => 'Xấu', 'url' => 'javascript:alert(1)'], ['title' => '', 'url' => 'http://b.test']]],
            ['kind' => 'evil', 'text' => 'không có'],
        ),
        ['heading' => 'Chưa viết', 'written' => false, 'blocks' => []],
    ]);

    expect($html)->toBe('<h2>Mục &amp; 1</h2><h3>Nhỏ</h3><p>Một<br>Hai</p><ul><li>&lt;b&gt;a&lt;/b&gt;</li></ul><h3>Hỏi?</h3><p>Đáp</p>'
        .'<table><thead><tr><th>A</th></tr></thead><tbody><tr><td>&lt;td&gt;</td></tr></tbody></table>'
        .'<ul><li><a href="https://a.test/?a=1&amp;b=2">Nguồn</a></li><li>Xấu</li><li><a href="http://b.test">http://b.test</a></li></ul>');
});

it('draws «Bắt đầu bài» over an empty new post, its card waiting for «Tự viết»', function (): void {
    eawSection('news');
    $editor = eawOpened($this->user, ['section' => 'news']);
    $doors = eawDoors($editor);
    expect(eawSeen($doors['start']))->toBeTrue()
        ->and($doors['card'])->not->toBeNull()->toContain('|| ! ownWords')
        ->and(eawSeen($doors['card']))->toBeFalse()
        ->and($editor->html())->toContain(e(__('entries.write_ai.start_sub')), e(__('entries.write_ai.start_self')), e(__('entries.write_ai.card_title')), 'data-write-self')
        ->not->toContain(e(__('entries.write_ai.start_sub_self')))
        ->and(eawWriteButtons($editor))->toHaveCount(2)->each->toContain('wire:click="openWriter"')->not->toContain('aria-disabled', 'aria-describedby');
});

it('draws the card alone over a saved post without text, and hides it over one with text', function (): void {
    $empty = eawOpened($this->user, ['ulid' => eawPost()]);
    $full = eawOpened($this->user, ['ulid' => eawPost([['type' => 'richtext_html', 'props' => ['html' => '<p>Chữ</p>']]])]);

    expect(eawDoors($empty)['start'])->toBeNull()
        ->and(eawSeen(eawDoors($empty)['card']))->toBeTrue()
        ->and(eawDoors($empty)['card'])->not->toContain('ownWords')
        // there all the same, so that clearing the text brings it back without a request
        ->and(eawDoors($full)['card'])->not->toBeNull()->toContain('bsBlankText($wire.bodyHtml)')
        ->and(eawSeen(eawDoors($full)['card']))->toBeFalse()
        ->and(eawDoors($full)['start'])->toBeNull();
});

it('draws neither on a page, without the writer in the system, nor outside a plan the website does not offer', function (): void {
    $post = eawPost();
    $page = eawOn(function (): string {
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => []]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Trang', 'slug' => 'trang', 'status' => 'draft', 'body' => ['blocks' => []]]);

        return $entry->ulid;
    });
    eawSection('news');
    $none = ['start' => null, 'card' => null];
    expect(eawDoors(eawOpened($this->user, ['ulid' => $page])))->toBe($none);

    eawFeature('ai.write_post', false);
    eawOn(fn () => app(UpgradeInvitation::class)->set(false));
    expect(eawDoors(eawOpened($this->user, ['section' => 'news'])))->toBe($none)
        ->and(eawDoors(eawOpened($this->user, ['ulid' => $post])))->toBe($none);

    eawFeature('ai.write_post', true);
    config(['bs-ai.write_post.enabled' => false]);
    expect(eawDoors(eawOpened($this->user, ['section' => 'news'])))->toBe($none);
});

it('locks «Viết mới» of a plan without the writer to the one plan note, and offers no card', function (): void {
    eawSection('news');
    eawFeature('ai.write_post', false);
    eawOn(fn () => app(UpgradeInvitation::class)->set(true));
    $editor = eawOpened($this->user, ['section' => 'news']);

    expect(eawSeen(eawDoors($editor)['start']))->toBeTrue()
        ->and(eawDoors($editor)['card'])->toBeNull()
        ->and($editor->html())->toContain(e(__('entries.write_ai.start_sub_self')))->not->toContain(e(__('entries.write_ai.start_sub')))
        ->and(substr_count($editor->html(), 'id="entry-ai-plan"'))->toBe(1)
        ->and(eawWriteButtons($editor))->toHaveCount(1)->each->toContain('aria-disabled="true"', 'aria-describedby="entry-ai-plan"');
});

it('keeps «Viết mới» of the card reachable and off, with the one reason under the bar', function (Closure $lock): void {
    [$user, $post, $why] = $lock($this->user);
    $editor = eawOpened($user, ['ulid' => $post]);

    expect(eawSeen(eawDoors($editor)['card']))->toBeTrue()
        ->and($editor->viewData('aiWriter')['why'])->toBe($why)
        ->and(substr_count($editor->html(), 'id="entry-ai-why"'))->toBe(1)
        ->and(eawWriteButtons($editor))->toHaveCount(1)->each->toContain('aria-disabled="true"', 'aria-describedby="entry-ai-why"')->not->toContain(' disabled ');
})->with([
    'the documents section' => [function (User $user): array {
        $post = eawPost();
        $category = eawSection(LegalDocumentSection::KEY);
        eawOn(fn () => Entry::query()->where('ulid', $post)->firstOrFail()->assignCategories([$category]));

        return [$user, $post, __('entries.write_ai.err_legal')];
    }],
    'a schedule' => [function (User $user): array {
        $post = eawPost();
        DB::connection('pgsql_admin')->table('entries')->where('ulid', $post)->update(['status' => 'scheduled', 'published_at' => now()->addDay()]);

        return [$user, $post, __('entries.write_ai.err_scheduled_later')];
    }],
]);
