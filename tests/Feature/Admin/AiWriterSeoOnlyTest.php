<?php

use App\Modules\Admin\Livewire\Entries\AiPostWriter;
use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Models\AiPostDraft;
use App\Modules\Admin\Support\Ai\AiSeoRun;
use App\Modules\Admin\Support\EntryProseBody;
use App\Modules\Cms\Actions\ApplyEntryDraftTransition;
use App\Modules\Cms\Actions\SaveEntryDraft;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Ai\SeoPair;
use App\Modules\Shared\Ai\SeoPairAgent;
use App\Modules\Shared\Ai\SeoSource;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Workflow\Actions\InstantiateWorkflow;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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

    // it was there before the kind was chosen: it is shown before the button that asks for another
    $panel->assertSeeHtml('data-aw-seo-pair="abc"')->assertSeeHtml('&lt;b&gt;Thép&lt;/b&gt;')->assertDontSeeHtml('<b>Thép</b>')
        ->assertSee(__('entries.write_ai.seo_use_over'));
    expect(awsMain($panel))->toContain('useSeo()')->toContain(__('entries.seo_ai.accept'));

    awsOn(fn () => $panel->call('goTo', 'brief'));
    $panel->assertDontSeeHtml('data-aw-seo-pair="')->assertSeeHtml('data-aw-seo-only');

    // the way forward, and the panel closed at the brief and opened again
    awsOn(fn () => $panel->call('goTo', 'draft')->assertSeeHtml('data-aw-seo-pair="abc"')->call('goTo', 'brief')->call('shut')->call('open'));
    $panel->assertSet('seoOnly', true)->assertSeeHtml('data-aw-seo-pair="abc"');
});

it('shows a suggestion whose answer was lost at the next press, with the words left now, and charges it once', function (): void {
    awsFake();
    $lost = awsEditor($this->user);
    $here = awsOn(fn (): Testable => Livewire::actingAs($this->user)->test(Editor::class, ['type' => 'post', 'ulid' => $lost->get('ulid')])->call('openWriter'));
    awsOn(fn () => $lost->call('suggestSeoInWriter', null, 'press-1'));
    $charged = awsUsed();
    expect($charged)->toBeGreaterThan(0);

    // the page that never heard the answer stands as it did, and names the same press again
    awsOn(fn () => $here->call('suggestSeoInWriter', null, 'press-1'))->assertReturned(['ok' => true, 'said' => '']);
    expect($this->asked)->toBe(1)->and(awsUsed())->toBe($charged)
        ->and(awsHanded($here)['pair'])->toBe(['title' => AWS_TITLE, 'description' => AWS_DESCRIPTION])
        ->and($here->get('seoAiLeft'))->toBe(10_000 - $charged);

    // another press is another suggestion
    awsOn(fn () => $here->call('suggestSeoInWriter', awsHanded($here)['at'], 'press-2'));
    expect($this->asked)->toBe(2)->and(awsUsed())->toBe($charged * 2);

    // the same press after the post took another title: the suggestion about the old one is not shown as an answer
    awsOn(fn () => $lost->set('title', 'Bảo dưỡng mái tôn')->call('suggestSeoInWriter', awsHanded($lost)['at'], 'press-2'));
    expect($this->asked)->toBe(3)->and(awsUsed())->toBe($charged * 3);
});

it('says of a kept suggestion what it took and what is left now, and puts it over no other one asked for since', function (): void {
    awsFake();
    $lost = awsEditor($this->user);
    $open = fn (): Testable => awsOn(fn (): Testable => Livewire::actingAs($this->user)->test(Editor::class, ['type' => 'post', 'ulid' => $lost->get('ulid')])->call('openWriter'));
    [$here, $card] = [$open(), $open()];
    awsOn(fn () => $lost->call('suggestSeoInWriter', null, 'press-1'));
    $charged = awsUsed();

    // another one, asked for in the Google card of a page that never heard the first
    awsFake('Bảng giá thép hình cho nhà xưởng mới nhất');
    awsOn(fn () => $card->call('suggestSeo'));
    $spent = awsUsed();
    $newer = $card->get('seoProposal');
    expect($this->asked)->toBe(2)->and($newer['title'])->toBe('Bảng giá thép hình cho nhà xưởng mới nhất');

    awsOn(fn () => $here->call('suggestSeoInWriter', null, 'press-1'))
        ->assertDispatched('bs-toast', text: __('entries.seo_ai.done', ['words' => AiSeoRun::number($charged), 'left' => AiSeoRun::number(10_000 - $spent)]));
    expect($this->asked)->toBe(2)->and($here->get('seoProposal')['title'])->toBe(AWS_TITLE);

    awsOn(fn () => $card->call('suggestSeoInWriter', awsHanded($card)['at'], 'press-1'));
    expect($this->asked)->toBe(3)->and($card->get('seoProposal')['title'])->not->toBe(AWS_TITLE);
});

it('shows the suggestion of a lost answer while the one before it stands there, and once that is gone', function (): void {
    awsFake();
    $lost = awsEditor($this->user);
    awsOn(fn () => $lost->call('suggestSeoInWriter', null, 'press-1'));
    $at = awsHanded($lost)['at'];
    $open = fn (): Testable => awsOn(fn (): Testable => Livewire::actingAs($this->user)->test(Editor::class, ['type' => 'post', 'ulid' => $lost->get('ulid')])->call('openWriter'));
    [$page, $before] = [$open(), $open()];
    awsOn(fn () => $before->call('suggestSeoInWriter', null, 'press-1'));
    expect($before->get('seoProposal')['title'])->toBe(AWS_TITLE);
    awsFake('Bảng giá thép hình cho nhà xưởng mới nhất');
    awsOn(fn () => $lost->call('suggestSeoInWriter', $at, 'press-2'));
    [$asked, $charged] = [$this->asked, awsUsed()];

    awsOn(fn () => $before->call('suggestSeoInWriter', $at, 'press-2'));
    awsOn(fn () => $page->call('suggestSeoInWriter', null, 'press-2'));
    expect([$before->get('seoProposal')['title'], $page->get('seoProposal')['title']])->toBe(array_fill(0, 2, 'Bảng giá thép hình cho nhà xưởng mới nhất'))->and($this->asked)->toBe($asked)->and(awsUsed())->toBe($charged);
});

it('asks for nothing when the first press\'s suggestion comes while this one waits for its turn', function (): void {
    awsFake();
    $editor = awsEditor($this->user);
    $late = false;
    Event::listen(CacheMissed::class, function (CacheMissed $missed) use (&$late): void {
        if (! $late && str_starts_with($missed->key, 'admin:writer-seo:')) {
            $late = true;
            Cache::put($missed->key, ['title' => 'Thép của lần bấm trước', 'description' => AWS_DESCRIPTION, 'words' => 23, 'at' => null], 60);
        }
    });

    awsOn(fn () => $editor->call('suggestSeoInWriter', null, 'press-1'))->assertReturned(['ok' => true, 'said' => '']);
    expect($late)->toBeTrue()->and($editor->get('seoProposal')['title'])->toBe('Thép của lần bấm trước')->and($this->asked)->toBe(0)->and(awsUsed())->toBe(0);
});

it('looks for the first press\'s suggestion once more when it has the job, and hands a new one over before it lets the job go', function (): void {
    awsFake();
    $source = new SeoSource('post', 'Chọn thép', body: 'Thép hình chịu tải theo nhịp và khoảng cách cột.');
    $run = fn (Closure $given, Closure $keep): array => awsOn(fn (): array => app(AiSeoRun::class)->run($source, 'vi', 'job-1', 'none', $given, $keep));

    $answer = $run(fn (): bool => true, fn () => throw new RuntimeException('nothing to keep'));
    expect($answer['pair'])->toBeNull()->and($answer['message'])->toBe('')->and($this->asked)->toBe(0)->and(awsUsed())->toBe(0);

    $busy = null;
    $answer = $run(fn (): bool => false, function (SeoPair $pair, int $words) use (&$busy, $source): void {
        $busy = [$pair->title, $words, awsOn(fn (): array => app(AiSeoRun::class)->run($source, 'vi', 'job-1', 'none'))['message']];
    });
    expect($busy)->toBe([AWS_TITLE, $answer['words'], __('entries.seo_ai.err_busy')])->and($this->asked)->toBe(1);

    // what cannot be kept lets the job go all the same
    expect(fn () => $run(fn (): bool => false, fn () => throw new RuntimeException('not kept')))->toThrow(RuntimeException::class, 'not kept');
    expect($run(fn (): bool => false, fn () => null)['pair'])->not->toBeNull();
});

it('keeps no suggestion for a press whose charge was taken back, and none for anybody else', function (): void {
    awsFake();
    $editor = awsEditor($this->user);
    awsOn(function () use ($editor): void {
        try {
            DB::transaction(function () use ($editor): void {
                $editor->call('suggestSeoInWriter', null, 'press-1');
                throw new RuntimeException('roll the transaction back');
            });
        } catch (RuntimeException) {
        }
    });
    expect($this->asked)->toBe(1)->and(awsUsed())->toBe(0);

    $again = awsEditor($this->user);
    awsOn(fn () => $again->call('suggestSeoInWriter', null, 'press-1'));
    expect($this->asked)->toBe(2);

    $other = awsEditor(awsMember(role: 'editor-aws-2'));
    awsOn(fn () => $other->call('suggestSeoInWriter', null, 'press-1'));
    expect($this->asked)->toBe(3);
});

it('keeps a suggestion for its own website and language only', function (): void {
    awsFake();
    $editor = awsEditor($this->user);
    awsOn(fn () => $editor->call('suggestSeoInWriter', null, 'press-1'));
    $key = fn (int $site, string $locale): ?string => awsOn(function () use ($editor, $locale): ?string {
        $page = $editor->instance();
        $page->locale = $locale;

        return (new ReflectionMethod($page, 'seoPressKey'))->invoke($page, 'press-1');
    }, $site);

    expect(cache()->has((string) $key(1, 'vi')))->toBeTrue()
        ->and(cache()->has((string) $key(1, 'en')))->toBeFalse()
        ->and(cache()->has((string) $key(2, 'vi')))->toBeFalse();
});

it('asks about a draft of another time under a post\'s own steps, and keeps this kind when that draft is left', function (): void {
    Queue::fake();
    $panel = awsPanel($this->user, ['pair' => ['title' => AWS_TITLE, 'description' => AWS_DESCRIPTION], 'at' => 'abc']);
    awsOn(fn () => $panel->set('form.topic', 'Của bài này')->call('shut'));
    $other = awsPanel($this->user);
    awsOn(fn () => $other->call('choose', 'kind', 'guide')->set('form.topic', 'Của bài khác')->call('start', null)->assertSet('step', 'outline'));

    awsOn(fn () => $panel->call('open')->assertSet('asks', true));
    $panel->assertDontSeeHtml('data-aw-seo-pair="')->assertDontSee(__('entries.write_ai.seo_part'))->assertSee(__('entries.write_ai.step_outline_tip'));

    awsOn(fn () => $panel->call('startOver'));
    $panel->assertSet('seoOnly', true)->assertSet('form.topic', 'Của bài này')->assertSeeHtml('data-aw-seo-pair="abc"')->assertDontSee(__('entries.write_ai.step_outline_tip'));
});

it('leaves this kind when the draft of another time is gone on with', function (): void {
    Queue::fake();
    $panel = awsPanel($this->user);
    awsOn(fn () => $panel->call('shut'));
    $other = awsPanel($this->user);
    awsOn(fn () => $other->call('choose', 'kind', 'guide')->set('form.topic', 'Của bài khác')->call('start', null)->assertSet('step', 'outline'));

    awsOn(fn () => $panel->call('open')->assertSet('asks', true)->call('resumeDraft'));
    $panel->assertSet('seoOnly', false)->assertSet('step', 'outline')->assertDontSeeHtml('data-aw-seo-only');
    expect(awsMain($panel))->toBe('');
});

it('says nothing of a new outline over a draft in this kind', function (): void {
    Queue::fake();
    $first = awsPanel($this->user);
    awsOn(fn () => $first->set('form.topic', 'Chọn thép làm nhà xưởng')->call('choose', 'kind', 'guide')->call('start', null)->assertSet('step', 'outline'));

    $panel = awsOn(fn (): Testable => Livewire::actingAs($this->user)
        ->test(AiPostWriter::class, ['ulid' => null, 'locale' => 'vi', 'title' => 'Chọn thép', 'category' => null, 'filled' => [], 'seo' => ['why' => null, 'pair' => null, 'at' => null, 'saw' => '']])
        ->call('open')->call('startOver'));
    $panel->assertSeeHtml('data-aw-card="waiting_brief"');
    awsOn(fn () => $panel->call('choose', 'kind', 'seo'));
    $panel->assertSet('seoOnly', true)->assertDontSeeHtml('data-aw-card=')->assertDontSee(__('entries.write_ai.card_waiting_brief_text'));
});

it('says once that no word is left, beside the suggestion too', function (array $seo): void {
    aiWordsPlan(0);
    $panel = awsPanel($this->user, $seo);
    $seen = strip_tags($panel->html());

    $panel->assertSeeHtml('data-aw-card="out"');
    expect($seen)->not->toContain(AiSeoRun::short(0));

    // words that are only too few have no card: the row of the button says it
    aiWordsPlan(30);
    $few = awsPanel($this->user, $seo);
    $few->assertDontSeeHtml('data-aw-card="out"');
    expect(strip_tags($few->html()))->toContain(AiSeoRun::short(30));
    // the button that asks, on its own or beside the suggestion that waits, is on again for a press with a lost answer
    $few->assertSeeHtml('x-bind:disabled="'.e("seoPress === ''").'"');
})->with(['no suggestion' => [[]], 'one that waits' => [['pair' => ['title' => 'Thép', 'description' => AWS_DESCRIPTION], 'at' => 'abc', 'saw' => '']]]);

it('refuses both with the reason while the post takes no edit, asking and charging nothing', function (string $case): void {
    awsFake();
    $author = awsMember(['entries.view', 'entries.create', 'entries.edit.any', 'entries.submit'], 'author-aws');
    $editor = awsEditor($author);
    awsOn(fn () => $editor->call('suggestSeoInWriter', null, 'press-1'));
    $lost = awsOn(fn (): Testable => Livewire::actingAs($author)->test(Editor::class, ['type' => 'post', 'ulid' => $editor->get('ulid')])->call('openWriter'));
    [$charged, $at, $saw, $pair] = [awsUsed(), awsHanded($editor)['at'], awsHanded($editor)['saw'], $editor->get('seoProposal')];
    expect($charged)->toBeGreaterThan(0);

    $why = awsOn(function () use ($case, $editor, $author): string {
        $post = Entry::query()->where('ulid', $editor->get('ulid'))->firstOrFail();
        if ($case === 'scheduled') {
            $post->forceFill(['status' => 'scheduled', 'published_at' => now()->addDay(), 'scheduled_by' => $author->id])->save();

            return __('entries.err_approved_later');
        }
        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        $category->translations()->create(['locale' => 'vi', 'name' => 'Tin tức', 'slug' => 'tin-tuc']);
        ContentSection::query()->create(['key' => 'posts', 'label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $category->id, 'permission_prefix' => 'entries', 'sort_order' => 1]);
        $post->assignCategories([$category->id]);
        $post->forceFill(['status' => 'published', 'published_at' => now()->subDay()])->save();
        $post->translations()->update(['status' => 'published']);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
        $post = $post->fresh();
        $change = app(SaveEntryDraft::class)->handle($post, $author, 'vi', ['title' => 'Tên chờ duyệt']);
        app(ApplyEntryDraftTransition::class)->handle($post, 'vi', $author, 'submit', $change->version());

        return __('entries.change_err_change_locked');
    });

    awsOn(fn () => $editor->call('acceptSeoInWriter', $saw))->assertReturned(['ok' => false, 'said' => $why]);
    $editor->assertSet('seoTitle', '')->assertSet('seoDescription', '');
    awsOn(fn () => $editor->call('suggestSeoInWriter', $at))->assertReturned(['ok' => false, 'said' => $why]);
    // the suggestion kept for a press whose answer was lost is not shown over such a post either
    awsOn(fn () => $lost->call('suggestSeoInWriter', null, 'press-1'))->assertReturned(['ok' => false, 'said' => $why])->assertSet('seoProposal', null);
    expect($this->asked)->toBe(1)->and(awsUsed())->toBe($charged)->and($editor->get('seoProposal'))->toBe($pair);
})->with(['scheduled', 'a change under review']);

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
