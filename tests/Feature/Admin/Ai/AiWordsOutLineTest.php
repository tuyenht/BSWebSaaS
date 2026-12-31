<?php

use App\Modules\Admin\Livewire\Catalog\Editor as ProductEditor;
use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Ai\AiQuotaBook;
use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Models\Entry;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\SiteLocale as SiteLanguages;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * No AI word left: the editors say so on the page, on a line under the language bar and under the Google
 * card's button, with the way to buy more for who may buy. No AI is called.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableCatalog();
    resetAiLedger();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    Cache::flush();
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key']);
});

afterEach(function (): void {
    resetAiLedger();
});

const AWO_BUY = 'Đã dùng hết từ AI tháng này — liên hệ bộ phận hỗ trợ hoặc mua thêm từ AI.';
const AWO_ASK = 'Đã dùng hết từ AI tháng này — nhờ người quản lý thanh toán của website mua thêm từ AI.';

function awoMember(string ...$extra): User
{
    $user = User::factory()->create();
    $permissions = ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish', 'catalog.view', 'catalog.manage', ...$extra];
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'awo-'.Str::lower(Str::random(6)), $permissions));

    return $user->fresh() ?? $user;
}

/** The plan gives 100 words this month and $used of them are used. */
function awoWords(int $used): void
{
    DB::connection('pgsql_admin')->table('ai_usage_monthly')->updateOrInsert(
        ['tenant_id' => 1, 'period' => app(AiQuotaBook::class)->period()],
        ['words_used' => $used],
    );
}

/** Vietnamese and English on site 1. */
function awoLanguages(): void
{
    SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
    app(SiteLanguages::class)->forget();
}

function awoOpen(string $kind, User $member): Testable
{
    if ($kind === 'product') {
        $product = Product::query()->create(['status' => 'draft', 'price' => 1250000, 'stock' => 12, 'sku' => 'AW-'.Str::upper(Str::random(6))]);
        $product->translations()->create(['locale' => 'vi', 'name' => 'Mũi khoan', 'slug' => 'mui-khoan-'.Str::lower(Str::random(6))]);

        return Livewire::actingAs($member)->test(ProductEditor::class, ['ulid' => $product->ulid, 'locale' => 'vi']);
    }
    $entry = Entry::query()->create(['type' => $kind, 'status' => 'draft', 'author_id' => $member->id, 'meta' => []]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Tin mới', 'slug' => 'tin-moi-'.Str::lower(Str::random(6)), 'status' => 'draft', 'excerpt' => 'Tóm tắt',
        'body' => ['blocks' => [['id' => 'blk-one-01', 'type' => 'richtext_html', 'props' => ['html' => '<p>Nhận chi tiết mẫu và sản xuất loạt.</p>']]]]]);

    return Livewire::actingAs($member)->test(Editor::class, ['ulid' => $entry->ulid, 'locale' => 'vi']);
}

/** The line with this id as drawn (its markup, and its words without the tags), or null. */
function awoLine(string $html, string $id): ?array
{
    if (preg_match('/<p[^>]*\bid="'.$id.'"[^>]*>(.*?)<\/p>/s', $html, $m) !== 1) {
        return null;
    }

    return ['markup' => $m[0], 'text' => trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES))];
}

/** The attributes of the button that carries $marker. */
function awoButton(string $html, string $marker): string
{
    preg_match('/<button[^>]*\b'.$marker.'\b[^>]*>/s', $html, $m);

    return $m[0] ?? '';
}

it('says under the language bar that the words are used up, with the way to buy them', function (string $kind, array $extra, string $sentence, bool $link): void {
    $member = awoMember(...$extra);

    app(Tenancy::class)->enter(1, function () use ($kind, $member, $sentence, $link): void {
        awoLanguages();
        aiWordsPlan(100);
        awoWords(100);

        $html = awoOpen($kind, $member)->html();
        $line = awoLine($html, 'lb-ai-out');
        expect($line)->not->toBeNull()
            ->and($line['text'])->toBe($sentence)
            ->and($line['markup'])->toContain('role="status"')
            ->and(substr_count($html, 'id="lb-ai-out"'))->toBe(1)
            ->and(awoButton($html, 'data-ai-translate'))->toContain('aria-describedby="lb-ai-out lb-ai-pv"')->toContain('title="'.e($sentence).'"');
        if ($link) {
            expect($line['markup'])->toMatch('/<a href="[^"]*#pu-words" wire:navigate[^>]*>mua thêm từ AI<\/a>/');
        } else {
            expect($line['markup'])->not->toContain('<a ');
        }
    });
})->with(['post', 'product'])->with([
    'may buy' => [['billing.manage', 'settings.manage'], AWO_BUY, true],
    'may buy, no way into the plan page' => [['billing.manage'], AWO_BUY, false],
    'may not buy' => [['settings.manage'], AWO_ASK, false],
]);

it('says in the product editor, while the platform invites to a higher plan, that the button is locked and whom to ask', function (string $kind, array $extra, string $sentence): void {
    app(UpgradeInvitation::class)->set(true);
    $member = awoMember(...$extra);

    app(Tenancy::class)->enter(1, function () use ($kind, $member, $sentence): void {
        awoLanguages();
        aiWordsPlan(100);
        awoWords(100);

        $html = awoOpen($kind, $member)->html();
        expect(awoLine($html, 'lb-ai-out')['text'] ?? null)->toBe($sentence)
            ->and(awoButton($html, 'data-ai-translate'))->toContain('title="'.e($sentence).'"');
    });
})->with([
    'product, may not buy' => ['product', ['settings.manage'], 'Đã hết từ AI trong tháng này — nút Dịch tạm khóa. Nhờ người quản lý thanh toán của website nâng gói hoặc mua thêm từ AI.'],
    'product, may buy' => ['product', ['billing.manage', 'settings.manage'], AWO_BUY],
    'post, may not buy' => ['post', ['settings.manage'], AWO_ASK],
]);

it('draws no line while words are left, while AI is off, or while the plan locks the assistant', function (string $kind, int $plan, bool $on): void {
    $member = awoMember('billing.manage', 'settings.manage');
    if (! $on) {
        config(['ai.providers.anthropic.key' => '']);
    }

    app(Tenancy::class)->enter(1, function () use ($kind, $member, $plan): void {
        awoLanguages();
        aiWordsPlan($plan);

        $html = awoOpen($kind, $member)->html();
        expect($html)->not->toContain('data-ai-words-out');
    });
})->with([
    'words left, post' => ['post', 100, true],
    'words left, product' => ['product', 100, true],
    'AI off' => ['post', 100, false],
    'locked product' => ['product', 0, true],
]);

it('asks who may buy once a request, for the bar and the card together', function (): void {
    $member = awoMember('billing.manage', 'settings.manage');

    app(Tenancy::class)->enter(1, function () use ($member): void {
        awoLanguages();
        aiWordsPlan(100);
        awoWords(100);
        $asked = 0;
        DB::listen(function ($query) use (&$asked): void {
            $asked += in_array('billing.manage', $query->bindings, true) ? 1 : 0;
        });

        $html = awoOpen('page', $member)->html();
        expect($html)->toContain('id="lb-ai-out"')->toContain('id="entry-seo-ai-out"')
            ->and($asked)->toBe(1);
    });
});

it('puts the same line under the Google card button in place of its reason line', function (array $extra, string $sentence, bool $link): void {
    $member = awoMember(...$extra);

    app(Tenancy::class)->enter(1, function () use ($member, $sentence, $link): void {
        aiWordsPlan(100);
        awoWords(100);

        $html = awoOpen('page', $member)->html();
        $line = awoLine($html, 'entry-seo-ai-out');
        expect($line)->not->toBeNull()
            ->and($line['text'])->toBe($sentence)
            ->and($line['markup'])->toContain('role="status"')
            ->and(str_contains($line['markup'], '<a '))->toBe($link)
            ->and(awoButton($html, 'data-seo-ask'))->toContain('aria-describedby="entry-seo-ai-out"')->toContain('title="'.e($sentence).'"')
            ->and($html)->toMatch('/id="entry-seo-ai-why" data-seo-why[^>]*x-cloak/');
    });
})->with([
    'may buy' => [['billing.manage', 'settings.manage'], AWO_BUY, true],
    'may not buy' => [[], AWO_ASK, false],
]);

it('keeps the card\'s own sentence while some words are left, fewer than a run needs', function (): void {
    $member = awoMember('billing.manage', 'settings.manage');

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aiWordsPlan(100);
        awoWords(90);

        $c = awoOpen('page', $member)->assertSee('Không đủ từ AI — cần ~45, còn 10.');
        expect($c->html())->not->toContain('data-ai-words-out')
            ->and(awoButton($c->html(), 'data-seo-ask'))->toContain('aria-describedby="entry-seo-ai-why"');
    });
});

it('adds and removes the lines when the editor learns a new balance', function (): void {
    $member = awoMember('billing.manage', 'settings.manage');

    app(Tenancy::class)->enter(1, function () use ($member): void {
        awoLanguages();
        aiWordsPlan(100);
        $c = awoOpen('page', $member);
        expect($c->html())->not->toContain('data-ai-words-out');

        awoWords(100);
        $c->call('suggestSeo');
        expect($c->html())->toContain('id="lb-ai-out"')->toContain('id="entry-seo-ai-out"')
            ->and(awoButton($c->html(), 'data-ai-translate'))->toContain('aria-disabled="true"');

        // some words again: neither line stays, and the translate button may be pressed
        awoWords(90);
        $c->call('suggestSeo');
        expect($c->html())->not->toContain('data-ai-words-out')
            ->and(awoButton($c->html(), 'data-ai-translate'))->not->toBe('')->not->toContain('aria-disabled="true"')->not->toContain(AWO_BUY);
    });
});

it('cuts the sentence with a link from the same words as the one without', function (string $locale): void {
    $filled = __('entries.ai.out_buy', ['buy' => __('entries.ai.out_buy_link', [], $locale)], $locale);
    $plain = __('entries.ai.err_out', [], $locale);
    expect($filled)->toBe($plain);
})->with(['vi', 'en', 'zh', 'ja']);
