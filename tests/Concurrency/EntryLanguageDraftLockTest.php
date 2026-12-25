<?php

use App\Modules\Cms\Actions\AddEntryLanguageDraft;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Data\EntryLanguageDraftData;
use App\Modules\Cms\Exceptions\EntryLanguageRejectedException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * A language is added to a draft under the entry's row lock, taken before anything is read. PHP runs
 * one statement at a time, so each race is staged on two real connections: the first write runs on
 * pgsql_admin and stays uncommitted while the second runs on the app connection with a short
 * lock_timeout. The second must wait (55P03), not read a state the first is about to change; run
 * again once the first has committed, it is refused.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy(); // sites 1 (a.test) / 2 (b.test)
    DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    $this->writer = User::factory()->create();
    $this->entry = app(Tenancy::class)->enter(1, function (): Entry {
        grantRole($this->writer, 'language-racer', ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish']);
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => [], 'author_id' => $this->writer->id]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => 'gioi-thieu', 'status' => 'draft', 'body' => ['blocks' => []]]);

        return $entry;
    });
});

/** Add English titled $title on the app connection; the reason or SQLSTATE it stopped with, null when written. */
function languageRaceAdd(Entry $entry, User $writer, string $title): ?string
{
    $previous = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql');

    try {
        return app(Tenancy::class)->enter(1, function () use ($entry, $writer, $title): ?string {
            DB::statement("set local lock_timeout = '300ms'");
            try {
                app(AddEntryLanguageDraft::class)->handle($entry, new EntryLanguageDraftData(locale: 'en', title: $title), $writer);
            } catch (EntryLanguageRejectedException $e) {
                return $e->reason;
            } catch (QueryException $e) {
                return (string) $e->getCode();
            }

            return null;
        });
    } finally {
        DB::setDefaultConnection($previous);
    }
}

/** What the second write got while $first was open on pgsql_admin, then once it had committed. */
function languageRace(Closure $first, Closure $second): array
{
    $previous = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    try {
        $whileOpen = app(Tenancy::class)->enter(1, function () use ($first, $second): ?string {
            $first();

            return $second();
        });
    } finally {
        DB::setDefaultConnection($previous);
    }

    return [$whileOpen, $second()];
}

it('writes one row when two add the same language at once', function (): void {
    $first = User::on('pgsql_admin')->findOrFail($this->writer->id);

    expect(languageRace(
        fn () => app(AddEntryLanguageDraft::class)->handle($this->entry, new EntryLanguageDraftData(locale: 'en', title: 'First'), $first),
        fn (): ?string => languageRaceAdd($this->entry, $this->writer, 'Second'),
    ))->toBe(['55P03', 'language_exists'])
        ->and(DB::connection('pgsql_admin')->table('entry_translations')->where('entry_id', $this->entry->id)->where('locale', 'en')->pluck('title')->all())->toBe(['First']);
});

it('waits for a publish or a move to the Trash under way, then refuses', function (string $case, string $reason): void {
    $first = User::on('pgsql_admin')->findOrFail($this->writer->id);

    expect(languageRace(
        function () use ($case, $first): void {
            $row = Entry::query()->findOrFail($this->entry->id);
            $case === 'publish' ? app(PublishEntry::class)->handle($row, 'vi', $first) : $row->delete();
        },
        fn (): ?string => languageRaceAdd($this->entry, $this->writer, 'Second'),
    ))->toBe(['55P03', $reason])
        ->and(DB::connection('pgsql_admin')->table('entry_translations')->where('entry_id', $this->entry->id)->pluck('locale')->all())->toBe(['vi']);
})->with([['publish', 'live'], ['trash', 'trashed']]);
