<?php

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Support\EntryCounts;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Services\SiteCounterBatch;
use App\Modules\Tenancy\Services\SiteCounters;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/*
 * SiteCounterBatch holds the running-total changes made in a transaction and writes them when the
 * outermost transaction commits, as its last writes, in the same transaction: a savepoint rolled back
 * drops its changes; a failed write rolls the whole transaction back; and the changes of two websites
 * handled one after the other by one process (a job, a worker) never mix.
 */

beforeEach(function (): void {
    seedTenancy();
});

/** @return array{0: int, 1: int} posts, posts on the website, of $site as committed */
function scbPosts(int $site = 1): array
{
    return app(Tenancy::class)->enter($site, fn (): array => array_values(app(SiteCounters::class)->read([EntryCounts::POSTS, EntryCounts::POSTS_PUBLIC])['values']));
}

function scbPost(string $status = 'published'): Entry
{
    $post = Entry::query()->create(['type' => 'post', 'status' => $status, 'published_at' => now()->subMinute()]);
    $post->translations()->create(['locale' => 'vi', 'title' => "Bài {$post->id}", 'slug' => "bai-{$post->id}", 'status' => $status === 'published' ? 'published' : 'draft', 'body' => ['blocks' => []]]);

    return $post;
}

it('drops the changes of a savepoint that rolled back, and keeps those of one released', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        scbPost();
        try {
            DB::transaction(function (): void {
                scbPost();
                DB::transaction(fn () => scbPost()); // released into the level that then rolls back
                throw new RuntimeException('this savepoint rolls back');
            });
        } catch (RuntimeException) {
        }
        DB::transaction(fn () => scbPost('draft')); // released into the outermost level
    });

    expect(scbPosts())->toBe([2, 1])
        ->and(app(Tenancy::class)->enter(1, fn (): int => Entry::query()->count()))->toBe(2);
});

it('writes the counters as the last statements before the commit, after every other write', function (): void {
    $log = [];
    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$log): void {
        $log[] = trim($query->sql);
    });
    Event::listen(TransactionCommitted::class, function (TransactionCommitted $event) use (&$log): void {
        if ($event->connection->transactionLevel() === 0) {
            $log[] = 'COMMIT';
        }
    });

    app(Tenancy::class)->enter(1, function (): void {
        $post = scbPost();
        $post->forceFill(['status' => 'archived'])->save();
        $post->forceFill(['status' => 'published'])->save();
        DB::table('entries')->where('id', $post->id)->update(['updated_at' => now()]); // a write after the changes
    });

    $commit = array_search('COMMIT', $log, true);
    $upserts = array_keys(array_filter($log, static fn (string $sql): bool => str_starts_with($sql, 'INSERT INTO site_counters')));
    expect($commit)->toBeInt()
        // one upsert per total (posts, posts on the website, their bytes), with nothing between them and the commit
        ->and($upserts)->toBe([$commit - 3, $commit - 2, $commit - 1])
        // just before them: the statement that checks the tenant context and bounds the lock wait
        ->and($log[$commit - 4])->toContain("current_setting('app.current_site_id', true)")
        ->and($log[$commit - 5])->toStartWith('update "entries"')
        ->and(scbPosts())->toBe([1, 1]);
});

it('rolls the whole transaction back when writing the counters fails at the commit', function (): void {
    expect(fn () => app(Tenancy::class)->enter(1, function (): void {
        scbPost();
        // a total whose name breaks the table's CHECK: its upsert fails inside the commit
        app(SiteCounterBatch::class)->add(1, ['Not A Metric' => 1]);
    }))->toThrow(QueryException::class);

    expect(DB::transactionLevel())->toBe(0)
        ->and(DB::connection()->getPdo()->inTransaction())->toBeFalse()
        // nothing of the work was committed: no entry, no total
        ->and(DB::connection('pgsql_admin')->table('entries')->where('site_id', 1)->count())->toBe(0)
        ->and(DB::connection('pgsql_admin')->table('site_counters')->where('site_id', 1)->count())->toBe(0);

    // the connection is clean: the next transaction commits as usual
    app(Tenancy::class)->enter(1, fn () => scbPost());
    expect(scbPosts())->toBe([1, 1]);
});

it('never writes one website\'s changes under another website\'s context, one after the other in one process', function (): void {
    // as a job or a worker does: website 1, then website 2, then 1 again, through the one scoped batch
    app(Tenancy::class)->enter(1, fn () => scbPost());
    app(Tenancy::class)->enter(2, fn () => scbPost('draft'));
    // a transaction of website 1 that rolls back leaves nothing behind for the next one
    try {
        app(Tenancy::class)->enter(1, function (): void {
            scbPost();
            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }
    app(Tenancy::class)->enter(2, fn () => scbPost());

    expect(scbPosts(1))->toBe([1, 1])
        ->and(scbPosts(2))->toBe([2, 1]);

    // a change recorded for website 2 inside website 1's transaction is refused at the commit, and
    // the transaction with it
    expect(fn () => app(Tenancy::class)->enter(1, function (): void {
        scbPost();
        app(SiteCounterBatch::class)->add(2, [EntryCounts::POSTS => 1]);
    }))->toThrow(RuntimeException::class, "tenant context is '1'");
    expect(scbPosts(1))->toBe([1, 1])
        ->and(scbPosts(2))->toBe([2, 1])
        ->and(DB::connection('pgsql_admin')->table('entries')->where('site_id', 1)->count())->toBe(1);
});
