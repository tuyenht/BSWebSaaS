<?php

use App\Modules\Cms\Actions\DuplicateEntry;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Actions\PublishScheduledEntry;
use App\Modules\Cms\Actions\TransitionEntryStatus;
use App\Modules\Cms\Actions\UnpublishExpiredEntry;
use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Support\CategoryItemCounts;
use App\Modules\Cms\Support\EntryCounts;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Services\SiteCounters;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/*
 * The website's page and post totals on "Tổng quan" (EntryCounts): every write of an entry moves
 * them in its own transaction, whichever action makes it; a bulk action writes them once at its end;
 * another website's totals never move; and counters:reconcile corrects a total that drifted.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

/** @return array<string, int> the four totals of $site */
function ecTotals(int $site = 1): array
{
    $read = fn (): array => app(SiteCounters::class)->read([EntryCounts::PAGES, EntryCounts::PAGES_PUBLIC, EntryCounts::POSTS, EntryCounts::POSTS_PUBLIC])['values'];

    // inside the website already entered, read there (entering again would leave it on the way out)
    return app(CurrentSite::class)->hasId() ? $read() : app(Tenancy::class)->enter($site, $read);
}

/** @return array{0: int, 1: int, 2: int, 3: int} pages, pages on the website, posts, posts on the website */
function ecFour(int $site = 1): array
{
    return array_values(ecTotals($site));
}

function ecEntry(string $type, string $status = 'draft', array $extra = []): Entry
{
    $entry = Entry::query()->create(['type' => $type, 'status' => $status, 'published_at' => $status === 'published' ? now()->subMinute() : null, ...$extra]);
    $entry->translations()->create(['locale' => 'vi', 'title' => "Mục {$entry->id}", 'slug' => "muc-{$entry->id}", 'status' => $status === 'published' ? 'published' : 'draft', 'body' => ['blocks' => []]]);

    return $entry->refresh();
}

function ecEditor(): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'ec-editor', ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish', 'entries.delete.any']));
    app(TeamContext::class)->forget();

    return $user->fresh() ?? $user;
}

it('counts a new page or post, and the ones on the website apart', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        ecEntry('page');
        ecEntry('page', 'published');
        ecEntry('post', 'published');
        ecEntry('post', 'scheduled', ['published_at' => now()->addDay()]);
    });

    expect(ecFour())->toBe([2, 1, 2, 1]);
});

it('moves the totals with a status change, a publish, a scheduled publish and an end time', function (): void {
    $editor = ecEditor();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        $page = ecEntry('page');
        app(PublishEntry::class)->handle($page->fresh(), 'vi', $editor);
        expect(ecFour())->toBe([1, 1, 0, 0]);
        app(TransitionEntryStatus::class)->handle($page->fresh(), EntryStatus::Draft, $editor);
        expect(ecFour())->toBe([1, 0, 0, 0]);

        // a scheduled post going live when its time comes
        $post = ecEntry('post', 'scheduled', ['published_at' => now()->subMinute()]);
        expect(app(PublishScheduledEntry::class)->handle($post->fresh()))->toBeTrue();
        expect(ecFour())->toBe([1, 0, 1, 1]);

        // its end time passing takes it off the website: archived, still counted, no longer public
        $post->forceFill(['expires_at' => now()->subSecond()])->save();
        expect(app(UnpublishExpiredEntry::class)->handle($post->fresh()))->toBe(UnpublishExpiredEntry::UNPUBLISHED)
            ->and(Entry::query()->whereKey($post->id)->value('status'))->toBe('archived');
        expect(ecFour())->toBe([1, 0, 1, 0]);

        // a new end time in the future changes nothing on the totals
        $live = ecEntry('post', 'published');
        $live->forceFill(['expires_at' => now()->addWeek()])->save();
        expect(ecFour())->toBe([1, 0, 2, 1]);
    });
});

it('counts a duplicate, a move to the Trash, a restore and a delete for good', function (): void {
    $editor = ecEditor();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        $page = ecEntry('page', 'published');
        $copy = app(DuplicateEntry::class)->handle($page->fresh(), $editor);
        expect($copy->status)->not->toBe('published')
            ->and(ecFour())->toBe([2, 1, 0, 0]);

        $page->delete();
        expect(ecFour())->toBe([1, 0, 0, 0]);
        $page->delete(); // already in the Trash: nothing more
        expect(ecFour())->toBe([1, 0, 0, 0]);
        $page->restore();
        expect(ecFour())->toBe([2, 1, 0, 0]);

        $page->delete();
        Entry::withTrashed()->whereKey($page->id)->firstOrFail()->forceDelete(); // purged from the Trash
        expect(ecFour())->toBe([1, 0, 0, 0]);
        $copy->fresh()?->forceDelete(); // deleted for good straight away
        expect(ecFour())->toBe([0, 0, 0, 0]);
    });
});

it('writes a bulk action\'s totals once, at its end, and drops a row that rolled back', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $posts = [ecEntry('post', 'published'), ecEntry('post', 'published'), ecEntry('post')];
        $writes = 0;
        DB::listen(function ($query) use (&$writes): void {
            $writes += str_starts_with(ltrim($query->sql), 'INSERT INTO site_counters') ? 1 : 0;
        });

        $counts = app(CategoryItemCounts::class);
        $counts->batch(function () use ($posts, $counts): void {
            foreach ($posts as $i => $post) {
                try {
                    $counts->batch(fn () => DB::transaction(function () use ($post, $i): void {
                        $post->delete();
                        if ($i === 2) {
                            throw new RuntimeException('this row fails');
                        }
                    }));
                } catch (RuntimeException) {
                }
            }
            expect(ecFour())->toBe([0, 0, 3, 2]); // nothing written yet
        });

        // two metrics, written once each for the two rows that went to the Trash
        expect($writes)->toBe(2)
            ->and(ecFour())->toBe([0, 0, 1, 0]);
    });
});

it('never moves or shows another website\'s totals', function (): void {
    app(Tenancy::class)->enter(1, fn () => ecEntry('post', 'published'));
    app(Tenancy::class)->enter(2, fn () => ecEntry('page'));

    expect(ecFour(1))->toBe([0, 0, 1, 1])
        ->and(ecFour(2))->toBe([1, 0, 0, 0]);
    // site 2 sees no row of site 1, even asking for it by id (RLS)
    $seen = app(Tenancy::class)->enter(2, fn (): int => (int) DB::selectOne('SELECT count(*) AS n FROM site_counters WHERE site_id = 1')->n);
    expect($seen)->toBe(0);
});

it('corrects a drifted total on the nightly reconcile, and finds nothing on the next run', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        ecEntry('page', 'published');
        ecEntry('post', 'published');
        ecEntry('post');
        // a write that missed its counter, then a total that drifted the other way
        app(SiteCounters::class)->addMany([EntryCounts::POSTS => 5, EntryCounts::PAGES_PUBLIC => -1]);
    });
    expect(ecFour())->toBe([1, 0, 7, 1]);

    Log::spy();
    $this->artisan('counters:reconcile')->assertSuccessful();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'Site counter drifted'
        && $context['metric'] === EntryCounts::POSTS && $context['from'] === 7 && $context['to'] === 2);

    expect(ecFour())->toBe([1, 1, 2, 1]);
    $this->artisan('counters:reconcile')->expectsOutputToContain('corrected 0')->assertSuccessful();
});
