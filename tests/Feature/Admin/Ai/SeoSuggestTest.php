<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Ai\AiQuotaBook;
use App\Modules\Admin\Support\Ai\AiSeoRun;
use App\Modules\Cms\Models\Entry;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiHold;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\AiUsageMeter;
use App\Modules\Shared\Ai\SeoPair;
use App\Modules\Shared\Ai\SeoPairAgent;
use App\Modules\Shared\Ai\SeoSource;
use App\Modules\Shared\Contracts\AiUsageBook;
use App\Modules\Shared\Contracts\SeoSuggester;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\StructuredTextResponse;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Livewire\on;

/*
 * «Gợi ý tiêu đề & mô tả» on the post and page editor: the AI reads the form, its pair is previewed and
 * goes into the two fields only when accepted; the words of the pair are charged, at most 45, and a call
 * that gives no pair charges nothing. The AI is faked (laravel/ai), never called.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy(); // tenant 1: sites 1 and 2
    $admin = DB::connection('pgsql_admin'); // tenant 2: site 3
    $admin->table('tenants')->insert(['ulid' => 'TENANT0000000000000000002', 'name' => 'T2', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('sites')->insert(['ulid' => 'SITEC000000000000000000001', 'tenant_id' => 2, 'code' => 'cccccc', 'name' => 'C', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('site_locales')->insert(['site_id' => 3, 'locale' => 'vi', 'is_default' => true, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    resetAiLedger();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    Cache::flush();
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key']);
    $this->asked = 0;
    $this->prompt = null;
    // outside the website's context: giving a role opens its own
    $this->member = ssgMember();
});

afterEach(function (): void {
    resetAiLedger();
});

const SSG_TITLE = 'Gia công CNC chính xác';
const SSG_DESCRIPTION = 'Nhận gia công chi tiết mẫu và sản xuất loạt theo bản vẽ, báo giá trong ngày.';

/** The AI answers $title and $description with the tokens it used; null: it does not answer. */
function ssgFake(?string $title = SSG_TITLE, string $description = SSG_DESCRIPTION): void
{
    $test = test();
    SeoPairAgent::fake(function (string $prompt) use ($title, $description, $test): StructuredTextResponse {
        $test->asked++;
        $test->prompt = json_decode($prompt, true);
        if ($title === null) {
            throw new RuntimeException('provider down');
        }
        $pair = ['title' => $title, 'description' => $description];

        return new StructuredTextResponse($pair, (string) json_encode($pair), new TextUsage(1500, 150), new Meta('anthropic', 'claude-haiku-4-5'));
    });
}

function ssgMember(string ...$permissions): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'ssg-'.Str::lower(Str::random(6)), $permissions !== [] ? $permissions : ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish']));

    return $user->fresh() ?? $user;
}

function ssgPage(User $by, string $html = '<h2>Năng lực xưởng</h2><p>Nhận chi tiết mẫu và sản xuất loạt.</p>'): Entry
{
    $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $by->id, 'meta' => []]);
    $page->translations()->create(['locale' => 'vi', 'title' => 'Gia công CNC', 'slug' => 'gia-cong-'.Str::lower(Str::random(6)), 'status' => 'draft', 'excerpt' => 'Từ mẫu đến loạt',
        'body' => ['blocks' => $html === '' ? [] : [['id' => 'blk-one-01', 'type' => 'richtext_html', 'props' => ['html' => $html]]]]]);

    return $page->fresh() ?? $page;
}

function ssgOpen(User $member, Entry $page): Testable
{
    return Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'vi']);
}

/** The ledger as the open transaction sees it, or as committed outside one. */
function ssgBook(): Connection
{
    return DB::connection(DB::transactionLevel() > 0 ? null : 'pgsql_admin');
}

function ssgUsed(int $tenant = 1): int
{
    return (int) ssgBook()->table('ai_usage_monthly')->where('tenant_id', $tenant)->sum('words_used');
}

/** @return list<array<string, mixed>> */
function ssgEvents(): array
{
    return ssgBook()->table('ai_usage_events')->orderBy('id')
        ->get(['site_id', 'task', 'status', 'error_code', 'units_charged', 'input_tokens', 'output_tokens', 'cost_micro_usd'])
        ->map(fn (object $row): array => (array) $row)->all();
}

function ssgHolds(): int
{
    return ssgBook()->table('ai_usage_holds')->count();
}

it('previews a pair, charges its words, and changes the fields only when it is used', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        ssgFake();
        $member = $this->member;
        $page = ssgPage($member);
        $c = ssgOpen($member, $page)->assertSet('seoProposal', null)->call('suggestSeo')
            ->assertSet('seoTitle', '')->assertSet('seoDescription', '')
            ->assertSet('seoProposal', ['locale' => 'vi', 'title' => SSG_TITLE, 'description' => SSG_DESCRIPTION])
            ->assertSee('xem trước, chưa điền vào ô')->assertSee(SSG_DESCRIPTION)->assertSee(mb_strlen(SSG_TITLE).'/60 ký tự')
            ->assertDispatched('bs-toast');

        // 5 + 17 words (syllables) of the pair, not those of the page
        expect(ssgUsed())->toBe(22)->and(ssgHolds())->toBe(0);
        expect(ssgEvents())->toEqual([['site_id' => 1, 'task' => 'seo_pair', 'status' => 'ok', 'error_code' => null, 'units_charged' => 22, 'input_tokens' => 1500, 'output_tokens' => 150, 'cost_micro_usd' => 2250]]);

        // both fields were empty: nothing to undo; nothing is saved
        $c->call('acceptSeo')->assertSet('seoTitle', SSG_TITLE)->assertSet('seoDescription', SSG_DESCRIPTION)
            ->assertSet('seoProposal', null)->assertSet('seoUndo', null)->assertViewHas('changes', 2)->assertSee('Gợi ý lại tiêu đề');
        expect($page->translations()->where('locale', 'vi')->value('seo_title'))->toBeNull()
            ->and(ssgUsed())->toBe(22);
    });
});

it('puts back the words it replaced', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        ssgFake();
        $member = $this->member;
        ssgOpen($member, ssgPage($member))->set('seoTitle', 'Tiêu đề cũ')->call('suggestSeo')->call('acceptSeo')
            ->assertSet('seoTitle', SSG_TITLE)->assertSee('Hoàn tác bản AI')
            ->call('undoSeo')->assertSet('seoTitle', 'Tiêu đề cũ')->assertSet('seoDescription', '')->assertDontSee('Hoàn tác bản AI')
            ->set('seoTitle', 'Mới')->call('undoSeo')->assertSet('seoTitle', 'Mới');
    });
});

it('asks again for a new charge, and drops the preview', function (): void {
    ssgFake();
    // one transaction per request, as the middleware opens it
    $site = fn (Closure $do): mixed => app(Tenancy::class)->enter(1, $do);
    $c = $site(fn () => ssgOpen($this->member, ssgPage($this->member)));
    $site(fn () => $c->call('suggestSeo'));
    $site(fn () => $c->call('suggestSeo')->call('dropSeo')->assertSet('seoProposal', null)->call('acceptSeo')->assertSet('seoTitle', ''));

    expect(ssgUsed())->toBe(44)->and(ssgHolds())->toBe(0)->and($this->asked)->toBe(2);
});

it('reads the form as it stands, as plain text, and at most the configured words of the body', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        ssgFake();
        config(['bs-ai.seo_pair.source_words' => 8]);
        $member = $this->member;
        ssgOpen($member, ssgPage($member))->set('title', 'Tiêu đề chưa lưu')
            ->set('bodyHtml', '<h2>Mục <b>mới</b></h2><script>alert(1)</script><p>Dòng &amp; chữ <img src="x" alt="ảnh"></p><table><tbody><tr><td>100</td><td>200</td></tr></tbody></table><p>'.str_repeat('chữ ', 50).'</p>')
            ->call('suggestSeo');

        expect($this->prompt['title'])->toBe('Tiêu đề chưa lưu')
            ->and($this->prompt['headings'])->toBe(['Mục mới'])
            ->and($this->prompt['body'])->toBe("Dòng & chữ\n100 200\nchữ chữ chữ chữ");
    });
});

it('reads a page of blocks by their text only', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        ssgFake();
        $member = $this->member;
        $page = ssgPage($member, '');
        $page->translations()->where('locale', 'vi')->first()?->update(['body' => ['blocks' => [['id' => 'blk-two-01', 'type' => 'cta', 'props' => ['heading' => 'Liên hệ ngay', 'text' => 'Báo giá trong ngày']]]]]);
        ssgOpen($member, $page)->call('suggestSeo')->assertSet('seoAiFailed', false);

        expect($this->prompt['headings'])->toBe(['Liên hệ ngay'])->and($this->prompt['body'])->toContain('Báo giá trong ngày');
    });
});

it('never charges more than 45 words', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        ssgFake(trim(str_repeat('gì ô ', 12)), trim(str_repeat('gì ô ', 32)));
        $member = $this->member;
        ssgOpen($member, ssgPage($member))->call('suggestSeo')->assertSet('seoAiFailed', false);
        expect(ssgUsed())->toBe(45);
    });
});

it('charges an accepted pair at least 20 words, however few it counts', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        // 5 + 14 words (syllables): long enough to be accepted, fewer words than the least charge
        ssgFake(SSG_TITLE, 'Chuyên nghiệp nhận gia công những chi tiết khuôn mẫu, sản xuất hàng loạt.');
        ssgOpen($this->member, ssgPage($this->member))->call('suggestSeo')->assertSet('seoAiFailed', false)
            ->assertSet('seoProposal.title', SSG_TITLE);

        expect(AiSeoRun::MIN_CHARGE)->toBe(20)->and(ssgUsed())->toBe(20)->and(ssgEvents()[0]['units_charged'])->toBe(20);
    });
});

it('repairs a pair too short to be an answer, then charges nothing and counts it toward the pause', function (string $language, string $title, string $description): void {
    app(Tenancy::class)->enter(1, function () use ($language, $title, $description): void {
        ssgFake($title, $description);
        $source = new SeoSource('page', 'Gia công CNC', 'Từ mẫu đến loạt', ['Năng lực xưởng'], 'Nhận chi tiết mẫu và sản xuất loạt.');
        $result = app(AiSeoRun::class)->run($source, $language, 'short-'.$language, 'no text');

        expect($result['pair'])->toBeNull()->and($result['failed'])->toBeTrue()->and($result['words'])->toBe(0)
            ->and($this->asked)->toBe(2);
    });
    expect(ssgUsed())->toBe(0)->and(ssgHolds())->toBe(0)->and(ssgEvents())->toHaveCount(1)
        ->and(ssgEvents()[0])->toMatchArray(['status' => 'failed', 'error_code' => 'no_answer', 'units_charged' => 0, 'input_tokens' => 3000]);
    $ai = app(AiGateway::class);
    foreach (range(1, 4) as $i) {
        expect($ai->pausedFor(AiTask::SeoPair, 1))->toBe(0);
        $ai->failed(AiTask::SeoPair, 1);
    }
    expect($ai->pausedFor(AiTask::SeoPair, 1))->toBeGreaterThan(0);
})->with([
    'Vietnamese' => ['vi', 'A', 'B'],
    'English' => ['en', 'CNC parts', 'Parts made to order.'],
    'Japanese' => ['ja', '加工', 'はい。'],
]);

it('keeps the button off on a page whose blocks hold no text, as the run refuses it', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        ssgFake();
        $member = $this->member;
        $page = ssgPage($member, '');
        $gallery = ['id' => 'blk-pic-01', 'type' => 'gallery', 'props' => ['heading' => '', 'images' => [['image' => 'xuong-a1b2c3d4e5f6', 'caption' => '']]]];
        $page->translations()->where('locale', 'vi')->first()?->update(['body' => ['blocks' => [$gallery]]]);
        $c = ssgOpen($member, $page)->assertSet('prose', false)->assertSet('seoAi.blank', true)
            ->assertSeeHtml('aria-describedby="entry-seo-ai-why"')
            ->call('suggestSeo')->assertSet('seoProposal', null)->assertSet('seoAiFailed', false)
            ->assertDispatched('bs-toast', text: __('entries.seo_ai.no_body', ['doc' => __('entries.ed.doc_page')]), icon: 'error', stay: true, close: __('admin.close'));
        expect($this->asked)->toBe(0)->and(ssgEvents())->toBe([]);

        // a block with words lights it, as the run reads them
        $page->translations()->where('locale', 'vi')->first()?->update(['body' => ['blocks' => [$gallery,
            ['id' => 'blk-two-01', 'type' => 'cta', 'props' => ['heading' => 'Liên hệ ngay', 'text' => 'Báo giá trong ngày']]]]]);
        ssgOpen($member, $page)->assertSet('prose', false)->assertSet('seoAi.blank', false)
            ->assertDontSeeHtml('aria-describedby="entry-seo-ai-why"');
    });
});

it('keeps the button off on a written page whose band holds only a picture and whose body is empty, as the run refuses it', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        ssgFake();
        $member = $this->member;
        $page = ssgPage($member);
        $band = ['id' => 'blk-band-01', 'type' => 'page_header', 'props' => ['title' => '', 'subtitle' => '', 'image_url' => 'xuong-a1b2c3d4e5f6']];
        $page->translations()->where('locale', 'vi')->first()?->update(['body' => ['blocks' => [$band,
            ['id' => 'blk-one-01', 'type' => 'richtext_html', 'props' => ['html' => '<p>Nhận chi tiết mẫu và sản xuất loạt.</p>']]]]]);
        $c = ssgOpen($member, $page)->assertSet('prose', true)->assertSet('seoAi.blank', false)
            ->assertDontSeeHtml('aria-describedby="entry-seo-ai-why"');
        expect($c->get('proseHead'))->not->toBeNull();

        // the body emptied: the band's picture says nothing, so the button is off and a click is refused
        $c->set('bodyHtml', '<p>&nbsp;</p>')->assertSet('seoAi.blank', true)->assertSeeHtml('aria-describedby="entry-seo-ai-why"')
            ->call('suggestSeo')->assertSet('seoProposal', null)->assertSet('seoAiFailed', false)
            ->assertDispatched('bs-toast', text: __('entries.seo_ai.no_body', ['doc' => __('entries.ed.doc_page')]), icon: 'error', stay: true, close: __('admin.close'));
        expect($this->asked)->toBe(0)->and(ssgUsed())->toBe(0)->and(ssgEvents())->toBe([]);

        // text in the body lights it again
        $c->set('bodyHtml', '<p>Nhận chi tiết mẫu</p>')->assertSet('seoAi.blank', false)->assertDontSeeHtml('aria-describedby="entry-seo-ai-why"');
    });
});

it('is off with the reason, and refuses, while the page has no text or no title', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        ssgFake();
        $member = $this->member;
        ssgOpen($member, ssgPage($member, ''))->assertSee('Viết nội dung trang trước — AI đọc nội dung')
            ->assertSeeHtml('aria-describedby="entry-seo-ai-why"')
            ->call('suggestSeo')->assertSet('seoProposal', null)->assertSet('seoAiFailed', false)
            ->set('bodyHtml', '<p>&nbsp;</p>')->call('suggestSeo')
            ->set('bodyHtml', '<p>Có chữ</p>')->set('title', '  ')->call('suggestSeo')->assertSet('seoProposal', null);
        expect($this->asked)->toBe(0)->and(ssgUsed())->toBe(0)->and(ssgEvents())->toBe([]);
    });
});

it('charges nothing when the AI fails or keeps answering wrongly, and says so', function (?string $title, string $description, int $calls): void {
    app(Tenancy::class)->enter(1, function () use ($title, $description, $calls): void {
        ssgFake($title, $description);
        $member = $this->member;
        ssgOpen($member, ssgPage($member))->call('suggestSeo')->assertSet('seoProposal', null)->assertSet('seoAiFailed', true)
            ->assertSee('AI chưa trả lời được. Không trừ từ AI nào')->assertSee('Thử lại');

        expect(ssgUsed())->toBe(0)->and(ssgHolds())->toBe(0)->and($this->asked)->toBe($calls);
        $event = ssgEvents()[0];
        expect($event['status'])->toBe('failed')->and($event['units_charged'])->toBe(0)
            ->and($event['input_tokens'])->toBe($title === null ? 0 : 3000);
    });
})->with([
    'no answer' => [null, '', 1],
    'a title too long' => [str_repeat('ô', 61), SSG_DESCRIPTION, 2],
    'an invented number' => [SSG_TITLE, 'Hơn 25 năm kinh nghiệm gia công.', 2],
    'another language' => ['Precision machining', 'We make precision parts.', 2],
]);

it('refuses before the call when fewer than 45 words are left', function (): void {
    aiWordsPlan(44);
    app(Tenancy::class)->enter(1, function (): void {
        ssgFake();
        $member = $this->member;
        ssgOpen($member, ssgPage($member))->assertSee('Không đủ từ AI — cần ~45, còn 44.')
            ->call('suggestSeo')->assertSet('seoProposal', null);
        expect($this->asked)->toBe(0)->and(ssgEvents())->toBe([]);
    });
});

it('keeps a preview already paid for when the words run out', function (): void {
    aiWordsPlan(60);
    ssgFake();
    $site = fn (Closure $do): mixed => app(Tenancy::class)->enter(1, $do);
    $c = $site(fn () => ssgOpen($this->member, ssgPage($this->member))->call('suggestSeo'));
    $site(fn () => $c->call('suggestSeo')->assertSet('seoProposal.title', SSG_TITLE)->assertSee('Không đủ từ AI — cần ~45, còn 38.'));

    expect($this->asked)->toBe(1)->and(ssgUsed())->toBe(22);
});

it('refuses while another suggestion runs, the same page is being read, or the website is paused', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        ssgFake();
        config(['bs-ai.seo_pair.platform' => 3, 'bs-ai.seo_pair.concurrent' => 2]);
        $member = $this->member;
        $page = ssgPage($member);
        $c = ssgOpen($member, $page);
        $ai = app(AiGateway::class);

        $same = $ai->acquire(AiTask::SeoPair, 1, $page->id.':vi');
        $c->call('suggestSeo')->assertSet('seoProposal', null);
        $same?->release();

        config(['bs-ai.seo_pair.platform' => 1]);
        $other = $ai->acquire(AiTask::SeoPair, 3, 'x');
        $c->call('suggestSeo')->assertSet('seoProposal', null);
        $other?->release();
        expect($this->asked)->toBe(0);

        foreach (range(1, 5) as $i) {
            $ai->failed(AiTask::SeoPair, 1);
        }
        $c->call('suggestSeo')->assertSet('seoProposal', null);
        // a translation's pause is another job's, and this one ends when it is lifted
        expect($this->asked)->toBe(0)->and(ssgEvents())->toBe([])->and($ai->pausedFor(AiTask::Translate, 1))->toBe(0);
        $ai->clearPause(AiTask::SeoPair, 1);
        $c->call('suggestSeo')->assertSet('seoProposal.title', SSG_TITLE);
    });
});

it('charges nothing and lets the slot go when the words cannot be held, keeping a preview already paid for', function (string $why): void {
    aiWordsPlan(100);
    ssgFake();
    $site = fn (Closure $do): mixed => app(Tenancy::class)->enter(1, $do);
    $c = $site(fn () => ssgOpen($this->member, ssgPage($this->member))->call('suggestSeo')->assertSet('seoProposal.title', SSG_TITLE));
    $admin = DB::connection('pgsql_admin');
    if ($why === 'held') {
        // another website of the customer holds 40 of the 78 words left: 22 used + 40 + 45 do not fit in 100
        $admin->table('ai_usage_holds')->insert(['ulid' => (string) Str::ulid(), 'site_id' => 2, 'period' => app(AiQuotaBook::class)->period(),
            'book' => 'words', 'units' => 40, 'expires_at' => now()->addMinutes(5), 'created_at' => now()->subSecond()]);
    } else {
        // the book cannot answer
        app()->bind(AiUsageBook::class, fn (): AiUsageBook => new class(app(AiQuotaBook::class)) implements AiUsageBook
        {
            public function __construct(private AiQuotaBook $book) {}

            public function period(): string
            {
                return $this->book->period();
            }

            public function pool(string $book, string $period): array
            {
                return $this->book->pool($book, $period);
            }

            public function hold(AiHold $hold): ?int
            {
                throw new RuntimeException('the book is out of reach');
            }

            public function refusedByExpiry(AiHold $hold): bool
            {
                return $this->book->refusedByExpiry($hold);
            }

            public function settle(AiHold $hold, string $attemptUlid, string $status, int $units, ?string $errorCode = null, ?int $latencyMs = null, int $inputTokens = 0, int $outputTokens = 0, int $costMicroUsd = 0, int $cacheReadTokens = 0, int $cacheWriteTokens = 0, ?int $channelId = null, ?int $keyId = null): ?int
            {
                return $this->book->settle($hold, $attemptUlid, $status, $units, $errorCode, $latencyMs, $inputTokens, $outputTokens, $costMicroUsd, $cacheReadTokens, $cacheWriteTokens, $channelId, $keyId);
            }

            public function release(AiHold $hold): void
            {
                $this->book->release($hold);
            }
        });
    }
    $site(fn () => $c->call('suggestSeo')->assertSet('seoProposal.title', SSG_TITLE)->assertSet('seoAiFailed', false)
        ->assertDispatched('bs-toast', text: __("entries.seo_ai.err_{$why}"), icon: 'error', stay: true, close: __('admin.close')));

    // nothing sent, charged or recorded, no hold of this website left, and no pause counted
    expect($this->asked)->toBe(1)->and(ssgUsed())->toBe(22)->and(count(ssgEvents()))->toBe(1)
        ->and($admin->table('ai_usage_holds')->where('site_id', 1)->count())->toBe(0);
    $ai = app(AiGateway::class);
    foreach (range(1, 4) as $i) {
        $ai->failed(AiTask::SeoPair, 1);
    }
    expect($ai->pausedFor(AiTask::SeoPair, 1))->toBe(0);
    $ai->clearPause(AiTask::SeoPair, 1);

    // the slot and its page's lock went with the refusal: once the cause is gone the next one runs
    $admin->table('ai_usage_holds')->delete();
    app()->bind(AiUsageBook::class, AiQuotaBook::class);
    $site(fn () => $c->call('suggestSeo')->assertSet('seoProposal.title', SSG_TITLE));
    expect($this->asked)->toBe(2)->and(ssgUsed())->toBe(44);
})->with(['held', 'busy']);

it('runs one suggestion at a time for a page not saved yet by one member, never blocking another member\'s', function (): void {
    $other = ssgMember();
    app(Tenancy::class)->enter(1, function () use ($other): void {
        ssgFake();
        config(['bs-ai.seo_pair.platform' => 3, 'bs-ai.seo_pair.concurrent' => 2]);
        $member = $this->member;
        $draft = fn (User $by): Testable => Livewire::actingAs($by)->test(Editor::class)->set('title', 'Trang mới')->set('bodyHtml', '<p>Nhận gia công chi tiết</p>');
        $mine = $draft($member);
        // the member's first suggestion for this unsaved page still runs (another tab)
        $running = app(AiGateway::class)->acquire(AiTask::SeoPair, 1, 'new-'.$member->id.':vi');
        expect($running)->not->toBeNull();
        $mine->call('suggestSeo')->assertSet('seoProposal', null)
            ->assertDispatched('bs-toast', text: __('entries.seo_ai.err_busy'), icon: 'error', stay: true, close: __('admin.close'));
        expect($this->asked)->toBe(0)->and(ssgEvents())->toBe([]);

        $draft($other)->call('suggestSeo')->assertSet('seoProposal.title', SSG_TITLE);
        expect($this->asked)->toBe(1);

        $running?->release();
        Livewire::actingAs($member);
        $mine->call('suggestSeo')->assertSet('seoProposal.title', SSG_TITLE);
        expect($this->asked)->toBe(2)->and(ssgUsed())->toBe(44);
    });
});

it('shows no pair and charges nothing when the suggester throws, the call counting toward the pause', function (): void {
    app()->bind(SeoSuggester::class, fn (): SeoSuggester => new class implements SeoSuggester
    {
        public function suggest(SeoSource $source, string $language, ?AiUsageMeter $meter = null): ?SeoPair
        {
            throw new RuntimeException('the suggester breaks');
        }
    });
    app(Tenancy::class)->enter(1, function (): void {
        ssgOpen($this->member, ssgPage($this->member))->call('suggestSeo')
            ->assertSet('seoProposal', null)->assertSet('seoAiFailed', true)->assertSee('AI chưa trả lời được. Không trừ từ AI nào');
    });
    expect(ssgUsed())->toBe(0)->and(ssgHolds())->toBe(0)
        ->and(ssgEvents())->toHaveCount(1)
        ->and(ssgEvents()[0])->toMatchArray(['status' => 'failed', 'error_code' => 'no_answer', 'units_charged' => 0]);
    $ai = app(AiGateway::class);
    foreach (range(1, 4) as $i) {
        expect($ai->pausedFor(AiTask::SeoPair, 1))->toBe(0);
        $ai->failed(AiTask::SeoPair, 1);
    }
    expect($ai->pausedFor(AiTask::SeoPair, 1))->toBeGreaterThan(0);
});

it('charges nothing and leaves no hold when the request fails after the charge', function (): void {
    ssgFake();
    $page = app(Tenancy::class)->enter(1, fn (): Entry => ssgPage($this->member));
    $html = (string) $this->actingAs($this->member)->get('http://a.test/admin/content/'.$page->ulid.'/edit?locale=vi')->assertOk()->getContent();
    preg_match_all('/wire:snapshot="([^"]*)"/', $html, $m);
    $snapshot = collect($m[1])->map(fn (string $s): string => html_entity_decode($s))->sole(fn (string $s): bool => str_contains($s, 'seoProposal'));
    $charged = null;
    on('dehydrate', function () use (&$charged): never {
        $charged = ssgUsed();

        throw new RuntimeException('broken after the charge');
    });

    $this->withHeader('X-Livewire', '1')->postJson('http://a.test/livewire/update', ['components' => [[
        'snapshot' => $snapshot, 'updates' => [], 'calls' => [['method' => 'suggestSeo', 'params' => [], 'metadata' => []]],
    ]]])->assertStatus(500);

    expect($this->asked)->toBe(1)->and($charged)->toBeGreaterThan(0)
        ->and(ssgUsed())->toBe(0)->and(ssgEvents())->toBe([])->and(ssgHolds())->toBe(0);
});

it('takes the charge back when the transaction that holds it is rolled back', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        ssgFake();
        $member = $this->member;
        $c = ssgOpen($member, ssgPage($member));
        try {
            // the rollback alone, without a request (the error page's own rollback has its test below)
            DB::transaction(function () use ($c): void {
                $c->call('suggestSeo');
                throw new RuntimeException('roll the transaction back');
            });
        } catch (RuntimeException) {
        }
    });
    // the hold goes too, and the paid call counts toward the pause of repeated failures
    expect(ssgUsed())->toBe(0)->and(ssgEvents())->toBe([])->and(ssgHolds())->toBe(0);
    $ai = app(AiGateway::class);
    foreach (range(1, 4) as $i) {
        expect($ai->pausedFor(AiTask::SeoPair, 1))->toBe(0);
        $ai->failed(AiTask::SeoPair, 1);
    }
    expect($ai->pausedFor(AiTask::SeoPair, 1))->toBeGreaterThan(0);
});

it('shows no pair when its words could not be charged', function (): void {
    SeoPairAgent::fake(function (): array {
        DB::connection('pgsql_admin')->table('ai_usage_holds')->delete(); // the hold ran out while the AI worked

        return ['title' => SSG_TITLE, 'description' => SSG_DESCRIPTION];
    });
    app(Tenancy::class)->enter(1, function (): void {
        ssgOpen($this->member, ssgPage($this->member))->call('suggestSeo')
            ->assertSet('seoProposal', null)->assertSet('seoAiFailed', true)->assertDontSee(SSG_TITLE);
    });
    expect(ssgUsed())->toBe(0)->and(ssgEvents()[0])->toMatchArray(['status' => 'skipped', 'error_code' => 'expired', 'units_charged' => 0]);
});

it('charges nothing for an answer that is not two texts', function (): void {
    SeoPairAgent::fake(fn (): array => ['title' => [], 'description' => null]);
    app(Tenancy::class)->enter(1, function (): void {
        ssgOpen($this->member, ssgPage($this->member))->call('suggestSeo')->assertSet('seoProposal', null)->assertSet('seoAiFailed', true);
    });
    expect(ssgUsed())->toBe(0)->and(ssgHolds())->toBe(0);
});

it('shows the button off, reads no words and refuses while AI is off', function (): void {
    config(['ai.providers.anthropic.key' => '']);
    app(Tenancy::class)->enter(1, function (): void {
        ssgFake();
        $member = $this->member;
        $page = ssgPage($member);
        DB::enableQueryLog();
        $c = ssgOpen($member, $page)->assertSee('Gợi ý bằng AI chưa được bật cho hệ thống')->assertDontSeeHtml('data-seo-quota');
        $read = collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'ai_usage'))->count();
        DB::disableQueryLog();
        $c->call('suggestSeo')->assertSet('seoProposal', null);
        expect($read)->toBe(0)->and($this->asked)->toBe(0);
    });
});

/** How many times $do reads the month's words (as countQueries counts every query). */
function ssgWordReads(Closure $do): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $do();

        return collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'ai_usage_pool'))->count();
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
}

it('reads the month of words once as the editor opens, and a save reads them again only for the language bar', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = $this->member;
        $page = ssgPage($member);
        $c = null;
        // one language: no bar, the Google card reads them once and keeps them through a save
        expect(ssgWordReads(function () use ($member, $page, &$c): void {
            $c = ssgOpen($member, $page)->assertSee('Còn 20.000 từ AI');
        }))->toBe(1)
            ->and(ssgWordReads(fn () => $c?->set('excerpt', 'Đổi một chữ')->call('save')->assertHasNoErrors()->assertSee('Còn 20.000 từ AI')))->toBe(0);

        // two languages: the bar reads them (once per draw) and the card takes them from it
        SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
        app(App\Modules\Tenancy\Context\SiteLocale::class)->forget();
        expect(ssgWordReads(function () use ($member, $page, &$c): void {
            $c = ssgOpen($member, $page)->assertSee('Còn 20.000 từ AI');
        }))->toBe(1)
            ->and(ssgWordReads(fn () => $c?->set('excerpt', 'Đổi chữ nữa')->call('save')->assertHasNoErrors()->assertSee('Còn 20.000 từ AI')))->toBe(1);
    });
});

it('suggests for a page not saved yet, to a member who may create one', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        ssgFake();
        Livewire::actingAs($this->member)->test(Editor::class)->set('title', 'Trang mới')->set('bodyHtml', '<p>Nhận gia công chi tiết</p>')
            ->call('suggestSeo')->assertSet('seoProposal.title', SSG_TITLE)->call('acceptSeo')->assertSet('seoTitle', SSG_TITLE)->assertSet('ulid', null);
        expect(ssgUsed())->toBe(22);
    });
});

it('refuses a member who may not edit this page, on every action', function (string $action): void {
    $viewer = ssgMember('entries.view');
    app(Tenancy::class)->enter(1, function () use ($action, $viewer): void {
        ssgFake();
        $member = $this->member;
        $c = ssgOpen($member, ssgPage($member));
        // the right goes while the editor is open
        Livewire::actingAs($viewer);
        $c->call($action)->assertForbidden();
        expect($this->asked)->toBe(0);
    });
})->with(['suggestSeo', 'acceptSeo', 'undoSeo', 'dropSeo']);

it('never takes a pair from the browser', function (string $property): void {
    app(Tenancy::class)->enter(1, function () use ($property): void {
        $member = $this->member;
        $c = ssgOpen($member, ssgPage($member));
        expect(fn () => $c->set($property, ['locale' => 'vi', 'title' => 'x', 'description' => 'y']))
            ->toThrow(CannotUpdateLockedPropertyException::class);
    });
})->with(['seoProposal', 'seoUndo']);

it('keeps one website out of another: its page is not found and its words are not touched', function (): void {
    ssgFake();
    $page = app(Tenancy::class)->enter(3, fn (): Entry => ssgPage(User::factory()->create()));
    app(Tenancy::class)->enter(1, function () use ($page): void {
        $member = $this->member;
        ssgOpen($member, $page)->assertNotFound();
        ssgOpen($member, ssgPage($member))->call('suggestSeo');
    });
    expect(ssgUsed(1))->toBe(22)->and(ssgUsed(2))->toBe(0);
    app(Tenancy::class)->enter(3, fn () => expect(DB::table('ai_usage_events')->count())->toBe(0));
});

it('takes no suggestion while the post is approved for later', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        ssgFake();
        $member = $this->member;
        $page = ssgPage($member);
        $c = ssgOpen($member, $page)->call('suggestSeo');
        $page->forceFill(['status' => 'scheduled', 'published_at' => now()->addDay(), 'scheduled_by' => $member->id])->save();
        expect($page->fresh()?->approvedForLater())->toBeTrue();
        $c->call('acceptSeo')->assertSet('seoTitle', '')->call('suggestSeo');
        expect($this->asked)->toBe(1)->and(ssgUsed())->toBe(22);
    });
});
