<?php

use App\Modules\Admin\Models\AiWordUsage;
use App\Modules\Admin\Support\Ai\AiAttempt;
use App\Modules\Admin\Support\Ai\AiUsageLedger;
use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Shared\Ai\AnthropicTextTranslator;
use App\Modules\Shared\Ai\TextTranslationAgent;
use App\Modules\Tenancy\Actions\OverrideSiteFeature;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Exceptions\FeatureChangeRejectedException;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * A website's monthly AI words (FeatureRegistry `ai.words_monthly`, read against the subscription's
 * pooled month since 2108_01_01_000200) and the P0 per-website book ai_word_usage: the table's
 * shape (a website's own rows, RLS forced, one site-led unique key that is the upsert's target, the
 * app's three rights), the charge that never passes the limit, the month read in one statement, and
 * the translator behind «Dịch sang N ngôn ngữ» (laravel/ai faked: never a real call).
 */

beforeEach(function (): void {
    seedTenancy(); // sites 1 / 2; the cascade empties ai_word_usage and site_features
    resetAiLedger();
});

/** Charges $words to the current website's subscription through the ledger, as a part's settle does. */
function awqSettle(int $words, int $limit): int
{
    $ulid = (string) Str::ulid();

    return app(AiUsageLedger::class)->settle(new AiAttempt(
        ulid: $ulid, requestUlid: $ulid, attempt: 1, task: 'translate', channelId: 0, keyId: null, status: 'ok',
        period: app(AiWordQuota::class)->period(), book: 'words', units: $words, limit: $limit,
    ))->used;
}

function awqShape(): array
{
    $db = DB::connection('pgsql_admin');

    return [
        'columns' => collect($db->select("select column_name, data_type, is_nullable from information_schema.columns where table_name = 'ai_word_usage' order by ordinal_position"))
            ->mapWithKeys(fn ($r): array => [$r->column_name => $r->data_type.($r->is_nullable === 'YES' ? ' null' : '')])->all(),
        'indexes' => collect($db->select("select indexname, indexdef from pg_indexes where tablename = 'ai_word_usage' order by indexname"))->mapWithKeys(fn ($r): array => [$r->indexname => $r->indexdef])->all(),
        'rls' => (array) $db->selectOne("select relrowsecurity, relforcerowsecurity from pg_class where relname = 'ai_word_usage'"),
        'policies' => collect($db->select("select policyname, qual, with_check from pg_policies where tablename = 'ai_word_usage'"))->map(fn ($r): array => (array) $r)->all(),
        'checks' => collect($db->select("select conname from pg_constraint where conrelid = 'ai_word_usage'::regclass and contype = 'c' order by conname"))->pluck('conname')->all(),
        'fk' => $db->scalar("select confdeltype from pg_constraint where conrelid = 'ai_word_usage'::regclass and contype = 'f' and confrelid = 'sites'::regclass"),
        'grants' => collect($db->select("select privilege_type from information_schema.role_table_grants where table_name = 'ai_word_usage' and grantee = 'app_user' order by privilege_type"))->pluck('privilege_type')->all(),
    ];
}

it('builds the usage table a website keeps to itself, and takes it down and up again', function (): void {
    $migration = require base_path('database/migrations/2106_01_01_000000_create_ai_word_usage_table.php');
    $previous = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');

    try {
        $after = awqShape();
        expect($after['columns'])->toBe([
            'id' => 'bigint', 'site_id' => 'bigint', 'period' => 'date', 'words_used' => 'integer',
            'created_at' => 'timestamp with time zone', 'updated_at' => 'timestamp with time zone',
        ])
            ->and($after['indexes'])->toHaveKeys(['ai_word_usage_pkey', 'ai_word_usage_site_period_unique'])
            ->and($after['indexes']['ai_word_usage_site_period_unique'])->toContain('(site_id, period)')
            ->and($after['rls'])->toBe(['relrowsecurity' => true, 'relforcerowsecurity' => true])
            ->and($after['policies'])->toHaveCount(1)
            ->and($after['policies'][0]['policyname'])->toBe('ai_word_usage_site_isolation')
            ->and($after['policies'][0]['qual'])->toContain("current_setting('app.current_site_id'::text, true)")
            ->and($after['policies'][0]['with_check'])->toContain("current_setting('app.current_site_id'::text, true)")
            ->and($after['checks'])->toBe(['ai_word_usage_period_check', 'ai_word_usage_words_used_check'])
            ->and($after['fk'])->toBe('c') // ON DELETE CASCADE
            ->and($after['grants'])->toBe(['INSERT', 'SELECT', 'UPDATE']);

        DB::transaction(fn () => $migration->down());
        expect(DB::connection('pgsql_admin')->scalar("select to_regclass('ai_word_usage')"))->toBeNull();

        DB::transaction(fn () => $migration->up());
        expect(awqShape())->toEqual($after);
    } finally {
        if (DB::connection('pgsql_admin')->scalar("select to_regclass('ai_word_usage')") === null) {
            DB::transaction(fn () => $migration->up());
        }
        DB::setDefaultConnection($previous);
    }
});

it('refuses a month that is not a first day and a negative count', function (string $sql): void {
    expect(fn () => DB::connection('pgsql_admin')->insert($sql))->toThrow(QueryException::class);
})->with([
    'not a first day' => "insert into ai_word_usage (site_id, period, words_used) values (1, '2026-12-04', 1)",
    'below zero' => "insert into ai_word_usage (site_id, period, words_used) values (1, '2026-12-01', -1)",
]);

it('counts words only while the month stays within its limit, and never passes it', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $quota = app(AiWordQuota::class);
        expect($quota->state())->toBe(['used' => 0, 'limit' => 20000, 'left' => 20000, 'from_lots' => 0, 'lots_left' => 0])
            ->and($quota->charge(8, 10))->toBe(8)
            ->and($quota->charge(3, 10))->toBeNull() // 11 would pass 10: nothing counted
            ->and($quota->charge(2, 10))->toBe(10)
            ->and($quota->charge(1, 10))->toBeNull()
            ->and($quota->charge(11, 5))->toBeNull();
        expect(AiWordUsage::query()->sole()->words_used)->toBe(10)
            ->and(AiWordUsage::query()->sole()->period->toDateString())->toBe($quota->period())
            ->and($quota->period())->toEndWith('-01');
    });
});

it('compares a limit wider than an int, as the pool of a customer with many websites can be', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $quota = app(AiWordQuota::class);
        expect($quota->charge(5, 3_000_000_000))->toBe(5)
            ->and($quota->charge(7, 3_000_000_000))->toBe(12)
            ->and($quota->charge(1, 12))->toBeNull()
            // the month's count is an int: past it, a wider limit refuses instead of failing the statement
            ->and($quota->charge(2_147_483_000, 3_000_000_000))->toBe(2_147_483_012)
            ->and($quota->charge(1_000, 3_000_000_000))->toBeNull()
            ->and($quota->charge(635, 3_000_000_000))->toBe(2_147_483_647);
    });
});

it('reads the limit from the customer\'s plan, then config, never from one website\'s override', function (): void {
    // adapted (owner 07/12/2026: «quota per purchased plan»): the feature is customer-wide, so a
    // website override is refused and a stray override row is not read
    expect(FeatureRegistry::all()[AiWordQuota::FEATURE])->toBe(['name' => 'Số từ AI mỗi tháng', 'kind' => 'limit', 'default' => 20000, 'scope' => 'tenant', 'pooled' => FeatureRegistry::AI_PER_WEBSITE]);
    config(['bs-ai.words_monthly' => 1500]);
    expect(FeatureRegistry::default(AiWordQuota::FEATURE))->toBe(1500);

    app(Tenancy::class)->enter(1, function (): void {
        expect(app(AiWordQuota::class)->state()['limit'])->toBe(1500)
            ->and(fn () => app(OverrideSiteFeature::class)->handle(AiWordQuota::FEATURE, 300))
            ->toThrow(FeatureChangeRejectedException::class);
        // a row written past the gate (an old override) changes nothing
        SiteFeature::query()->create(['feature_key' => AiWordQuota::FEATURE, 'value' => 300]);
        expect(app(AiWordQuota::class)->state()['limit'])->toBe(1500)
            ->and(app(Entitlement::class)->featureValue(AiWordQuota::FEATURE))->toBe(1500);
    });

    aiWordsPlan(400);
    foreach ([1, 2] as $site) {
        expect(app(Tenancy::class)->enter($site, fn (): int => app(AiWordQuota::class)->state()['limit']))->toBe(400);
    }

    app(Tenancy::class)->enter(1, function (): void {
        // the state reads the pooled ledger, so the words are charged there
        awqSettle(100, 400);
        expect(app(AiWordQuota::class)->state())->toBe(['used' => 100, 'limit' => 400, 'left' => 300, 'from_lots' => 0, 'lots_left' => 0]);
    });
    expect(app(Tenancy::class)->enter(2, fn (): array => app(AiWordQuota::class)->state()))->toBe(['used' => 100, 'limit' => 400, 'left' => 300, 'from_lots' => 0, 'lots_left' => 0]);
});

it('keeps a website\'s AI words to itself (RLS), and shows none without a website', function (): void {
    app(Tenancy::class)->enter(2, fn () => app(AiWordQuota::class)->charge(40, 100));
    app(Tenancy::class)->enter(1, fn () => app(AiWordQuota::class)->charge(7, 100));

    app(Tenancy::class)->enter(1, function (): void {
        // adapted: the legacy book stays the website's own; the quota state is now the customer's pool
        // (see 'pools the month of every website of one customer' below), so it is not read here
        expect(AiWordUsage::query()->pluck('words_used')->all())->toBe([7])
            ->and(DB::scalar('select count(*) from ai_word_usage'))->toBe(1); // RLS, not only the model's scope
    });
    // a row for another website cannot be written from this one (WITH CHECK)
    expect(fn () => app(Tenancy::class)->enter(2, fn () => DB::insert(
        "insert into ai_word_usage (site_id, period, words_used) values (1, date_trunc('month', now())::date - interval '1 month', 1)",
    )))->toThrow(QueryException::class);

    // with no website chosen, none is visible
    DB::transaction(function (): void {
        expect(DB::table('ai_word_usage')->count())->toBe(0);
    });
});

it('pools the month of every website of one customer, in the month of Asia/Ho_Chi_Minh', function (): void {
    expect(app(Tenancy::class)->enter(1, fn (): string => app(AiWordQuota::class)->period()))
        ->toBe(now('Asia/Ho_Chi_Minh')->startOfMonth()->toDateString());

    app(Tenancy::class)->enter(1, fn () => awqSettle(30, 100));
    app(Tenancy::class)->enter(2, fn () => awqSettle(25, 100));

    // sites 1 and 2 belong to tenant 1: each sees the customer's 55 words
    expect(app(Tenancy::class)->enter(1, fn (): array => app(AiWordQuota::class)->state()))->toBe(['used' => 55, 'limit' => 20000, 'left' => 19945, 'from_lots' => 0, 'lots_left' => 0])
        ->and(app(Tenancy::class)->enter(2, fn (): array => app(AiWordQuota::class)->state()))->toBe(['used' => 55, 'limit' => 20000, 'left' => 19945, 'from_lots' => 0, 'lots_left' => 0])
        ->and((int) DB::connection('pgsql_admin')->table('ai_usage_monthly')->where('tenant_id', 1)->value('words_used'))->toBe(55);
});

it('counts the words of formatted text without its markup', function (): void {
    expect(AiWordQuota::words(['Xin chào bạn', '<p>Một <strong>hai</strong>&nbsp;ba</p>', '   ']))->toBe(6);
});

it('counts scripts written without spaces by character, so the quota limits them too', function (array $texts, int $words): void {
    expect(AiWordQuota::words($texts))->toBe($words);
})->with([
    'Chinese: one word a character, the full stop none' => [['产品价格。'], 4],
    'Japanese: kana and kanji one each, the comma none' => [['こんにちは、世界'], 7],
    'Latin inside Chinese' => [['iPhone的价格'], 4],
    'Thai: four letters a word, a part rounded up' => [['สวัสดีครับ'], 3],
    'fullwidth letters and digits' => [['ＡＢＣ１２'], 5],
    'a lone dash or bullet is not a word' => [['Hello — world • ok'], 3],
    'a text of symbols alone still counts one' => [['★★★', '&mdash;', '   '], 2],
]);

it('counts long parts by their length, so text joined without spaces is paid for', function (array $texts, int $words): void {
    expect(AiWordQuota::words($texts))->toBe($words);
})->with([
    'words joined by commas' => [[str_repeat('word,', 500)], 157],
    'letters with no space at all' => [[str_repeat('a', 20000)], 1250],
    'words joined by a word joiner' => [[str_repeat("word\u{2060}", 500)], 500],
    'emoji in one run' => [[str_repeat('😀', 30)], 2],
    'Tai Viet, four letters a word' => [[implode('', array_map(mb_chr(...), range(0xAA80, 0xAA87)))], 2],
    'Yi, one word a character' => [[implode('', array_map(mb_chr(...), range(0xA000, 0xA009)))], 10],
    'text inside markup counts by its length' => [['<a title="'.str_repeat('x ', 200).'">ok</a>'], 27],
    'invalid UTF-8 still counts' => [["\xff\xfe abc"], 1],
    'an ordinary sentence is unchanged' => [['Chúng tôi trả lời trong ngày'], 6],
    'an English sentence counts its words' => [['We answer every request within one business day, including holidays.'], 10],
    'a long German word in a sentence is one' => [['Wir bieten Unternehmensberatung für kleine Firmen'], 6],
    'a German business sentence counts its words' => [['Die Datenschutzerklärung beschreibt die Verarbeitung personenbezogener Daten.'], 7],
    'a link counts by its length' => [['Xem https://example.com/'.str_repeat('a', 46)], 5],
]);

it('gives words back to the month they were charged in, never below 0', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $quota = app(AiWordQuota::class);
        $period = $quota->period();
        // adapted: read back from the legacy book itself (state() reads the pooled ledger now)
        expect($quota->charge(10, 100))->toBe(10);
        $quota->refund(4, $period);
        expect(AiWordUsage::query()->sole()->words_used)->toBe(6);
        $quota->refund(50, $period);
        expect(AiWordUsage::query()->sole()->words_used)->toBe(0);
        // another month's row is not touched, and a month with no row stays without one
        $quota->refund(3, '2020-01-01');
        expect(AiWordUsage::query()->count())->toBe(1);
    });
});

it('translates every text in one call, aligned to the inputs', function (): void {
    TextTranslationAgent::fake([['translations' => ['Hello', 'World']]]);

    expect((new AnthropicTextTranslator)->translate(['Xin chào', 'Thế giới'], 'vi', 'en'))->toBe(['Hello', 'World']);
    TextTranslationAgent::assertPrompted(fn ($prompt): bool => $prompt->prompt === '["Xin chào","Thế giới"]'
        && str_contains((string) $prompt->agent->instructions(), 'Vietnamese (vi) into English (en)'));
    TextTranslationAgent::assertPromptedTimes(1);
});

it('takes nothing from an answer of the wrong length, after trying once more', function (): void {
    TextTranslationAgent::fake([['translations' => ['Hello']], ['translations' => ['Hello', 'World', 'Extra']]]);

    expect((new AnthropicTextTranslator)->translate(['Xin chào', 'Thế giới'], 'vi', 'en'))->toBe([null, null]);
    TextTranslationAgent::assertPromptedTimes(2);
});

it('uses a good second answer after a failed first one', function (): void {
    TextTranslationAgent::fake([['translations' => 'not a list'], ['translations' => ['Hello', 'World']]]);

    expect((new AnthropicTextTranslator)->translate(['Xin chào', 'Thế giới'], 'vi', 'en'))->toBe(['Hello', 'World']);
    TextTranslationAgent::assertPromptedTimes(2);
});

it('does not try again when a second call would not fit in the time budget', function (): void {
    config(['bs-ai.translate.timeout' => 20, 'bs-ai.translate.budget' => 10]);
    TextTranslationAgent::fake([['translations' => ['Hello']], ['translations' => ['Hello', 'World']]]);

    expect((new AnthropicTextTranslator)->translate(['Xin chào', 'Thế giới'], 'vi', 'en'))->toBe([null, null]);
    TextTranslationAgent::assertPromptedTimes(1);
});

it('is on only while the provider has a key', function (): void {
    expect(AnthropicTextTranslator::configured())->toBeFalse();
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key']);
    expect(AnthropicTextTranslator::configured())->toBeTrue();
});
