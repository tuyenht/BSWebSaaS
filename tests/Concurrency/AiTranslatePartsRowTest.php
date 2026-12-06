<?php

use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Admin\Support\Entries\EntryAiTranslation;
use App\Modules\Cms\Models\Entry;
use App\Modules\Shared\Ai\TextTranslationAgent;
use App\Modules\Tenancy\Context\SiteLocale as SiteLanguages;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The parts of one run (AI P0) really run side by side: while one part waits on the AI, the month's
 * row of the website's AI words is NOT locked, so another part of the same website can charge its
 * words at once (a part is charged only once its version is written, in its own savepoint). Staged on
 * two real connections: the "other part" charges on pgsql_admin with a short lock_timeout from inside
 * the first part's AI call, which would time out if the first part held the row.
 */

beforeEach(function (): void {
    seedTenancy(); // sites 1 / 2; the cascade empties ai_word_usage
    Cache::flush();
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key']);
});

it('leaves the month\'s row free while a part waits on the AI, and charges the part once written', function (): void {
    $period = app(Tenancy::class)->enter(1, fn (): string => app(AiWordQuota::class)->period());
    // the month's row exists: an earlier translation of this website
    DB::connection('pgsql_admin')->insert('insert into ai_word_usage (site_id, period, words_used) values (1, ?::date, 10)', [$period]);
    $waited = null;
    TextTranslationAgent::fake(function (string $prompt) use (&$waited, $period): array {
        $admin = DB::connection('pgsql_admin');
        $admin->beginTransaction();
        try {
            $admin->statement("set local lock_timeout = '300ms'");
            $admin->update('update ai_word_usage set words_used = words_used + 5 where site_id = 1 and period = ?::date', [$period]);
            $waited = false;
        } catch (Throwable) {
            $waited = true;
        } finally {
            $admin->commit();
        }

        return ['translations' => array_map(fn (string $text): string => 'EN: '.$text, json_decode($prompt, true))];
    });

    $words = app(Tenancy::class)->enter(1, function (): int {
        SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
        app(SiteLanguages::class)->forget();
        $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => []]);
        $page->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => 'gt-'.Str::lower(Str::random(6)), 'status' => 'draft', 'body' => ['blocks' => []]]);

        $result = app(EntryAiTranslation::class)->run($page, 'vi', 'en');
        expect($result['ok'])->toBeTrue();

        return $result['words'];
    });

    expect($waited)->toBeFalse()
        ->and((int) DB::connection('pgsql_admin')->table('ai_word_usage')->where('site_id', 1)->value('words_used'))->toBe(10 + 5 + $words);
});
