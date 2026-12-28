<?php

declare(strict_types=1);

use App\Modules\Admin\Jobs\LearnSiteVoice;
use App\Modules\Admin\Livewire\Settings\AiVoice;
use App\Modules\Admin\Navigation\SettingsMenu;
use App\Modules\Admin\Support\Ai\AiQuotaBook;
use App\Modules\Admin\Support\Ai\AiSiteVoice;
use App\Modules\Admin\Support\Ai\AiVoiceRuns;
use App\Modules\Admin\Support\Ai\AiVoiceSamples;
use App\Modules\Admin\Support\Ai\AiVoiceScreen;
use App\Modules\Admin\Support\NotificationLink;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Models\SiteNotification;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Ai\Writing\VoiceManner;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteSetting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

/*
 * «Cài đặt › Văn phong thương hiệu»: who finds it, what it shows in each state, that a change by somebody else is never
 * written over in silence, and that no title reaches a member who may not see that post in the admin.
 */

const SVS_PAGE = 'http://a.test/admin/settings/ai-voice';

/** @param  list<string>  $can */
function svsMember(array $can = ['settings.manage', 'entries.view'], string $role = 'manager-svs'): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, $role, $can));
    app(TeamContext::class)->forget();

    return $user->fresh();
}

/** One request in website $site, of $user when given; nothing is kept after it. */
function svsOn(Closure $do, ?User $user = null, int $site = 1): mixed
{
    try {
        return app(Tenancy::class)->enter($site, static function () use ($do, $user): mixed {
            $user === null ? auth()->logout() : test()->actingAs($user);

            return $do();
        });
    } finally {
        auth()->logout();
        app(TeamContext::class)->forget();
        app()->forgetScopedInstances();
    }
}

/** The screen, open for $user. @param  Closure(Testable): mixed  $do */
function svsScreen(User $user, Closure $do): mixed
{
    return svsOn(static fn (): mixed => $do(Livewire::test(AiVoice::class)), $user);
}

/** @param  array<string, mixed>  $entry */
function svsPost(string $title, int $words = 700, array $entry = [], int $site = 1): string
{
    static $at = 0;
    $at++;

    return svsOn(static function () use ($title, $words, $entry, $at): string {
        $post = Entry::query()->create(['type' => 'post', 'status' => 'published', 'published_at' => now()->subYear()->addMinutes($at), 'meta' => [], ...$entry]);
        $post->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => 'bai-'.Str::lower((string) Str::ulid()), 'status' => 'published',
            'body' => ['blocks' => [['type' => 'richtext', 'props' => ['paragraphs' => [trim(str_repeat('chữ ', $words))]]]]]]);

        return $post->ulid;
    }, site: $site);
}

/** Store the row from inside a request, as another member's save does. @param  array<string, mixed>  $with */
function svsPut(array $with): void
{
    SiteSetting::query()->updateOrCreate(['group_name' => AiSiteVoice::GROUP, 'key' => AiSiteVoice::KEY],
        ['value' => ['on' => true, 'notes' => [], 'from' => [], 'made_at' => null, 'made_by' => null, ...$with]]);
}

/** @param  array<string, mixed>  $with */
function svsStore(array $with): void
{
    svsOn(static fn () => svsPut($with));
}

/** @return array<string, mixed>|null */
function svsRow(): ?array
{
    $value = DB::connection('pgsql_admin')->table('site_settings')->where(['site_id' => 1, 'group_name' => AiSiteVoice::GROUP, 'key' => AiSiteVoice::KEY])->value('value');

    return $value === null ? null : (array) json_decode((string) $value, true);
}

/** The row as the request under way sees it, its own changes included. @return array<array-key, mixed>|null */
function svsNow(): ?array
{
    return app(AiSiteVoice::class)->stored();
}

/** @return array{at: string, posts: int, manner: list<string>} */
function svsLearned(): array
{
    return ['at' => '2026-01-02T03:04:05+00:00', 'posts' => 2, 'manner' => [VoiceManner::ListsOften->value]];
}

/** @param  list<string>  $posts @return array<string, mixed> */
function svsRun(array $posts, string $state = 'learning', string $reason = ''): array
{
    return ['id' => (string) Str::ulid(), 'state' => $state, 'at' => now()->toIso8601String(), 'by' => 1, 'posts' => $posts, 'reason' => $reason, 'post' => ''];
}

function svsUseUpTheDay(): void
{
    foreach (range(1, AiVoiceRuns::A_DAY) as $ignored) {
        RateLimiter::increment('ai-voice-learn:1:'.CarbonImmutable::now(AiQuotaBook::TIMEZONE)->toDateString(), 172_800);
    }
}

/** Put the post into a category of a section that only $prefix's rights open. */
function svsCloseIn(string $ulid, string $prefix = 'forms'): void
{
    svsOn(function () use ($ulid, $prefix): void {
        $category = Taxonomy::query()->create(['ulid' => (string) Str::ulid(), 'vocabulary' => 'post_cat', 'position' => 0]);
        ContentSection::query()->create(['key' => 'svs-hidden', 'label' => 'Mục kín', 'entry_type' => 'post', 'taxonomy_id' => $category->id, 'permission_prefix' => $prefix, 'sort_order' => 2]);
        Entry::query()->where('ulid', $ulid)->firstOrFail()->assignCategories([$category->id]);
    });
}

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    resetAiLedger();
    DB::connection('pgsql_admin')->statement('truncate site_notifications, audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    cache()->flush();
    app()->setLocale('vi');
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key', 'bs-ai.write_post.enabled' => true, 'bs-ai.learn_voice.enabled' => true]);
    aiWordsPlan(10_000);
    DB::connection('pgsql_admin')->table('site_features')->upsert(
        [['site_id' => 1, 'feature_key' => 'ai.write_post', 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]],
        ['site_id', 'feature_key'], ['value', 'updated_at'],
    );
    app()->forgetScopedInstances();
    Queue::fake();
    $this->user = svsMember();
});

afterEach(function (): void {
    Livewire::flushState();
});

it('opens for a member who manages the settings, and for nobody else', function (): void {
    $this->actingAs($this->user)->get(SVS_PAGE)->assertOk()->assertSee('Website chưa có văn phong riêng')->assertSee('data-set-item="ai-voice"', false);
    $this->actingAs(svsMember(['entries.view'], 'writer-svs'))->get(SVS_PAGE)->assertForbidden();
});

it('lists the page only while the website may have AI write, or while it is open', function (): void {
    $keys = fn (string $active = ''): array => svsOn(fn (): array => array_column(array_merge(...array_column(SettingsMenu::groups($active), 'items')), 'key'), $this->user);
    $found = fn (): array => svsOn(fn (): array => array_column(SettingsMenu::sections(), 'key'), $this->user);
    expect($keys())->toContain('ai-voice')->and($found())->toContain('ai-voice');

    config(['bs-ai.write_post.enabled' => false]);
    expect($keys())->not->toContain('ai-voice')->and($found())->not->toContain('ai-voice')->and($keys('ai-voice'))->toContain('ai-voice');

    config(['bs-ai.write_post.enabled' => true]);
    DB::connection('pgsql_admin')->table('site_features')->where(['site_id' => 1, 'feature_key' => 'ai.write_post'])->update(['value' => 'false']);
    cache()->flush();
    expect($keys())->not->toContain('ai-voice');
});

it('asks nothing of the database for the menu while the writer is switched off', function (): void {
    config(['bs-ai.write_post.enabled' => false]);
    $sql = svsOn(function (): array {
        DB::enableQueryLog();
        SettingsMenu::sections();
        $sql = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return $sql;
    }, $this->user);
    expect(implode("\n", $sql))->not->toContain('site_features')->not->toContain('site_settings');
});

it('is not there without the writer, unless something is stored: that can only be deleted', function (): void {
    config(['bs-ai.write_post.enabled' => false]);
    $this->actingAs($this->user)->get(SVS_PAGE)->assertNotFound();

    $post = svsPost('Bài một');
    svsStore(['notes' => ['Câu ngắn.'], 'from' => [$post]]);
    svsScreen($this->user, function (Testable $lw) use ($post): void {
        $lw->assertSee('Trợ lý viết bài chưa được bật cho hệ thống')->assertSee('Câu ngắn.')->assertSee('Xóa văn phong')
            ->assertDontSeeHtml('id="sv-note"')->assertDontSeeHtml('id="sv-relearn"')->assertDontSeeHtml('data-sv-drop="');
        $lw->call('toggle')->assertSet('on', true);
        $lw->call('addNote', 'Thêm.')->assertReturned(false);
        $lw->call('removeNote', AiVoice::noteKey('Câu ngắn.'))->assertSet('notes', ['Câu ngắn.']);
        $lw->call('removeSource', $post)->assertSet('sources', [$post]);
        $lw->call('posts')->assertReturned(['posts' => [], 'more' => false, 'full' => false, 'none' => false]);
        expect($lw->instance()->save())->toBeFalse()->and($lw->instance()->usePosts([$post]))->toContain('Trợ lý viết bài');
        $lw->call('delete')->assertReturned(true)->assertSee('Đã xóa văn phong')->assertDontSeeHtml('id="sv-start"');
    });
    expect(svsRow())->toBeNull();
    Queue::assertNothingPushed();
});

it('shows each state with its sentence', function (Closure $row, string $state, string $sentence): void {
    $post = svsPost('Bài một');
    svsStore($row($post));
    svsScreen($this->user, function (Testable $lw) use ($state, $sentence): void {
        $lw->assertSeeHtml('data-sv-message="'.$state.'"')->assertSee($sentence);
        $state === 'learning' ? $lw->assertSeeHtml('wire:poll.3s.visible')->assertSee('Dừng') : $lw->assertDontSeeHtml('wire:poll');
    });
})->with([
    'by notes' => [fn (string $post): array => ['notes' => ['Câu ngắn.']], 'on', 'AI đang viết theo 1 ghi chú ở dưới.'],
    'learned' => [fn (string $post): array => ['from' => [$post], 'learned' => svsLearned()], 'on', 'Đã học từ 2 bài · cập nhật'],
    'off' => [fn (string $post): array => ['on' => false, 'from' => [$post], 'learned' => svsLearned()], 'off', 'Đang tắt: AI viết theo giọng mặc định.'],
    'learning' => [fn (string $post): array => ['from' => [$post], 'run' => svsRun([$post])], 'learning', 'Đang học từ 1 bài…'],
    'failed' => [fn (string $post): array => ['from' => [$post], 'run' => svsRun([$post], 'failed', 'answer')], 'failed', 'AI chưa nhận ra giọng văn từ các bài này.'],
]);

it('starts from the two ways in, and says nothing while there is nothing to say', function (): void {
    svsScreen($this->user, function (Testable $lw): void {
        $lw->assertSee('Chọn bài nguồn')->assertDontSeeHtml('id="sv-note"')->assertDontSeeHtml('data-sv-message');
        $lw->call('write')->assertSeeHtml('id="sv-note"')->assertDontSeeHtml('data-sv-message')->assertSee('0/10 ghi chú')->assertSet('on', true);
    });
});

it('offers the stored source posts of a website without a manner to the picker', function (): void {
    [$long, $short] = [svsPost('Bài dài'), svsPost('Bài ngắn', 100)];
    svsStore(['from' => [$long, $short]]);
    svsScreen($this->user, fn (Testable $lw) => $lw->assertSeeHtml('id="sv-start"')->assertSeeHtml('data-chosen="'.e(json_encode([$long])).'"'));
});

it('adds a note once, up to ten, and removes the one named', function (): void {
    svsStore(['notes' => ['Câu ngắn.']]);
    svsScreen($this->user, function (Testable $lw): void {
        $lw->call('addNote', '  Xưng «chúng tôi».  ')->assertReturned(true)->assertSet('notes', ['Câu ngắn.', 'Xưng «chúng tôi».'])->assertSee('2/10 ghi chú');
        foreach (['Câu ngắn.', '   ', ''] as $nothing) {
            $lw->call('addNote', $nothing)->assertReturned(false)->assertCount('notes', 2)->assertSet('noteError', '');
        }
        $lw->call('addNote', str_repeat('ă', 121))->assertReturned(false)->assertSee('Mỗi ghi chú tối đa 120 ký tự')->assertCount('notes', 2);
        foreach (range(1, 8) as $i) {
            $lw->call('addNote', 'Ghi chú '.str_repeat('a', $i))->assertReturned(true);
        }
        $lw->call('addNote', 'Một cái nữa')->assertReturned(false)->assertSee('Tối đa 10 ghi chú')->assertCount('notes', 10);
        $lw->call('removeNote', AiVoice::noteKey('Câu ngắn.'))->assertCount('notes', 9)->assertDontSee('Câu ngắn.');
    });
    expect(svsRow()['notes'])->toBe(['Câu ngắn.']);
});

it('keeps everything typed when the save is refused, and says why at the notes', function (): void {
    svsScreen($this->user, function (Testable $lw): void {
        $lw->call('write')->call('addNote', 'Câu ngắn.')->call('addNote', 'Gọi 0912345678')->call('toggle');
        $lw->call('save')->assertReturned(false)->assertSet('notes', ['Câu ngắn.', 'Gọi 0912345678'])->assertSet('on', false)
            ->assertSeeHtml('id="sv-note-err"')->assertSee('Ghi chú này không lưu được')->assertSeeHtml('aria-invalid="true"');
        expect(svsNow())->toBeNull();
        $lw->call('removeNote', AiVoice::noteKey('Gọi 0912345678'))->call('save')->assertReturned(true)->assertSee('Đã lưu văn phong.');
    });
    expect(svsRow())->toMatchArray(['on' => false, 'notes' => ['Câu ngắn.']]);
});

it('counts a note still being typed as a change, and takes it along with a save', function (): void {
    svsStore(['notes' => ['Câu ngắn.']]);
    svsScreen($this->user, function (Testable $lw): void {
        $lw->set('draft', '   ')->assertViewHas('changes', 0)->set('draft', 'Xưng «chúng tôi».')->assertViewHas('changes', 1);
        $lw->call('save')->assertReturned(true)->assertSet('draft', '')->assertViewHas('changes', 0);
        expect(svsNow()['notes'])->toBe(['Câu ngắn.', 'Xưng «chúng tôi».']);

        // one the form cannot take holds the save, and stays in the field
        $lw->set('draft', $long = str_repeat('ă', 121))->call('toggle')->call('save')->assertReturned(false)
            ->assertSee('Mỗi ghi chú tối đa 120 ký tự')->assertSet('draft', $long);
        expect(svsNow()['on'])->toBeTrue();

        // one that is there already adds nothing
        $lw->set('draft', 'Câu ngắn.')->call('save')->assertReturned(true)->assertSet('draft', '')->assertCount('notes', 2);
        $lw->set('draft', 'Nữa.')->call('resetChanges')->assertSet('draft', '')->assertViewHas('changes', 0);
        $lw->set('draft', 'Nữa rồi')->call('addNote', 'Nữa.')->assertReturned(true)->assertSet('draft', 'Nữa rồi')->call('resetChanges');
        $lw->set('draft', 'Nữa.')->call('addNote', 'Nữa.')->assertReturned(true)->assertSet('draft', '')->assertViewHas('changes', 1);
    });
    expect(svsRow())->toMatchArray(['on' => false, 'notes' => ['Câu ngắn.', 'Xưng «chúng tôi».']]);
});

it('switches the voice on with a learning where nothing could be followed yet, and only there', function (array $row, bool $on): void {
    $post = svsPost('Bài một');
    svsStore(['on' => false, ...$row]);
    svsScreen($this->user, function (Testable $lw) use ($post, $on): void {
        $lw->call('usePosts', [$post])->assertReturned('')->assertSet('on', $on);
    });
    expect(svsRow()['on'])->toBe($on);
})->with(['nothing yet' => [['notes' => []], true], 'notes, switched off' => [['notes' => ['Câu ngắn.']], false]]);

it('says to a member who may not see posts that this is why there are none', function (): void {
    $post = svsPost('Bài một');
    svsStore(['from' => [$post], 'learned' => svsLearned()]);
    $only = svsMember(['settings.manage'], 'settings-svs');
    svsScreen($only, function (Testable $lw): void {
        $lw->assertSee('Bạn chưa có quyền xem bài viết nên không mở được bài này.')->assertDontSee('Bài một')
            ->assertDontSee('không còn dùng được')->assertDontSee('Không còn dùng được')->assertDontSee('mục bạn không mở được')
            ->assertSee('Cần quyền xem bài viết để chọn bài nguồn')->assertDontSee('Chưa có bài nào đủ dài để học')->assertDontSee('Chọn ít nhất một bài nguồn');
        foreach (['', 'Bài'] as $words) {
            $lw->call('posts', $words)->assertReturned(['posts' => [], 'more' => false, 'full' => false, 'none' => true]);
        }
    });
    svsScreen($this->user, fn (Testable $lw) => $lw->assertSee('Chưa có bài nào đủ dài để học')->assertDontSee('Cần quyền xem bài viết để chọn bài nguồn'));
});

it('takes a source out as an unsaved change, and says when five are chosen', function (): void {
    $posts = array_map(static fn (int $i): string => svsPost('Bài số '.$i), range(1, 5));
    svsStore(['from' => $posts, 'learned' => svsLearned()]);
    svsScreen($this->user, function (Testable $lw) use ($posts): void {
        $lw->assertSee('5/5 bài')->assertSeeHtml('id="sv-src-full"')->assertSee('700 chữ · đăng');
        $lw->call('removeSource', $posts[0])->assertSee('4/5 bài')->assertDontSee('Bài số 1')->assertDontSeeHtml('id="sv-src-full"')->assertViewHas('changes', 1);
        expect(svsNow()['from'])->toBe($posts);
        $lw->call('save')->assertReturned(true)->assertViewHas('changes', 0);
    });
    expect(svsRow()['from'])->toBe(array_slice($posts, 1));
});

it('learns again at once from the posts still usable, leaving the notes unsaved', function (): void {
    [$one, $gone] = [svsPost('Bài một'), svsPost('Bài gỡ', entry: ['status' => 'draft'])];
    svsStore(['notes' => ['Câu ngắn.'], 'from' => [$one, $gone], 'learned' => svsLearned()]);
    svsScreen($this->user, function (Testable $lw) use ($one): void {
        $lw->call('addNote', 'Xưng «chúng tôi».')->call('relearn')->assertReturned(true)->assertSet('sources', [$one])
            ->assertViewHas('changes', 1)->assertSet('notes', ['Câu ngắn.', 'Xưng «chúng tôi».'])->assertSee('Đang học lại từ 1 bài…');
        $lw->call('relearn')->assertReturned(false)->assertSee('Website đang học văn phong rồi.');
    });
    expect(svsRow())->toMatchArray(['from' => [$one], 'notes' => ['Câu ngắn.']]);
    Queue::assertPushed(LearnSiteVoice::class, 1);
});

it('locks «Học lại» with its reason, and the method refuses too', function (Closure $given, string $why): void {
    $row = $given(svsPost('Bài một'), svsPost('Bài gỡ', entry: ['status' => 'draft']));
    svsStore($row);
    svsScreen($this->user, function (Testable $lw) use ($why): void {
        expect($lw->html())->toMatch('/<button(?=[^>]*id="sv-relearn")(?=[^>]*aria-describedby="sv-why")[^>]*aria-disabled="true"/');
        $lw->assertSee($why)->call('relearn')->assertReturned(false)->assertSee($why);
    });
    Queue::assertNothingPushed();
})->with([
    'nothing usable' => [fn (string $one, string $gone): array => ['notes' => ['Câu ngắn.'], 'from' => [$gone]], 'Chọn ít nhất một bài nguồn để học.'],
    'learning' => [fn (string $one, string $gone): array => ['from' => [$one], 'run' => svsRun([$one])], 'Website đang học văn phong rồi.'],
    'day used' => [function (string $one, string $gone): array {
        svsUseUpTheDay();

        return ['from' => [$one], 'learned' => svsLearned()];
    }, 'Hôm nay đã học đủ 5 lần, mức tối đa mỗi ngày. Ngày mai bấm Học lại được tiếp.'],
]);

it('says that no learning is left today in the same words above and below', function (string $locale): void {
    svsStore(['from' => [svsPost('Bài một')], 'learned' => svsLearned()]);
    svsUseUpTheDay();
    app()->setLocale($locale);
    svsOn(function (): void {
        expect(app(AiVoiceScreen::class)->state()['message'])->toContain(AiVoiceScreen::sentence('day_used'))->not->toContain(':');
    }, $this->user);
})->with(['vi', 'en', 'ja', 'zh']);

it('learns from the posts of the picker at once', function (): void {
    [$one, $two] = [svsPost('Bài một'), svsPost('Bài hai')];
    svsScreen($this->user, function (Testable $lw) use ($one, $two): void {
        $lw->call('usePosts', [$two, $one])->assertReturned('')->assertSet('sources', [$two, $one])->assertViewHas('changes', 0)->assertSeeHtml('data-sv-message="learning"');
    });
    expect(svsRow())->toMatchArray(['on' => true, 'from' => [$two, $one]]);
});

it('only puts the posts of the picker on the form while none can be learned from', function (Closure $given, string $told): void {
    [$one, $two] = [svsPost('Bài một'), svsPost('Bài hai')];
    svsStore($given($one));
    svsScreen($this->user, function (Testable $lw) use ($one, $two, $told): void {
        $lw->call('usePosts', [$two])->assertReturned('')->assertSet('sources', [$two])->assertSee('Bài hai')->assertViewHas('changes', 2)->assertSee($told);
        expect(svsNow()['from'])->toBe([$one]);
        $lw->call('save')->assertReturned(true);
    });
    expect(svsRow()['from'])->toBe([$two]);
    Queue::assertNothingPushed();
})->with([
    'day used' => [function (string $one): array {
        svsUseUpTheDay();

        return ['from' => [$one], 'learned' => svsLearned()];
    }, 'vì hôm nay đã hết lượt'],
    'another learning' => [fn (string $one): array => ['from' => [$one], 'run' => svsRun([$one])], 'vì đang có một lượt học khác'],
]);

it('takes no post of another website, no short, closed or made-up one, with a start left or without', function (bool $left): void {
    $foreign = svsPost('Bài nhà khác', site: 2);
    $short = svsPost('Bài ngắn', 599);
    $closed = svsPost('Bài mật');
    svsCloseIn($closed);
    if (! $left) {
        svsUseUpTheDay();
    }
    svsScreen($this->user, function (Testable $lw) use ($foreign, $short, $closed): void {
        foreach ([[$foreign], [$closed], [$short], [(string) Str::ulid()], ["' or 1=1"], [['x']], [], array_map(static fn (): string => (string) Str::ulid(), range(1, 6))] as $posts) {
            expect($lw->call('usePosts', $posts)->effects['returns'][0])->toBeString()->not->toBe('');
            $lw->assertSet('sources', [])->assertDontSee('Bài mật')->assertDontSee('Bài nhà khác');
        }
    });
    expect(svsRow())->toBeNull();
    Queue::assertNothingPushed();
})->with(['a start left' => true, 'none left' => false]);

it('lets the browser set none of what the form holds', function (string $property, mixed $value): void {
    svsScreen($this->user, function (Testable $lw) use ($property, $value): void {
        expect(fn () => $lw->set($property, $value))->toThrow(Exception::class, 'locked property');
    });
})->with([['sources', ['x']], ['notes', ['x']], ['saved', []], ['on', false], ['writing', true]]);

it('says why a source is no longer usable, with its title for a member who sees that post', function (): void {
    [$draft, $deleted, $closed, $foreign] = [svsPost('Bài đã gỡ', entry: ['status' => 'draft']), svsPost('Bài đã xóa'), svsPost('Bài mật'), svsPost('Bài nhà khác', site: 2)];
    svsOn(fn () => Entry::query()->where('ulid', $deleted)->firstOrFail()->delete());
    svsCloseIn($closed);
    svsStore(['from' => [$draft, $deleted, $closed, $foreign], 'learned' => svsLearned()]);
    $read = fn (User $user): array => array_map(static fn (array $post): array => [$post['gone'], $post['title']], svsOn(fn (): array => app(AiVoiceScreen::class)->state()['sources'], $user));

    expect($read($this->user))->toBe([['taken_off', 'Bài đã gỡ'], ['deleted', ''], ['closed', ''], ['deleted', '']])
        ->and($read(svsMember(['settings.manage', 'entries.view', 'entries.delete.any'], 'remover-svs')))->toBe([['taken_off', 'Bài đã gỡ'], ['deleted', 'Bài đã xóa'], ['closed', ''], ['deleted', '']])
        ->and($read(svsMember(['settings.manage', 'entries.view', 'forms.view'], 'reader-svs'))[2])->toBe(['', 'Bài mật'])
        ->and($read(svsMember(['settings.manage'], 'settings-svs')))->toBe(array_fill(0, 4, ['unseen', '']));

    // who may remove only their own posts sees only those in the Trash
    $own = svsMember(['settings.manage', 'entries.view', 'entries.delete.own'], 'author-svs');
    expect($read($own)[1])->toBe(['deleted', '']);
    DB::connection('pgsql_admin')->table('entries')->where('ulid', $deleted)->update(['author_id' => $own->id]);
    expect($read($own)[1])->toBe(['deleted', 'Bài đã xóa']);
});

it('gives a member limited to some categories no title outside them', function (): void {
    $draft = svsPost('Bài mục khác', entry: ['status' => 'draft']);
    svsStore(['from' => [$draft], 'learned' => svsLearned()]);
    $mine = svsOn(fn (): int => Taxonomy::query()->create(['ulid' => (string) Str::ulid(), 'vocabulary' => 'post_cat', 'position' => 0])->id);
    DB::connection('pgsql_admin')->table('member_category_scopes')->insert(['site_id' => 1, 'user_id' => $this->user->id, 'taxonomy_id' => $mine]);
    expect(svsOn(fn (): array => app(AiVoiceScreen::class)->state()['sources'][0], $this->user))->toMatchArray(['gone' => 'closed', 'title' => '', 'words' => 0]);
});

it('keeps the title of a post closed to the member off the page and out of its snapshot', function (): void {
    $closed = svsPost('Bài mật');
    $id = svsOn(fn (): int => Entry::query()->where('ulid', $closed)->firstOrFail()->id);
    svsCloseIn($closed);
    svsStore(['from' => [$closed], 'learned' => svsLearned()]);
    svsScreen($this->user, function (Testable $lw) use ($closed, $id): void {
        $lw->assertSee('Một bài nguồn')->assertSee('Đã chuyển sang mục bạn không mở được')->assertSee('1 bài không còn dùng được. Bỏ bài đó ra và chọn bài khác.')
            ->assertDontSee('Bài mật');
        expect(json_encode($lw->snapshot, JSON_UNESCAPED_UNICODE))->not->toContain('Bài mật')->toContain($closed)->not->toContain('"id":'.$id);
        $lw->call('posts', 'mật')->assertReturned(['posts' => [], 'more' => false, 'full' => false, 'none' => false]);
        $lw->call('removeSource', $closed)->assertDontSee('Một bài nguồn');
    });
});

it('goes through the whole list step by step, posts of one moment too, each once', function (): void {
    $at = now()->subDay()->startOfSecond();
    $posts = array_map(static fn (int $i): string => svsPost('Chọn thép '.$i, 5, ['published_at' => $i % 3 === 0 ? null : $at]), range(1, 30));
    svsScreen($this->user, function (Testable $lw) use ($posts): void {
        [$seen, $after] = [[], ''];
        foreach ([AiVoiceSamples::FOUND, AiVoiceSamples::FOUND, 6] as $step => $many) {
            $got = $lw->call('posts', 'thép', $after, count($seen))->effects['returns'][0];
            expect($got['posts'])->toHaveCount($many)->and($got['more'])->toBe($step < 2);
            $seen = [...$seen, ...array_column($got['posts'], 'ulid')];
            $after = (string) end($seen);
        }
        expect(array_unique($seen))->toHaveCount(30)->and(array_diff($posts, $seen))->toBe([]);
        // where nothing goes on from: made up, or no post one may learn from any more
        foreach ([(string) Str::ulid(), 'x'] as $unknown) {
            expect($lw->call('posts', '', $unknown, 12)->effects['returns'][0])->toBe(['posts' => [], 'more' => false, 'full' => false, 'none' => false]);
        }
        Entry::query()->where('ulid', $seen[11])->firstOrFail()->update(['status' => 'draft']);
        expect($lw->call('posts', '', $seen[11], 12)->effects['returns'][0]['posts'])->toBe([]);
    });
});

it('goes on from no post of another website', function (): void {
    svsPost('Bài cũ');
    $foreign = svsPost('Bài nhà khác', site: 2);
    svsScreen($this->user, fn (Testable $lw) => expect($lw->call('posts', '', $foreign, 12)->effects['returns'][0]['posts'])->toBe([]));
});

it('lists sixty posts at most, then says to search', function (): void {
    array_map(static fn (int $i): string => svsPost('Bài '.$i, 5), range(1, 14));
    svsScreen($this->user, function (Testable $lw): void {
        $last = $lw->call('posts', '', '', AiVoice::LISTED - AiVoiceSamples::FOUND)->effects['returns'][0];
        expect($last)->toMatchArray(['more' => false, 'full' => true, 'none' => false])->and($last['posts'])->toHaveCount(AiVoiceSamples::FOUND);
        $lw->call('posts', '', $last['posts'][11]['ulid'], AiVoice::LISTED)->assertReturned(['posts' => [], 'more' => false, 'full' => true, 'none' => false]);
    });
});

it('says that no post is long enough only once every post was seen', function (): void {
    svsScreen($this->user, fn (Testable $lw) => expect($lw->call('posts')->effects['returns'][0]['none'])->toBeTrue());
    array_map(static fn (int $i): string => svsPost('Bài '.$i, 5), range(1, 13));
    svsScreen($this->user, function (Testable $lw): void {
        $first = $lw->call('posts')->effects['returns'][0];
        expect($first['none'])->toBeFalse()->and($first['more'])->toBeTrue();
        $after = $first['posts'][11]['ulid'];
        expect($lw->call('posts', '', $after, 12, false)->effects['returns'][0]['none'])->toBeTrue()
            ->and($lw->call('posts', '', $after, 12, true)->effects['returns'][0]['none'])->toBeFalse()
            ->and($lw->call('posts', 'không có')->effects['returns'][0]['none'])->toBeFalse();
    });
});

it('stops the learning on the screen, and no newer one', function (): void {
    $post = svsPost('Bài một');
    $run = svsRun([$post]);
    svsStore(['notes' => ['Câu ngắn.'], 'from' => [$post], 'run' => $run]);
    svsScreen($this->user, function (Testable $lw) use ($run): void {
        $lw->call('stop', (string) Str::ulid());
        expect(svsNow())->toHaveKey('run');
        $lw->call('addNote', 'Xưng «chúng tôi».')->call('stop', $run['id'])->assertSee('Đã dừng học')->assertDontSeeHtml('wire:poll')->assertCount('notes', 2);
    });
    expect(svsRow())->not->toHaveKey('run');
});

it('follows a learning that ends meanwhile, and keeps the notes not saved yet', function (): void {
    $post = svsPost('Bài một');
    svsStore(['from' => [$post], 'run' => svsRun([$post])]);
    svsScreen($this->user, function (Testable $lw) use ($post): void {
        $lw->call('addNote', 'Câu ngắn.')->assertSeeHtml('wire:poll');
        svsPut(['from' => [$post], 'learned' => svsLearned()]);
        $lw->call('$refresh')->assertSee('Đã học từ 2 bài')->assertDontSeeHtml('wire:poll')->assertSet('notes', ['Câu ngắn.'])->assertViewHas('changes', 1);
    });
});

it('writes over nobody\'s change in silence, and loses none', function (): void {
    [$one, $two] = [svsPost('Bài một'), svsPost('Bài hai')];
    svsStore(['notes' => ['Câu ngắn.'], 'from' => [$one], 'learned' => svsLearned()]);
    svsScreen($this->user, function (Testable $lw) use ($one, $two): void {
        // the other changed what this form did not: both are kept
        $lw->call('addNote', 'Của tôi.');
        svsPut(['on' => false, 'notes' => ['Câu ngắn.'], 'from' => [$one, $two], 'learned' => svsLearned()]);
        $lw->call('save')->assertReturned(true);
        expect(svsNow())->toMatchArray(['on' => false, 'notes' => ['Câu ngắn.', 'Của tôi.'], 'from' => [$one, $two]]);
    });
    svsScreen($this->user, function (Testable $lw) use ($one): void {
        // the other changed the same part: refused once, with everything typed still there
        $lw->call('addNote', 'Của tôi nữa.');
        svsPut(['notes' => ['Của họ.'], 'from' => [$one], 'learned' => svsLearned()]);
        $lw->call('save')->assertReturned(false)->assertSee('Người khác vừa đổi văn phong này')->assertSet('notes', ['Câu ngắn.', 'Của tôi.', 'Của tôi nữa.']);
        expect(svsNow()['notes'])->toBe(['Của họ.']);
        $lw->call('save')->assertReturned(true);
        expect(svsNow()['notes'])->toBe(['Câu ngắn.', 'Của tôi.', 'Của tôi nữa.']);
    });
});

it('starts no learning over source posts somebody else has just chosen', function (): void {
    [$one, $two] = [svsPost('Bài một'), svsPost('Bài hai')];
    svsStore(['from' => [$one], 'learned' => svsLearned()]);
    svsScreen($this->user, function (Testable $lw) use ($one, $two): void {
        svsPut(['from' => [$two], 'learned' => svsLearned()]);
        $lw->call('relearn')->assertReturned(false)->assertSee('Người khác vừa đổi văn phong này')->assertSet('sources', [$two])->assertDontSee($one);
    });
    Queue::assertNothingPushed();
});

it('ends no learning in silence that somebody else has just started', function (string $act): void {
    $post = svsPost('Bài một');
    svsStore(['notes' => ['Câu ngắn.'], 'from' => [$post], 'learned' => svsLearned()]);
    svsScreen($this->user, function (Testable $lw) use ($act, $post): void {
        $lw->call('removeSource', $post);
        svsPut(['notes' => ['Câu ngắn.'], 'from' => [$post], 'learned' => svsLearned(), 'run' => svsRun([$post])]);
        $lw->call($act)->assertReturned(false)->assertSee('Người khác vừa đổi văn phong này')->assertSee('Đang học lại từ 1 bài…');
        expect(svsNow())->toHaveKey('run');
        $lw->call($act)->assertReturned(true);   // told by now
        expect(svsNow() ?? [])->not->toHaveKey('run');
    });
})->with(['a save without the last post' => 'save', 'a delete' => 'delete']);

it('deletes no notes somebody else has just saved without saying so', function (): void {
    svsStore(['notes' => ['Câu ngắn.']]);
    svsScreen($this->user, function (Testable $lw): void {
        svsPut(['notes' => ['Câu ngắn.', 'Của họ.']]);
        $lw->call('delete')->assertReturned(false)->assertSee('Người khác vừa đổi văn phong này')->assertSee('Của họ.');
        $lw->call('delete')->assertReturned(true);
    });
    expect(svsRow())->toBeNull();
});

it('names a post too short only while the member may read it, and never in the snapshot', function (): void {
    $post = svsPost('Bài mật', 100);
    svsStore(['from' => [$post], 'learned' => svsLearned()]);
    svsScreen($this->user, function (Testable $lw): void {
        $lw->call('relearn')->assertReturned(false)->assertSee('bài «Bài mật» quá ngắn');
        expect(json_encode($lw->snapshot, JSON_UNESCAPED_UNICODE))->not->toContain('Bài mật');
        $lw->call('write')->assertSee('bài «Bài mật» quá ngắn');
        expect(app(AiVoiceScreen::class)->sentence('post_short'))->toContain('có bài nguồn quá ngắn');
    });
});

it('goes back to what is stored, and to the empty card after a delete', function (): void {
    svsStore(['notes' => ['Câu ngắn.']]);
    svsScreen($this->user, function (Testable $lw): void {
        $lw->call('addNote', 'Nữa.')->call('toggle')->assertViewHas('changes', 2)->call('resetChanges')->assertSet('notes', ['Câu ngắn.'])->assertSet('on', true)->assertViewHas('changes', 0);
        $lw->call('addNote', 'Nữa.')->call('delete')->assertReturned(true)->assertSee('Đã xóa văn phong')->assertSeeHtml('id="sv-start"')->assertSet('notes', [])->assertViewHas('changes', 0);
    });
    expect(svsRow())->toBeNull();
});

it('leads from the notice of a learning to this page, for who may open it', function (): void {
    $link = fn (User $user): ?array => svsOn(function (): ?array {
        $notice = new SiteNotification;
        $notice->forceFill(['kind' => 'system.ai_voice_learned', 'data' => []]);

        return NotificationLink::for($notice);
    }, $user);
    expect($link($this->user))->toBe(['url' => '/admin/settings/ai-voice', 'act' => 'Mở văn phong'])
        ->and($link(svsMember(['entries.view'], 'writer-svs')))->toBeNull();
});

it('refuses every act once the right is gone', function (string $method, array $with): void {
    svsStore(['notes' => ['Câu ngắn.']]);
    svsScreen($this->user, function (Testable $lw) use ($method, $with): void {
        $this->user->roles()->firstOrFail()->revokePermissionTo('settings.manage');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        auth()->setUser($this->user->fresh());
        $lw->call($method, ...$with)->assertForbidden();
    });
    expect(svsRow()['notes'])->toBe(['Câu ngắn.']);
    Queue::assertNothingPushed();
})->with([
    ['write', []], ['toggle', []], ['addNote', ['a']], ['removeNote', ['a']], ['removeSource', ['a']], ['save', []], ['resetChanges', []],
    ['relearn', []], ['usePosts', [[]]], ['stop', ['a']], ['delete', []], ['posts', []],
]);

it('reads the page in the same number of queries for one source and for five', function (): void {
    $posts = array_map(static fn (int $i): string => svsPost('Bài '.$i), range(1, 5));
    $gone = array_map(static fn (int $i): string => svsPost('Bài gỡ '.$i, entry: ['status' => 'draft']), range(1, 5));
    $count = function (array $from): int {
        svsStore(['from' => $from, 'learned' => svsLearned()]);
        $open = fn () => $this->actingAs($this->user)->get(SVS_PAGE)->assertOk();
        warmPlatformBrand();
        $open();
        warmPlatformBrand();

        return countQueries($open);
    };
    expect($count($posts))->toBe($count([$posts[0]]))
        ->and($count($gone))->toBe($count([$gone[0]]));
});
