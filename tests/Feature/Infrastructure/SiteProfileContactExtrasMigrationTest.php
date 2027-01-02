<?php

declare(strict_types=1);

use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Tenancy\Models\SiteProfileTranslation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * The migration of what a business says beside its address and its number: the address's name and the main
 * number's name per language, the other numbers, the links to its app. up() adds columns the app may write and
 * runs twice; down() never drops what a customer wrote.
 */

/** @return array<string, array{string, int|null, string}> column → type, length, nullable */
function contactExtraColumns(): array
{
    $columns = [];
    foreach (DB::connection('pgsql_admin')->select(
        "select column_name, data_type, character_maximum_length, is_nullable from information_schema.columns
         where table_schema = current_schema() and table_name in ('site_profiles', 'site_profile_translations')
           and column_name in ('address_label', 'phone_label', 'more_phones', 'app_store_url', 'google_play_url') order by column_name"
    ) as $column) {
        $columns[$column->column_name] = [$column->data_type, $column->character_maximum_length, $column->is_nullable];
    }

    return $columns;
}

/** Runs one way of the migration as migrations run: privileged, in a transaction. */
function contactExtraMigrate(string $way): void
{
    $migration = require database_path('migrations/2211_01_01_000000_add_address_label_and_contact_extras_to_site_profiles.php');
    assert($migration instanceof Migration);
    $original = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    try {
        DB::transaction(fn () => $migration->{$way}());
    } finally {
        DB::setDefaultConnection($original);
    }
}

beforeEach(function (): void {
    seedTenancy();
});

it('adds columns the app may write, empty on a website that has said nothing, and runs twice', function (): void {
    $columns = contactExtraColumns();
    expect($columns)->toBe([
        'address_label' => ['character varying', 255, 'YES'],
        'app_store_url' => ['character varying', 255, 'YES'],
        'google_play_url' => ['character varying', 255, 'YES'],
        'more_phones' => ['jsonb', null, 'NO'],
        'phone_label' => ['character varying', 255, 'YES'],
    ]);
    foreach (['site_profiles' => ['more_phones', 'app_store_url', 'google_play_url'], 'site_profile_translations' => ['address_label', 'phone_label']] as $table => $names) {
        foreach ($names as $name) {
            expect(DB::connection('pgsql_admin')->scalar("select has_column_privilege('app_user', ?, ?, 'UPDATE')", [$table, $name]))->toBeTrue();
        }
    }

    app(Tenancy::class)->enter(1, function (): void {
        SiteProfile::query()->updateOrCreate([], ['phone' => '0901 234 567']);
        expect(SiteProfile::query()->firstOrFail()->getRawOriginal('more_phones'))->toBe('[]');
    });
    $admin = DB::connection('pgsql_admin');
    $admin->flushQueryLog();
    $admin->enableQueryLog();
    contactExtraMigrate('up');
    $ran = array_column($admin->getQueryLog(), 'query');
    $admin->disableQueryLog();
    expect(contactExtraColumns())->toBe($columns);

    // both tables are held before the first change, in the order the pages read them
    $at = static fn (string $start): int|false => array_find_key($ran, static fn (string $sql): bool => str_starts_with($sql, $start)) ?? false;
    expect($at('LOCK TABLE public.site_profiles, public.site_profile_translations IN ACCESS EXCLUSIVE MODE'))->toBeInt()->toBeLessThan($at('ALTER TABLE'));
});

it('takes only a list as the other numbers', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $profile = SiteProfile::query()->updateOrCreate([], ['phone' => '0901 234 567']);
        expect(fn () => DB::transaction(fn () => DB::table('site_profiles')->where('site_id', 1)->where('id', $profile->id)->update(['more_phones' => '{"a": 1}'])))
            ->toThrow(QueryException::class, 'site_profiles_more_phones_check');
    });
});

it('refuses to roll back over what a customer wrote, and drops nothing', function (string $table, array $written): void {
    app(Tenancy::class)->enter(1, function () use ($table, $written): void {
        $profile = SiteProfile::query()->updateOrCreate([], ['phone' => '0901 234 567']);
        $row = $table === 'site_profiles' ? $profile : SiteProfileTranslation::query()->updateOrCreate(['site_profile_id' => $profile->id, 'locale' => 'vi']);
        DB::table($table)->where('site_id', 1)->where('id', $row->getKey())->update($written);
    });
    $column = array_key_first($written);
    try {
        expect(fn () => contactExtraMigrate('down'))->toThrow(RuntimeException::class, "1 row(s) of {$table}.{$column}")
            ->and(contactExtraColumns())->toHaveCount(5);
    } finally {
        DB::connection('pgsql_admin')->table('site_profiles')->where('site_id', 1)->delete();
    }
})->with([
    'the name of the address' => ['site_profile_translations', ['address_label' => 'Cửa hàng Hà Nội']],
    'the name of the number' => ['site_profile_translations', ['phone_label' => 'Kinh doanh']],
    'another number' => ['site_profiles', ['more_phones' => '[{"key": "a1", "number": "0902 000 000", "label": {"vi": "Kho"}}]']],
    'a link to the app' => ['site_profiles', ['app_store_url' => 'https://apps.apple.com/app/id1']],
    'the other link to the app' => ['site_profiles', ['google_play_url' => 'https://play.google.com/store/apps/details?id=a']],
]);

it('drops the columns when nothing is written in them, and up() puts them back', function (): void {
    DB::connection('pgsql_admin')->table('site_profiles')->delete();
    try {
        contactExtraMigrate('down');
        contactExtraMigrate('down');
        $dropped = contactExtraColumns();
    } finally {
        contactExtraMigrate('up');
    }
    expect($dropped)->toBe([])->and(contactExtraColumns())->toHaveCount(5);
})->skip(getenv('CI') !== 'true', 'drops and re-adds columns: runs on CI\'s own database only');
