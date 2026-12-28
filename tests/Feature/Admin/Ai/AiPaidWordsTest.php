<?php

use App\Modules\Admin\Livewire\Catalog\Editor as ProductEditor;
use App\Modules\Admin\Livewire\ConsentNoticeSettings;
use App\Modules\Admin\Livewire\EmailTemplates;
use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Ai\AiUsageLedger;
use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Admin\Support\Ai\MailTemplateAiRun;
use App\Modules\Admin\Support\Mail\MailTemplateStore;
use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Models\Entry;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiReserve;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\SeoPairAgent;
use App\Modules\Shared\Ai\TextTranslationAgent;
use App\Modules\Tenancy\Context\SiteLocale as SiteLanguages;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\StructuredTextResponse;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * Words a customer bought (credit lots) count in every check made before a paid AI call, and in every
 * «còn N từ» said after one: what is left = max(0, the month's allowance − what it paid) + the live
 * lots, the room the ledger itself holds against. The allowance pays first, then the lots.
 * The AI is faked (laravel/ai), never called.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy(); // tenant 1: sites 1 and 2
    enableCatalog();
    enableTrackingIntegrations(1);
    resetAiLedger();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_checkouts, billing_discount_groups, billing_items, platform_mail_templates restart identity cascade');
    $admin->table('tenants')->insert(['ulid' => 'TENANT0000000000000000002', 'name' => 'T2', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    Cache::flush();
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key']);
    TextTranslationAgent::fake(fn (string $prompt): array => [
        'translations' => array_map(static fn (string $text): string => 'EN: '.$text, json_decode($prompt, true)),
    ]);
    // outside the website's context: giving a role opens its own
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'apw-editor', [
        'entries.view', 'entries.create', 'entries.edit.any', 'entries.publish', 'catalog.view', 'catalog.manage', 'settings.manage',
    ]));
    $this->member = $user->fresh() ?? $user;
});

afterEach(function (): void {
    resetAiLedger();
    DB::connection('pgsql_admin')->statement('truncate billing_checkouts, billing_discount_groups, billing_items, platform_mail_templates restart identity cascade');
});

/** The texts one translation of apwPage() sends. */
const APW_TEXTS = ['Gia công Phay-Tiện CNC', 'Từ chi tiết mẫu đến sản xuất loạt', 'Liên hệ ngay', 'Báo giá trong ngày'];

/** A lot of $units of $book the customer $tenant bought, alive for $days more days (past when negative) or $seconds more; its id. */
function apwLot(int $units, int $days = 30, int $tenant = 1, string $book = 'words', ?int $seconds = null): int
{
    $admin = DB::connection('pgsql_admin');
    $ulid = (string) Str::ulid();
    $item = (int) $admin->table('billing_items')->insertGetId([
        'code' => 'apw.'.Str::lower(Str::random(12)), 'kind' => 'ai_pack', 'recurrence' => 'once',
        'scope' => 'account', 'book' => $book, 'units' => $units, 'valid_months' => 12,
    ]);
    $checkout = $admin->transaction(function () use ($admin, $ulid, $tenant, $item): int {
        $id = (int) $admin->table('billing_checkouts')->insertGetId([
            'ulid' => $ulid, 'code' => Str::upper(Str::random(10)), 'tenant_id' => $tenant, 'site_id' => null, 'purpose' => 'topup',
            'net_vnd' => 100_000, 'vat_vnd' => 0, 'amount_vnd' => 100_000, 'pricing_version' => 1,
            'status' => 'open', 'gateway' => 'self', 'expires_at' => now()->addDays(3),
        ]);
        $admin->table('billing_checkout_lines')->insert([
            'checkout_id' => $id, 'item_id' => $item, 'label' => 'Gói AI', 'quantity' => 1, 'unit_price_vnd' => 100_000,
            'net_vnd' => 100_000, 'tax_code' => 'none', 'vat_rate_bp' => 0,
        ]);

        return $id;
    });

    return (int) $admin->table('ai_credit_lots')->insertGetId([
        'ulid' => $ulid, 'tenant_id' => $tenant, 'checkout_id' => $checkout, 'book' => $book,
        'units_total' => $units, 'units_left' => $units,
        'expires_at' => ($seconds !== null ? now('UTC')->addSeconds($seconds) : now('UTC')->addDays($days))->format('Y-m-d H:i:s.uP'),
        'created_at' => now('UTC')->subDays(60)->format('Y-m-d H:i:s.uP'),
    ]);
}

/** The month of customer 1 so far: $used words, $fromLots of them paid by lots. */
function apwMonth(int $used, int $fromLots = 0): void
{
    DB::connection('pgsql_admin')->table('ai_usage_monthly')->updateOrInsert(
        ['tenant_id' => 1, 'period' => now('Asia/Ho_Chi_Minh')->startOfMonth()->toDateString()],
        ['words_used' => $used, 'words_from_lots' => $fromLots],
    );
}

/** @return array{used: int, from_lots: int} the month's committed words */
function apwBook(): array
{
    $row = DB::connection('pgsql_admin')->table('ai_usage_monthly')->where('tenant_id', 1)
        ->where('period', now('Asia/Ho_Chi_Minh')->startOfMonth()->toDateString())->first(['words_used', 'words_from_lots']);

    return ['used' => (int) ($row->words_used ?? 0), 'from_lots' => (int) ($row->words_from_lots ?? 0)];
}

function apwLotLeft(int $lot): int
{
    return (int) DB::connection('pgsql_admin')->table('ai_credit_lots')->where('id', $lot)->value('units_left');
}

/** @return list<int> the words charged by each recorded call */
function apwCharged(): array
{
    return DB::connection('pgsql_admin')->table('ai_usage_events')->orderBy('id')->pluck('units_charged')->map(fn (mixed $n): int => (int) $n)->all();
}

function apwHolds(): int
{
    return DB::connection('pgsql_admin')->table('ai_usage_holds')->count();
}

/** English beside Vietnamese on the current site. */
function apwEnglish(): void
{
    SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
    app(SiteLanguages::class)->forget();
}

function apwPage(User $by): Entry
{
    $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $by->id, 'meta' => []]);
    $page->translations()->create(['locale' => 'vi', 'title' => APW_TEXTS[0], 'slug' => 'phay-tien-'.Str::lower(Str::random(6)), 'status' => 'draft',
        'excerpt' => APW_TEXTS[1],
        'body' => ['blocks' => [['id' => 'blk-one-01', 'type' => 'cta', 'props' => ['heading' => APW_TEXTS[2], 'text' => APW_TEXTS[3]]]]]]);

    return $page->fresh() ?? $page;
}

/** «Dịch» of a new page into English, asked as the editor's bar asks it: the plan, then the part's answer. */
function apwTranslate(User $member): array
{
    return app(Tenancy::class)->enter(1, function () use ($member): array {
        apwEnglish();
        $open = fn () => Livewire::actingAs($member)->test(Editor::class, ['ulid' => apwPage($member)->ulid, 'locale' => 'vi']);

        return [
            'plan' => $open()->call('aiTranslatePlan', ['en'])->effects['returns'][0] ?? [],
            'part' => $open()->call('aiTranslatePart', 'en')->effects['returns'][0] ?? [],
        ];
    });
}

/** The AI's Google title and description (22 words). */
function apwSeoFake(): void
{
    SeoPairAgent::fake(function (): StructuredTextResponse {
        $pair = ['title' => 'Gia công CNC chính xác', 'description' => 'Nhận gia công chi tiết mẫu và sản xuất loạt theo bản vẽ, báo giá trong ngày.'];

        return new StructuredTextResponse($pair, (string) json_encode($pair), new TextUsage(1500, 150), new Meta('anthropic', 'claude-haiku-4-5'));
    });
}

it('counts what the month\'s allowance and the live lots still pay, exactly what the ledger lets a call hold', function (int $limit, int $used, int $fromLots, array $lots, int $left): void {
    aiWordsPlan($limit);
    apwMonth($used, $fromLots);
    foreach ($lots as $units) {
        apwLot($units);
    }
    // none of these pays a word of this customer
    apwLot(7000, days: -1);
    apwLot(7000, tenant: 2);
    apwLot(7000, book: 'images');

    app(Tenancy::class)->enter(1, function () use ($limit, $used, $fromLots, $lots, $left): void {
        $quota = app(AiWordQuota::class);
        $state = null;
        expect(countQueries(function () use ($quota, &$state): void {
            $state = $quota->state();
        }))->toBe(1)
            ->and($state)->toBe(['used' => $used, 'limit' => $limit, 'left' => $left, 'from_lots' => $fromLots, 'lots_left' => array_sum($lots)]);

        $hold = fn (int $units): ?int => app(AiUsageLedger::class)->hold((string) Str::ulid(), $quota->period(), 'words', $units, $state['limit'], 300);
        expect($hold($left + 1))->toBeNull();
        if ($left > 0) {
            expect($hold($left))->toBe(0);
        }
    });
})->with([
    'the allowance spent, a lot live' => [100, 100, 0, [500], 500],
    'part of the allowance left, two lots live' => [100, 40, 0, [500, 20], 580],
    'lots paid some words already' => [100, 250, 150, [350], 350],
    'lots paid some words, then the allowance was raised' => [300, 250, 150, [350], 550],
    'lots paid some words and are empty' => [100, 250, 150, [], 0],
    'the allowance lowered under what it paid, a lot live' => [100, 150, 0, [30], 30],
    'the allowance lowered under what it paid, no lot' => [100, 150, 0, [], 0],
    'a plan with no AI words, a lot live' => [0, 0, 0, [500], 500],
    'no lot at all' => [100, 40, 0, [], 60],
]);

it('translates from the paid words once the month\'s allowance is spent, and says what is really left', function (): void {
    $words = AiWordQuota::words(APW_TEXTS);
    aiWordsPlan(100);
    apwMonth(100);
    $lot = apwLot(500);

    ['plan' => $plan, 'part' => $part] = apwTranslate($this->member);

    expect($plan['ok'])->toBeTrue()
        ->and($part['ok'])->toBeTrue()
        ->and($part['words'])->toBe($words)
        ->and($part['left'])->toBe(500 - $words)
        ->and($part['message'])->toBe(__('entries.ai.done', ['lang' => 'Tiếng Anh', 'words' => $words, 'left' => 500 - $words]))
        // the allowance paid its 100 and no more: the lot paid the rest
        ->and(apwBook())->toBe(['used' => 100 + $words, 'from_lots' => $words])
        ->and(apwLotLeft($lot))->toBe(500 - $words)
        ->and(apwCharged())->toBe([$words])
        ->and(apwHolds())->toBe(0);

    // a second one still passes: the words the lot paid are not taken from the allowance
    expect(apwTranslate($this->member)['part'])->toMatchArray(['ok' => true, 'left' => 500 - 2 * $words])
        ->and(apwBook())->toBe(['used' => 100 + 2 * $words, 'from_lots' => 2 * $words])
        ->and(apwLotLeft($lot))->toBe(500 - 2 * $words);
});

it('splits a translation larger than the month\'s rest between the allowance and the paid words', function (): void {
    $words = AiWordQuota::words(APW_TEXTS);
    aiWordsPlan(100);
    apwMonth(100 - $words + 5); // 5 words short
    $lot = apwLot(5);

    ['plan' => $plan, 'part' => $part] = apwTranslate($this->member);

    expect($plan['ok'])->toBeTrue()
        ->and($part['ok'])->toBeTrue()
        ->and($part['left'])->toBe(0)
        ->and(apwBook())->toBe(['used' => 105, 'from_lots' => 5])
        ->and(apwLotLeft($lot))->toBe(0)
        ->and(apwCharged())->toBe([$words]);
});

it('counts a lot once: one word more than it holds is refused, with nothing held, sent or charged', function (): void {
    $words = AiWordQuota::words(APW_TEXTS);
    aiWordsPlan(100);
    apwMonth(100);
    $lot = apwLot($words - 1);

    ['plan' => $plan, 'part' => $part] = apwTranslate($this->member);

    $message = __('entries.ai.err_quota', ['words' => $words, 'left' => $words - 1]);
    expect($plan)->toMatchArray(['ok' => false, 'message' => $message])
        ->and($part)->toMatchArray(['ok' => false, 'message' => $message]);

    // the same through the gateway, with the limit a run passes it
    app(Tenancy::class)->enter(1, function () use ($words): void {
        $ai = app(AiGateway::class);
        $slot = $ai->acquire(AiTask::Translate, 1, 'one-more');
        expect($slot)->not->toBeNull();
        $limit = app(AiWordQuota::class)->state()['limit'];
        expect($ai->reserve($slot, $words, $limit))->toBe(AiReserve::Full)
            ->and(apwHolds())->toBe(0)
            ->and($ai->reserve($slot, $words - 1, $limit))->toBe(AiReserve::Held);
        $slot->release();
    });
    TextTranslationAgent::assertNeverPrompted();
    expect(apwBook())->toBe(['used' => 100, 'from_lots' => 0])
        ->and(apwLotLeft($lot))->toBe($words - 1)
        ->and(apwCharged())->toBe([])
        ->and(apwHolds())->toBe(0);
});

it('refuses once the allowance is spent and the only lots are expired or another customer\'s', function (): void {
    aiWordsPlan(100);
    apwMonth(100);
    $expired = apwLot(500, days: -1);
    $theirs = apwLot(500, tenant: 2);

    ['plan' => $plan, 'part' => $part] = apwTranslate($this->member);

    expect($plan['ok'])->toBeFalse()->and($part['ok'])->toBeFalse()
        ->and(apwLotLeft($expired))->toBe(500)->and(apwLotLeft($theirs))->toBe(500)
        ->and(apwBook())->toBe(['used' => 100, 'from_lots' => 0]);
    TextTranslationAgent::assertNeverPrompted();
});

it('suggests a Google title from the paid words, and the language bar beside it says the same rest', function (): void {
    apwSeoFake();
    aiWordsPlan(100);
    apwMonth(100);
    $lot = apwLot(120);
    $site = fn (Closure $do): mixed => app(Tenancy::class)->enter(1, $do);

    $c = $site(function () {
        apwEnglish();
        $c = Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => apwPage($this->member)->ulid, 'locale' => 'vi']);
        expect($c->get('aiBar')['why'])->toBeNull()
            ->and($c->get('aiBar')['quotaTip'])->toBe('Gói tháng: 100 từ · đã dùng 100 · từ mua thêm còn 120');

        return $c->assertSee('Còn 120 từ AI')->assertDontSee('Không đủ từ AI')
            ->call('suggestSeo')->assertSet('seoProposal.title', 'Gia công CNC chính xác')
            ->assertSet('seoAiLeft', 98)->assertSee('Còn 98 từ AI')->assertDontSee('Không đủ từ AI');
    });
    // what the lot paid is not counted as used of the month's allowance
    expect($c->get('aiBar'))->toMatchArray(['left' => 98, 'why' => null, 'quota' => 'Còn 98 từ AI', 'quotaTip' => 'Gói tháng: 100 từ · đã dùng 100 · từ mua thêm còn 98'])
        ->and(apwBook())->toBe(['used' => 122, 'from_lots' => 22])
        ->and(apwLotLeft($lot))->toBe(98)
        ->and(apwCharged())->toBe([22]);

    $site(fn () => $c->call('suggestSeo')->assertSet('seoAiLeft', 76));
    expect(apwLotLeft($lot))->toBe(76)->and(apwHolds())->toBe(0);
});

it('translates the cookie notice from the paid words and keeps its button working after', function (): void {
    aiWordsPlan(100);
    apwMonth(100);
    $lot = apwLot(50);

    app(Tenancy::class)->enter(1, function (): void {
        apwEnglish();
        test()->actingAs($this->member);
        Livewire::actingAs($this->member)->test(ConsentNoticeSettings::class)
            ->assertSet('aiLeft', 50)
            ->set('text.vi.title', 'Tiêu đề riêng')
            ->call('selectTab', 'en')
            ->assertDontSee('Đã hết từ AI trong tháng này')
            ->call('translate')
            ->assertSet('text.en.title', 'EN: Tiêu đề riêng')
            ->assertSet('aiLeft', 47)
            ->assertDontSee('Đã hết từ AI trong tháng này');
    });

    expect(apwBook())->toBe(['used' => 103, 'from_lots' => 3])
        ->and(apwLotLeft($lot))->toBe(47)
        ->and(apwCharged())->toBe([3])
        ->and(apwHolds())->toBe(0);
});

it('keeps the product editor\'s AI open on a plan with no AI words while a lot pays, and locks it when none does', function (): void {
    aiWordsPlan(0);
    $lot = apwLot(200);
    $words = AiWordQuota::words(['Mũi khoan hợp kim', 'Khoan thép nhanh']);
    $open = function (): mixed {
        $product = Product::query()->create(['status' => 'draft', 'price' => 1250000, 'stock' => 12, 'sku' => 'AV-'.Str::upper(Str::random(6))]);
        $product->translations()->create(['locale' => 'vi', 'name' => 'Mũi khoan hợp kim', 'slug' => 'mui-khoan-'.Str::lower(Str::random(6)), 'summary' => 'Khoan thép nhanh']);

        return Livewire::actingAs($this->member)->test(ProductEditor::class, ['ulid' => $product->ulid, 'locale' => 'vi']);
    };

    app(Tenancy::class)->enter(1, function () use ($open, $words): void {
        apwEnglish();
        $c = $open();
        expect($c->get('aiBar'))->toMatchArray(['locked' => false, 'why' => null, 'left' => 200])
            ->and($c->html())->not->toContain('data-ai-locked');
        $part = $c->call('aiTranslatePart', 'en')->effects['returns'][0] ?? [];
        expect($part)->toMatchArray(['ok' => true, 'words' => $words, 'left' => 200 - $words]);
    });
    expect(apwBook())->toBe(['used' => $words, 'from_lots' => $words])
        ->and(apwLotLeft($lot))->toBe(200 - $words);

    // the lot is spent to its last word: the plan's lock is back, and nothing more is sent or charged
    DB::connection('pgsql_admin')->table('ai_credit_lots')->where('id', $lot)->update(['units_left' => 0]);
    app(Tenancy::class)->enter(1, function () use ($open): void {
        $c = $open();
        expect($c->get('aiBar')['locked'])->toBeTrue()
            ->and($c->call('aiTranslatePart', 'en')->effects['returns'][0]['message'] ?? null)->toBe(__('catalog.ai.locked'));
    });
    TextTranslationAgent::assertPromptedTimes(1);
    expect(apwLotLeft($lot))->toBe(0)->and(apwBook()['used'])->toBe($words);
});

it('says after a charge what the ledger keeps, the allowance paying before the lots, without reading again', function (int $limit, int $used, int $fromLots, int $lot, int $charge): void {
    aiWordsPlan($limit);
    apwMonth($used, $fromLots);
    apwLot($lot);

    app(Tenancy::class)->enter(1, function () use ($charge): void {
        $quota = app(AiWordQuota::class);
        $before = $quota->state();
        $gateway = app(AiGateway::class);
        $slot = $gateway->acquire(AiTask::Translate, 1, 'apw-charge');
        expect($slot)->not->toBeNull()
            ->and($gateway->reserve($slot, $charge, $before['limit']))->toBe(AiReserve::Held);
        $slot->begin();
        $now = $gateway->settle($slot, 'ok', $charge);
        $slot->release();

        expect($now)->toBe($before['used'] + $charge);
        $said = null;
        expect(countQueries(function () use (&$said, $before, $now): void {
            $said = AiWordQuota::charged($before, (int) $now);
        }))->toBe(0)
            ->and($said)->toBe($quota->state())
            ->and($said['left'])->toBe($before['left'] - $charge);
    });
})->with([
    'the allowance pays all' => [100, 40, 0, 500, 30],
    'split between the allowance and the lot' => [100, 90, 0, 500, 30],
    'the lot pays all' => [100, 100, 0, 500, 30],
    'the lot to its last word' => [100, 100, 0, 30, 30],
    'the allowance was raised after a lot paid' => [300, 250, 150, 350, 250],
    'the allowance was lowered under what it paid' => [100, 150, 0, 500, 30],
    'a plan with no AI words' => [0, 470, 470, 30, 10],
]);

it('counts another website\'s charge during the call, never pays more than the lots hold, and starts over when the month turned', function (array $state, int $used, array $said): void {
    $shape = static fn (array $s): array => array_combine(['used', 'limit', 'left', 'from_lots', 'lots_left'], $s);

    expect(AiWordQuota::charged($shape($state), $used))->toBe($shape($said));
})->with([
    'another website took the rest of the allowance' => [[90, 100, 510, 0, 500], 130, [130, 100, 470, 30, 470]],
    'more used than the allowance and the lots hold' => [[100, 100, 30, 0, 30], 200, [200, 100, 0, 30, 0]],
    'the month turned' => [[500, 100, 100, 400, 100], 30, [30, 100, 170, 0, 100]],
]);

it('marks the words as few at a fifth of what the month had, the paid ones counted, or under one Google suggestion', function (int $limit, int $used, int $fromLots, int $lot, bool $low): void {
    aiWordsPlan($limit);
    apwMonth($used, $fromLots);
    if ($lot > 0) {
        apwLot($lot);
    }

    app(Tenancy::class)->enter(1, function () use ($low): void {
        apwEnglish();
        $product = Product::query()->create(['status' => 'draft', 'price' => 1250000, 'stock' => 12, 'sku' => 'AV-LOW']);
        $product->translations()->create(['locale' => 'vi', 'name' => 'Mũi khoan hợp kim', 'slug' => 'mui-khoan-low', 'summary' => 'Khoan thép nhanh']);

        expect(Livewire::actingAs($this->member)->test(ProductEditor::class, ['ulid' => $product->ulid, 'locale' => 'vi'])->get('aiBar')['low'])->toBe($low);
    });
})->with([
    'no lot, a fifth left' => [1000, 800, 0, 0, true],
    'no lot, more than a fifth left' => [1000, 799, 0, 0, false],
    'more than a fifth left, one word short of a suggestion' => [100, 56, 0, 0, true],
    'more than a fifth left, enough for one suggestion' => [100, 55, 0, 0, false],
    'a plan with no AI words, three bought words never spent' => [0, 0, 0, 3, true],
    'the allowance spent, a full lot' => [100, 100, 0, 500, false],
    'the allowance spent, the lot nearly spent' => [100, 550, 450, 50, true],
    'a plan with no AI words, a full lot' => [0, 0, 0, 500, false],
    'a plan with no AI words, the lot nearly spent' => [0, 497, 497, 3, true],
]);

it('names the paid words in the tooltip only while some are left, on the language bar, the Google card and the mail templates', function (int $lot, string $tip): void {
    aiWordsPlan(200);
    apwMonth(100);
    if ($lot > 0) {
        apwLot($lot);
    }
    $chip = function (Testable $c): string {
        preg_match('~<span data-seo-quota[^>]*title="([^"]*)"~', $c->html(), $m);

        return $m[1] ?? '';
    };
    $open = fn (): Testable => Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => apwPage($this->member)->ulid, 'locale' => 'vi']);

    app(Tenancy::class)->enter(1, function () use ($chip, $open, $tip): void {
        // one language: no bar, the card reads the words itself
        $c = $open();
        expect($c->get('aiBar'))->toBe([])->and($chip($c))->toBe($tip);

        apwEnglish();
        $c = $open();
        expect($c->get('aiBar')['quotaTip'])->toBe($tip)->and($chip($c))->toBe($tip);

        Livewire::actingAs($this->member)->test(EmailTemplates::class)->assertSeeHtml('title="'.$tip.'"');
    });
})->with([
    'paid words left' => [500, 'Gói tháng: 200 từ · đã dùng 100 · từ mua thêm còn 500'],
    'none' => [0, 'Gói tháng: 200 từ · đã dùng 100 · còn 100'],
]);

it('says that what is left counts the paid words only while some are left', function (): void {
    $words = AiWordQuota::words(APW_TEXTS);
    aiWordsPlan(100);
    apwMonth(98);
    expect(apwTranslate($this->member)['plan']['message'])->toBe("Cần {$words} từ AI nhưng tháng này chỉ còn 2 từ — chưa trừ từ nào.");

    apwLot(1);
    ['plan' => $plan, 'part' => $part] = apwTranslate($this->member);
    $message = "Cần {$words} từ AI nhưng chỉ còn 3 từ (gồm cả từ mua thêm) — chưa trừ từ nào.";
    expect($plan['message'])->toBe($message)->and($part['message'])->toBe($message);
});

it('offers to buy more words only to a member who handles the billing', function (bool $billing, string $why): void {
    aiWordsPlan(100);
    apwMonth(100);
    if ($billing) {
        app(Tenancy::class)->enter(1, fn () => grantRole($this->member, 'apw-billing', ['billing.manage']));
    }
    $member = $this->member->fresh() ?? $this->member;

    app(Tenancy::class)->enter(1, function () use ($member, $why): void {
        apwEnglish();
        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => apwPage($member)->ulid, 'locale' => 'vi'])->assertSee('Hết từ AI tháng này');
        expect($c->get('aiBar')['why'])->toBe($why);
        // the shut button's tooltip and what a screen reader reads out
        expect(substr_count($c->html(), e($why)))->toBeGreaterThanOrEqual(2);
    });
})->with([
    'billing' => [true, 'Đã dùng hết từ AI tháng này — liên hệ bộ phận hỗ trợ hoặc mua thêm từ AI.'],
    'no billing' => [false, 'Đã dùng hết từ AI tháng này — nhờ người quản lý thanh toán của website mua thêm từ AI.'],
]);

it('tells the paid words that run out too soon from the words other parts hold', function (int $lasting, int $ending, int $elsewhere, int $units, AiReserve $answer): void {
    aiWordsPlan(100);
    apwMonth(100);
    if ($lasting > 0) {
        apwLot($lasting);
    }
    if ($ending > 0) {
        apwLot($ending, seconds: 90);
    }
    if ($elsewhere > 0) {
        DB::connection('pgsql_admin')->table('ai_usage_holds')->insert(['ulid' => (string) Str::ulid(), 'site_id' => 2,
            'period' => now('Asia/Ho_Chi_Minh')->startOfMonth()->toDateString(), 'book' => 'words', 'units' => $elsewhere,
            'expires_at' => now()->addMinutes(5), 'created_at' => now()->subSecond()]);
    }
    app(Tenancy::class)->enter(1, function () use ($units, $answer): void {
        $ai = app(AiGateway::class);
        $slot = $ai->acquire(AiTask::Translate, 1, 'apw-ending');
        expect($slot)->not->toBeNull()
            ->and($ai->reserve($slot, $units, 100))->toBe($answer)
            ->and($slot->hold()?->units)->toBe($answer === AiReserve::Held ? $units : null);
        $slot->release();
    });
    expect(apwHolds())->toBe($elsewhere > 0 ? 1 : 0)->and(apwBook())->toBe(['used' => 100, 'from_lots' => 0]);
})->with([
    'the lasting words are enough' => [30, 40, 0, 30, AiReserve::Held],
    'only the ending ones are missing' => [30, 40, 0, 50, AiReserve::Expiring],
    'the ending ones alone' => [0, 40, 0, 40, AiReserve::Expiring],
    'too few with the ending ones too, another part holding some' => [30, 40, 30, 50, AiReserve::Full],
    'enough lasting ones once another part lets go' => [60, 10, 20, 45, AiReserve::Full],
    'nothing ends, another part holds the rest' => [70, 0, 30, 50, AiReserve::Full],
]);

it('counts only the paid words of the website\'s own customer as about to run out', function (int $tenant, bool $byExpiry): void {
    apwMonth(100);
    apwLot(70);
    apwLot(40, tenant: $tenant, seconds: 90);

    // 100 of the month's 100 used: 80 fit only with the customer's own ending lot, 50 fit without it
    app(Tenancy::class)->enter(1, function () use ($tenant, $byExpiry): void {
        $units = $tenant === 1 ? 80 : 50;
        $period = app(AiGateway::class)->period();
        expect(app(AiUsageLedger::class)->refusedByExpiry($period, 'words', $units, 100, 120))->toBe($byExpiry);
    });
})->with([
    'its own lot' => [1, true],
    'the lot of another customer' => [2, false],
]);

it('says that paid words are about to run out wherever a call is refused for it, with nothing sent or charged', function (bool $billing, string $end, string $seoEnd): void {
    $message = 'Một phần từ AI mua thêm sắp hết hạn nên chưa dùng được cho lần này — chưa trừ từ AI nào. Thử lại với phần ngắn hơn'.$end;
    // the Google card has no shorter part to offer: its own sentence
    $seoMessage = 'Một phần từ AI mua thêm sắp hết hạn nên chưa dùng được cho lần gợi ý này — chưa trừ từ AI nào. '.$seoEnd;
    if ($billing) {
        app(Tenancy::class)->enter(1, fn () => grantRole($this->member, 'apw-billing', ['billing.manage']));
        $this->member = $this->member->fresh() ?? $this->member;
    }
    apwSeoFake();
    aiWordsPlan(100);
    apwMonth(100);
    $lot = apwLot(500, seconds: 90);

    ['plan' => $plan, 'part' => $part] = apwTranslate($this->member);
    expect($plan['ok'])->toBeTrue()->and($part)->toMatchArray(['ok' => false, 'message' => $message]);

    app(Tenancy::class)->enter(1, function () use ($message, $seoMessage): void {
        Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => apwPage($this->member)->ulid, 'locale' => 'vi'])
            ->call('suggestSeo')->assertSet('seoProposal', null)->assertSet('seoAiFailed', false)
            ->assertDispatched('bs-toast', text: $seoMessage, icon: 'error', stay: true);
        Livewire::actingAs($this->member)->test(ConsentNoticeSettings::class)
            ->set('text.vi.title', 'Tiêu đề riêng')->call('selectTab', 'en')->call('translate')
            ->assertSet('aiNote', $message);
        app(MailTemplateStore::class)->put('contact', 'vi', 'Cảm ơn {customer_name}', '<p>Chào {customer_name}</p>');
        expect(app(MailTemplateAiRun::class)->run('contact', 'en'))->toMatchArray(['ok' => false, 'stop' => true, 'message' => $message, 'words' => 0]);
    });

    TextTranslationAgent::assertNeverPrompted();
    SeoPairAgent::assertNeverPrompted();
    expect(apwLotLeft($lot))->toBe(500)->and(apwCharged())->toBe([])->and(apwHolds())->toBe(0)
        ->and(apwBook())->toBe(['used' => 100, 'from_lots' => 0]);
})->with([
    'billing' => [true, ' hoặc mua thêm từ AI.', 'Mua thêm từ AI để gợi ý tiếp.'],
    'no billing' => [false, ', hoặc nhờ người quản lý thanh toán của website mua thêm từ AI.', 'Nhờ người quản lý thanh toán của website mua thêm từ AI để gợi ý tiếp.'],
]);
