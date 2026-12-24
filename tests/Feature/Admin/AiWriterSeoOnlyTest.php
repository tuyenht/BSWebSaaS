<?php

use App\Modules\Admin\Livewire\Entries\AiPostWriter;
use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Models\AiPostDraft;
use App\Modules\Admin\Support\Ai\AiSeoRun;
use App\Modules\Admin\Support\EntryProseBody;
use App\Modules\Cms\Models\Entry;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Ai\SeoPairAgent;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\StructuredTextResponse;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportReactiveProps\CannotMutateReactivePropException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The writing panel's kind «Chỉ tiêu đề & mô tả SEO»: the editor's own suggestion for Google, asked for and used
 * from the panel. The run, its price and its refusals have their own tests (SeoSuggestTest).
 */

const AWS_TITLE = 'Chọn thép làm nhà xưởng đúng tải trọng';
const AWS_DESCRIPTION = 'Cách chọn thép cho nhà xưởng: đọc tải trọng, so các loại thép hình và tính chi phí trước khi đặt hàng.';

/** One request in website $site, nothing kept after it. */
function awsOn(Closure $do, int $site = 1): mixed
{
    try {
        return app(Tenancy::class)->enter($site, $do);
    } finally {
        app(TeamContext::class)->forget();
        app()->forgetScopedInstances();
    }
}

/** @param  list<string>  $can */
function awsMember(array $can = ['entries.view', 'entries.create', 'entries.edit.any'], string $role = 'editor-aws', int $site = 1): User
{
    $user = User::factory()->create();
    awsOn(fn () => grantRole($user, $role, $can), $site);

    return $user;
}

/** A saved post whose body is $html ('' for none), opened with the panel mounted. */
function awsEditor(User $user, string $html = '<p>Thép hình chịu tải theo nhịp và khoảng cách cột.</p>'): Testable
{
    $ulid = awsOn(function () use ($html): string {
        $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => []]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Chọn thép', 'slug' => 'chon-thep-'.strtolower((string) Str::ulid()), 'status' => 'draft',
            'body' => ['blocks' => $html === '' ? [] : [['type' => EntryProseBody::TYPE, 'props' => ['html' => $html]]]]]);

        return $entry->ulid;
    });

    return awsOn(fn (): Testable => Livewire::actingAs($user)->test(Editor::class, ['type' => 'post', 'ulid' => $ulid])->call('openWriter'));
}

/** What the editor hands to the panel. */
function awsHanded(Testable $editor): array
{
    $card = $editor->viewData('aiWriter');

    return is_array($card) && is_array($card['seo']) ? $card['seo'] : [];
}

/** The panel at this kind, with what the editor hands over. */
function awsPanel(User $user, array $seo = [], array $with = []): Testable
{
    return awsOn(fn (): Testable => Livewire::actingAs($user)
        ->test(AiPostWriter::class, ['ulid' => null, 'locale' => 'vi', 'title' => 'Chọn thép', 'category' => null, 'filled' => ['title', 'body'],
            'seo' => [...['why' => null, 'pair' => null, 'at' => null, 'saw' => ''], ...$seo], ...$with])
        ->call('open')->call('choose', 'kind', 'seo'));
}

function awsFake(?string $title = AWS_TITLE): void
{
    $test = test();
    SeoPairAgent::fake(function () use ($title, $test): StructuredTextResponse {
        $test->asked++;
        if ($title === null) {
            throw new RuntimeException('provider down');
        }
        $pair = ['title' => $title, 'description' => AWS_DESCRIPTION];

        return new StructuredTextResponse($pair, (string) json_encode($pair), new TextUsage(1500, 150), new Meta('anthropic', 'claude-haiku-4-5'));
    });
}

function awsUsed(): int
{
    return (int) DB::connection('pgsql_admin')->table('ai_usage_events')->where('status', 'ok')->sum('units_charged');
}

/** The button of the foot, as drawn. */
function awsMain(Testable $panel): string
{
    preg_match('/<button[^>]*data-aw-seo-main.*?<\/button>/s', $panel->html(), $button);

    return $button[0] ?? '';
}

function awsOff(Testable $panel): bool
{
    return preg_match('/\sdisabled(?=[=\s>])/', awsMain($panel)) === 1;
}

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
    DB::connection('pgsql_admin')->table('site_features')->upsert(
        [['site_id' => 1, 'feature_key' => 'ai.write_post', 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]], ['site_id', 'feature_key'], ['value', 'updated_at'],
    );
    app()->forgetScopedInstances();
    $this->asked = 0;
    $this->user = awsMember();
});

afterEach(fn () => resetAiLedger());

it('is the last kind of the list, and leaves of the brief only what the suggestion reads', function (): void {
    $panel = awsPanel($this->user);

    $panel->assertSet('seoOnly', true)
        ->assertSee('Chỉ tiêu đề & mô tả SEO')->assertSee('Không viết nội dung dài')->assertSeeHtml('data-aw-seo-only')
        ->assertDontSeeHtml('id="aw-topic"')->assertDontSeeHtml('id="aw-kw"')->assertDontSeeHtml('id="aw-parts"')->assertDontSeeHtml('data-aw-chip="length"')
        ->assertDontSeeHtml("goTo('outline')")->assertDontSee(__('entries.write_ai.make_outline'));

    // the brief typed for a post is there again with its kind
    awsOn(fn () => $panel->call('choose', 'kind', 'news'));
    $panel->assertSet('seoOnly', false)->assertSet('form.kind', 'news')->assertSet('form.topic', 'Chọn thép')->assertSeeHtml('id="aw-topic"');
});

it('names the price of the suggestion itself, in the button, its title and the read-out line', function (): void {
    config(['bs-ai.seo_pair.units' => 52]);
    $panel = awsPanel($this->user);

    expect(awsMain($panel))->toContain('Gợi ý tiêu đề &amp; mô tả SEO · tối đa 52 từ AI')
        ->toContain('ít nhất '.AiSeoRun::MIN_CHARGE.', tối đa 52 từ AI · còn lại ~9.948')->and(awsOff($panel))->toBeFalse();
    expect(substr_count($panel->html(), 'Tối đa 52 từ AI, không tính theo độ dài bài.'))->toBe(2);
});

it('is off with the editor\'s own sentence while the post holds no text, and says so when words are missing', function (): void {
    $why = __('entries.seo_ai.no_body', ['doc' => __('entries.ed.doc_post')]);
    expect(awsHanded(awsEditor($this->user, ''))['why'])->toBe($why)
        ->and(awsHanded(awsEditor($this->user))['why'])->toBeNull();

    $panel = awsPanel($this->user, ['why' => $why]);
    expect(awsOff($panel))->toBeTrue();
    $panel->assertSee($why);

    aiWordsPlan(30);
    $short = awsPanel($this->user);
    expect(awsOff($short))->toBeTrue();
    $short->assertSee(AiSeoRun::short(30));
});

it('starts no draft and spends nothing on a press meant for a post', function (string $press): void {
    Queue::fake();
    $panel = awsPanel($this->user);
    awsOn(fn () => $panel->set('form.topic', 'Chọn thép làm nhà xưởng')->call($press, null));

    Queue::assertNothingPushed();
    expect(DB::connection('pgsql_admin')->table((new AiPostDraft)->getTable())->count())->toBe(0);

    // the same press with a kind of post does start one: the brief itself was good
    awsOn(fn () => $panel->call('choose', 'kind', 'guide')->call($press, null));
    expect(DB::connection('pgsql_admin')->table((new AiPostDraft)->getTable())->count())->toBe(1);
})->with(['start', 'runStep']);

it('takes the kind and the suggestion from the server only', function (string $field, mixed $value, string $refusal): void {
    $panel = awsPanel($this->user);
    expect(fn () => awsOn(fn () => $panel->set($field, $value)))->toThrow($refusal);
})->with([['seoOnly', false, CannotUpdateLockedPropertyException::class], ['seo', ['why' => null, 'pair' => ['title' => 'x', 'description' => 'y'], 'at' => 'z', 'saw' => ''], CannotMutateReactivePropException::class]]);

it('asks the editor\'s own suggestion once per press, charges its words, and stores nothing', function (): void {
    awsFake();
    $editor = awsEditor($this->user);
    awsOn(fn () => $editor->call('suggestSeoInWriter', null))->assertReturned(['ok' => true, 'said' => '']);
    $charged = awsUsed();

    expect($this->asked)->toBe(1)->and($charged)->toBeGreaterThanOrEqual(AiSeoRun::MIN_CHARGE)->toBeLessThanOrEqual(AiSeoRun::units())
        ->and(awsHanded($editor)['pair'])->toBe(['title' => AWS_TITLE, 'description' => AWS_DESCRIPTION])
        ->and($editor->get('seoTitle'))->toBe('')
        ->and(DB::connection('pgsql_admin')->table((new AiPostDraft)->getTable())->count())->toBe(0);

    // a second press made before the answer was there
    awsOn(fn () => $editor->call('suggestSeoInWriter', null))->assertReturned(['ok' => true, 'said' => '']);
    expect($this->asked)->toBe(1)->and(awsUsed())->toBe($charged);

    // «Gợi ý khác», pressed at the one shown
    awsOn(fn () => $editor->call('suggestSeoInWriter', awsHanded($editor)['at']));
    expect($this->asked)->toBe(2)->and(awsUsed())->toBe($charged * 2);
});

it('answers the panel with the reason when nothing came, and charges nothing', function (): void {
    $empty = awsEditor($this->user, '');
    awsFake(null);
    awsOn(fn () => $empty->call('suggestSeoInWriter', null))->assertReturned(['ok' => false, 'said' => __('entries.seo_ai.no_body', ['doc' => __('entries.ed.doc_post')])]);
    expect($this->asked)->toBe(0);

    $editor = awsEditor($this->user);
    awsOn(fn () => $editor->call('suggestSeoInWriter', null))->assertReturned(['ok' => false, 'said' => __('entries.seo_ai.err_failed')]);
    expect($this->asked)->toBeGreaterThan(0)->and(awsUsed())->toBe(0)->and(awsHanded($editor)['pair'])->toBeNull();
});

it('puts the pair into the two fields with the way back, and keeps what was typed since', function (): void {
    awsFake();
    $editor = awsEditor($this->user);
    awsOn(fn () => $editor->set('seoTitle', 'Tên cũ')->call('suggestSeoInWriter', null));
    $saw = awsHanded($editor)['saw'];

    awsOn(fn () => $editor->set('seoTitle', 'Vừa gõ')->call('acceptSeoInWriter', $saw))->assertReturned(['ok' => false, 'said' => __('entries.write_ai.seo_kept')]);
    $editor->assertSet('seoTitle', 'Vừa gõ')->assertSet('seoUndo', null);
    expect(awsHanded($editor)['pair'])->not->toBeNull();

    // pressed again at what stands there now
    awsOn(fn () => $editor->call('acceptSeoInWriter', awsHanded($editor)['saw']))->assertReturned(['ok' => true, 'said' => '']);
    $editor->assertSet('seoTitle', AWS_TITLE)->assertSet('seoDescription', AWS_DESCRIPTION);
    expect(awsHanded($editor)['pair'])->toBeNull();
    expect(DB::connection('pgsql_admin')->table('entry_translations')->where('seo_title', AWS_TITLE)->exists())->toBeFalse();

    awsOn(fn () => $editor->call('undoSeo'));
    $editor->assertSet('seoTitle', 'Vừa gõ')->assertSet('seoDescription', '');
});

it('shows the suggestion as text, one step on, with the way back to the brief and no new charge for looking', function (): void {
    $panel = awsPanel($this->user, ['pair' => ['title' => '<b>Thép</b>', 'description' => AWS_DESCRIPTION], 'at' => 'abc', 'saw' => 'def']);

    // it was there before the kind was chosen: the brief stays, the suggestion is one step on
    $panel->assertDontSeeHtml('data-aw-seo-pair="');
    awsOn(fn () => $panel->call('goTo', 'draft'));
    $panel->assertSeeHtml('data-aw-seo-pair="abc"')->assertSeeHtml('&lt;b&gt;Thép&lt;/b&gt;')->assertDontSeeHtml('<b>Thép</b>')
        ->assertSee(__('entries.write_ai.seo_use_over'));
    expect(awsMain($panel))->toContain('useSeo()')->toContain(__('entries.seo_ai.accept'));

    awsOn(fn () => $panel->call('goTo', 'brief'));
    $panel->assertDontSeeHtml('data-aw-seo-pair="')->assertSeeHtml('data-aw-seo-only');
});

it('asks the right to edit again in both, and calls no AI without it', function (string $action): void {
    awsFake();
    $editor = awsEditor($this->user);
    $viewer = awsMember(['entries.view'], 'viewer-aws');
    awsOn(function () use ($action, $editor, $viewer): void {
        Livewire::actingAs($viewer);
        $editor->call($action, null)->assertForbidden();
    });
    expect($this->asked)->toBe(0);
})->with(['suggestSeoInWriter', 'acceptSeoInWriter']);

it('draws this kind with no more queries than the brief of a post', function (): void {
    $count = function (string $kind): int {
        $panel = awsPanel($this->user);
        $n = 0;
        DB::listen(function () use (&$n): void {
            $n++;
        });
        awsOn(fn () => $panel->call('choose', 'kind', $kind));

        return $n;
    };
    $post = $count('news');
    // the listener of the first count still runs: only its own number is read
    expect($count('seo'))->toBeLessThanOrEqual($post);
});
