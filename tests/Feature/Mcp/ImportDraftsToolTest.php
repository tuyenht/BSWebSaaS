<?php

declare(strict_types=1);

use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Mcp\Support\CallLimits;
use App\Modules\Mcp\Support\OldWebsites;
use App\Modules\Media\Jobs\DropFreedObjects;
use App\Modules\Media\Services\ExternalImageFetcher;
use App\Modules\Media\Services\MediaUrlResolver;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Http\SafeHttp;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\Fixtures\WindowOver;

require_once __DIR__.'/helpers.php';
require_once __DIR__.'/at-parsing.php';
require_once __DIR__.'/../../Unit/Mcp/worker-time.php';

/*
 * import_drafts: items of an old website as drafts of the connection's website, tried out and made, read and typed;
 * who may, what it needs first, and what is told, logged and written down. DNS is answered here, every request faked.
 */

beforeEach(function (): void {
    mcpWebsites();
    mcpOn();
    Storage::fake('r2');
    Queue::fake([DropFreedObjects::class]);
    config(['media.storage_enforce' => false, 'media.driver' => 'cloudflare', 'media.cloudflare.base' => 'https://img.example.net']);
    Http::preventStrayRequests();
    app()->instance(SafeHttp::class, new SafeHttp(static fn (string $host): array => ['93.184.216.34']));
    app()->instance(ExternalImageFetcher::class, new class(app(CurrentSite::class)) extends ExternalImageFetcher
    {
        #[Override]
        protected function resolveHostIps(string $host): array
        {
            return ['93.184.216.34'];
        }
    });
    DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    $this->user = mcpStaff();
    $this->mcp = mcpRegistered();
    $this->token = mcpToken($this->user, $this->mcp);
});

afterEach(function (): void {
    \App\Modules\Import\Support\mcpAtParsing(null);
    mcpOff();
});

/**
 * The old website: its items by id, each with what differs from a plain page, and its files, each another picture,
 * but for those whose name begins with «mat», which are gone.
 *
 * @param  array<int, array<string, mixed>>  $items
 * @return ArrayObject<int, array{url: string, inside: bool}>
 */
function mcpDrfFake(array $items, ?Closure $reading = null): ArrayObject
{
    $seen = new ArrayObject;
    Http::fake(['*' => static function (Request $request) use ($items, $reading, $seen) {
        $url = $request->url();
        $seen->append(['url' => $url, 'inside' => DB::transactionLevel() > 0 || app(CurrentSite::class)->hasId()]);
        if (! str_contains($url, '/wp-json/')) {
            return str_starts_with(basename($url), 'mat') ? Http::response('', 404) : Http::response(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true).basename($url));
        }
        $reading === null ? null : $reading();
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $ids = array_map(intval(...), explode(',', (string) $query['include']));
        $body = str_contains($url, '/media')
            ? array_map(static fn (int $id): array => ['id' => $id, 'source_url' => $items[$id - 1000]['cover']], $ids)
            : array_map(static fn (int $id): array => [
                'id' => $id, 'type' => str_contains($url, '/posts') ? 'post' : 'page', 'link' => "https://cu.example/muc-{$id}/", 'slug' => "muc-{$id}", 'title' => ['rendered' => "Mục {$id}"],
                'parent' => $items[$id]['parent'] ?? 0, 'content' => ['rendered' => $items[$id]['html'] ?? "<p>Lời riêng {$id}</p>", 'protected' => false], 'excerpt' => ['rendered' => $items[$id]['excerpt'] ?? ''], 'featured_media' => isset($items[$id]['cover']) ? 1000 + $id : 0,
            ], array_values(array_filter($ids, static fn (int $id): bool => isset($items[$id]))));

        return Http::response((string) json_encode($body), 200, ['Content-Type' => 'application/json']);
    }]);

    return $seen;
}

/**
 * @param  list<array<string, mixed>>  $items
 * @param  array<string, mixed>  $more
 * @return array<string, mixed>
 */
function mcpDrfAsk(array $items, array $more = []): array
{
    $items = array_map(static fn (array $item): array => $item + ['locale' => 'vi'], $items);

    return [...['source_host' => 'cu.example', 'trial' => false, 'items' => $items], ...(isset($items[0]['old_url']) ? [] : ['type' => 'page']), ...$more];
}

/** @return array<string, int> */
function mcpDrfRows(): array
{
    $admin = DB::connection('pgsql_admin');

    return array_combine($tables = ['entries', 'entry_translations', 'import_items', 'import_runs', 'audit_logs'], array_map(static fn (string $table): int => $admin->table($table)->count(), $tables));
}

/** @return list<string> the outcome of each row, with its code */
function mcpDrfSaid(array $answer): array
{
    return array_map(static fn (array $row): string => rtrim($row['outcome'].' '.$row['code']), $answer['items']);
}

it('makes a page and its child in one call, the child named first, both drafts', function (): void {
    $seen = mcpDrfFake([7 => ['parent' => 8], 8 => []]);
    $answer = mcpAnswer(mcpTool($this->token, 'import_drafts', mcpDrfAsk([['old_id' => 7], ['old_id' => 8]])));
    $entries = DB::connection('pgsql_admin')->table('entries')->where('site_id', 1)->whereIn('ulid', array_column($answer['items'], 'entry'))->get()->keyBy('ulid');
    [$child, $parent] = [$entries[$answer['items'][0]['entry']], $entries[$answer['items'][1]['entry']]];

    expect(array_diff_key($answer, ['items' => 0, 'run' => 0]))->toBe(['trial' => false, 'created' => 2, 'skipped' => 0, 'failed' => 0, 'not_reached' => 0, 'ended' => null, 'rows_cut' => []])
        ->and($answer['run'])->toBeString()->and([$child->parent_id, $child->status, $parent->status])->toBe([$parent->id, 'draft', 'draft'])
        ->and(DB::connection('pgsql_admin')->table('routes')->whereIn('entry_id', [$child->id, $parent->id])->count())->toBe(0)
        ->and(array_column($seen->getArrayCopy(), 'inside'))->not->toContain(true)
        ->and((bool) Cache::lock(OldWebsites::LOCK, 5)->get())->toBeTrue();
});

it('makes two languages of an item one draft', function (): void {
    mcpDrfFake([7 => [], 8 => []]);
    $answer = mcpAnswer(mcpTool($this->token, 'import_drafts', mcpDrfAsk([['old_id' => 8, 'locale' => 'en', 'translation_of' => 7, 'seo_title' => 'Google'], ['old_id' => 7]])));
    $entry = DB::connection('pgsql_admin')->table('entries')->where('ulid', $answer['items'][1]['entry'])->value('id');

    expect($answer['created'])->toBe(2)->and($answer['items'][0]['entry'])->toBe($answer['items'][1]['entry'])
        ->and(DB::connection('pgsql_admin')->table('entry_translations')->where('entry_id', $entry)->orderBy('locale')->pluck('seo_title', 'locale')->all())->toBe(['en' => 'Google', 'vi' => null]);
});

it('answers a trial as the import does, and leaves nothing of it', function (): void {
    mcpDrfFake([7 => ['parent' => 8], 8 => [], 9 => ['html' => '<p>[vc_row]x[/vc_row]</p>'], 10 => ['parent' => 99]]);
    $items = [['old_id' => 7], ['old_id' => 8], ['old_id' => 9], ['old_id' => 10], ['old_id' => 11], ['old_id' => 8, 'locale' => 'ja']];
    $before = mcpDrfRows();
    $trial = mcpAnswer(mcpTool($this->token, 'import_drafts', mcpDrfAsk($items, ['trial' => true])));
    expect(mcpDrfRows())->toBe($before)->and([$trial['trial'], $trial['run'], $trial['items'][0]['entry']])->toBe([true, null, null])
        ->and((int) RateLimiter::attempts('mcp-drafts-website:1'))->toBe(0);

    $real = mcpAnswer(mcpTool($this->token, 'import_drafts', mcpDrfAsk($items)));
    expect(mcpDrfSaid($trial))->toBe(['created', 'created', 'failed leftover_codes', 'failed parent_missing', 'failed old_item_gone', 'failed language_off'])
        ->and(mcpDrfSaid($real))->toBe(mcpDrfSaid($trial))->and(array_column($real['items'], 'problem'))->toBe(array_column($trial['items'], 'problem'));
});

it('keeps the old text\'s own hash for a copied and a sent text, and does the same call again without writing', function (): void {
    mcpDrfFake([7 => [], 8 => []]);
    $ask = mcpDrfAsk([['old_id' => 7], ['old_id' => 8, 'title' => 'Tên mới', 'html' => '<p>Lời đã viết lại</p>']]);
    mcpAnswer(mcpTool($this->token, 'import_drafts', $ask));
    $compared = mcpAnswer(mcpTool($this->token, 'compare_texts', ['source_host' => 'cu.example', 'type' => 'page', 'items' => [['old_id' => 7, 'locale' => 'vi'], ['old_id' => 8, 'locale' => 'vi']]]));
    expect(array_column($compared['items'], 'source_changed'))->toBe([false, false])->and(array_column($compared['items'], 'same'))->toBe([true, false]);

    $before = array_slice(mcpDrfRows(), 0, 3);
    $again = mcpAnswer(mcpTool($this->token, 'import_drafts', $ask));
    expect(mcpDrfSaid($again))->toBe(['skipped already_here', 'skipped already_here'])->and(array_slice(mcpDrfRows(), 0, 3))->toBe($before);
});

it('waits for the pictures of an item and its cover, then names them in the draft', function (): void {
    mcpDrfFake([7 => ['html' => '<p>Lời</p><img src="/f/a-300x200.png?khoa=bimat" alt="Bếp">', 'cover' => 'https://cu.example/f/bia.png'], 8 => []]);
    $ask = mcpDrfAsk([['old_id' => 7], ['old_id' => 8]]);
    $first = mcpAnswer(mcpTool($this->token, 'import_drafts', $ask));
    expect(mcpDrfSaid($first))->toBe(['failed pictures_missing', 'created'])->and($first['items'][0]['old'])->toBe(['pictures' => ['https://cu.example/f/bia.png', '/f/a-300x200.png']]);

    mcpAnswer(mcpTool($this->token, 'import_images', ['source_host' => 'cu.example', 'type' => 'page', 'old_ids' => [7]]));
    $second = mcpAnswer(mcpTool($this->token, 'import_drafts', $ask));
    $entry = DB::connection('pgsql_admin')->table('entries')->where('ulid', $second['items'][0]['entry'])->first();
    $body = (string) DB::connection('pgsql_admin')->table('entry_translations')->where('entry_id', $entry->id)->value('body');
    expect(mcpDrfSaid($second))->toBe(['created', 'skipped already_here'])->and($entry->cover_media_id)->not->toBeNull()
        ->and($body)->toContain('data-media-id')->toContain('Bếp')->not->toContain('cu.example');
});

it('leaves out, when told to, only the pictures that cannot come in, and says how many', function (): void {
    mcpDrfFake([7 => ['html' => '<p>Lời</p><img src="/f/mat.png"><img src="data:image/png;base64,AA"><img src="/f/a.png">', 'cover' => 'https://cu.example/f/mat-bia.png'], 8 => ['html' => '<p>Lời</p><img src="/f/b.png">']]);
    $made = fn (int $id, bool $trial = true): array => mcpAnswer(mcpTool($this->token, 'import_drafts', mcpDrfAsk([['old_id' => $id]], ['leave_out_pictures' => true, 'trial' => $trial])))['items'][0];
    expect($made(7))->toMatchArray(['code' => 'pictures_missing', 'old' => ['pictures' => ['https://cu.example/f/mat-bia.png', '/f/mat.png', '/f/a.png']]]);

    mcpAnswer(mcpTool($this->token, 'import_images', ['source_host' => 'cu.example', 'type' => 'page', 'old_ids' => [7, 8]]));
    $seven = $made(7, false);
    expect($seven)->toMatchArray(['outcome' => 'created', 'pictures_left_out' => 3])
        ->and(substr_count((string) DB::connection('pgsql_admin')->table('entry_translations')->where('entry_id', DB::connection('pgsql_admin')->table('entries')->where('ulid', $seven['entry'])->value('id'))->value('body'), 'data-media-id'))->toBe(1)
        ->and($made(8))->toMatchArray(['outcome' => 'created'])->not->toHaveKey('pictures_left_out');

    // in the Trash it does not come in; deleted for good it would be fetched again
    $file = DB::connection('pgsql_admin')->table('media')->where('site_id', 1)->where('id', DB::connection('pgsql_admin')->table('import_items')->where('source_url', 'https://cu.example/f/b.png')->value('media_id'));
    expect($file->clone()->update(['deleted_at' => now()]))->toBe(1)->and($made(8))->toMatchArray(['outcome' => 'created', 'pictures_left_out' => 1]);
    $file->clone()->delete();
    expect($made(8))->toMatchArray(['code' => 'pictures_missing', 'old' => ['pictures' => ['/f/b.png']]]);
});

it('takes no picture and no category of another website', function (): void {
    mcpDrfFake([7 => ['html' => '<img src="/f/a.png">'], 8 => []]);
    mcpAnswer(mcpTool(mcpToken($this->user, mcpRegistered(), MCP_SITE_B), 'import_images', ['source_host' => 'cu.example', 'type' => 'page', 'old_ids' => [7]], MCP_SITE_B));
    $category = static fn (int $site): string => app(Tenancy::class)->enter($site, static function () use ($site): string {
        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        $category->translations()->create(['locale' => 'vi', 'name' => 'Tin', 'slug' => 'tin-'.$site]);

        return (string) $category->ulid;
    });

    expect(mcpDrfSaid(mcpAnswer(mcpTool($this->token, 'import_drafts', mcpDrfAsk([['old_id' => 7]])))))->toBe(['failed pictures_missing'])
        ->and(mcpDrfSaid(mcpAnswer(mcpTool($this->token, 'import_drafts', mcpDrfAsk([['old_id' => 8, 'category' => $category(2)]], ['type' => 'post'])))))->toBe(['failed category_invalid'])
        ->and(mcpDrfSaid(mcpAnswer(mcpTool($this->token, 'import_drafts', mcpDrfAsk([['old_id' => 8, 'category' => $category(1)]], ['type' => 'post'])))))->toBe(['created']);
});

it('answers for a picture of another website\'s library as for one that is nowhere', function (): void {
    mcpDrfFake([7 => ['html' => '<img src="/f/a.png">'], 8 => []]);
    $tokenB = mcpToken($this->user, mcpRegistered(), MCP_SITE_B);
    mcpAnswer(mcpTool($tokenB, 'import_images', ['source_host' => 'cu.example', 'type' => 'page', 'old_ids' => [7]], MCP_SITE_B));
    $theirs = app(MediaUrlResolver::class)->fileUrl((string) DB::connection('pgsql_admin')->table('media')->where('site_id', 2)->value('storage_key'));
    $nowhere = substr_replace($theirs, 'khong-', (int) strrpos($theirs, '/') + 1, 0);
    $ask = static fn (string $address, bool $leaveOut): array => mcpDrfAsk([['old_id' => 8, 'html' => '<p>Lời</p><img src="'.$address.'">']], ['trial' => true, 'leave_out_pictures' => $leaveOut]);
    [$one, $other] = array_map(fn (string $address): array => mcpAnswer(mcpTool($this->token, 'import_drafts', $ask($address, false)))['items'][0], [$theirs, $nowhere]);

    expect($nowhere)->not->toBe($theirs)->and(app(MediaUrlResolver::class)->keyFromUrl($nowhere))->not->toBeNull()->and([$one['code'], $one['old']])->toBe(['pictures_missing', ['pictures' => [$theirs]]])
        ->and(array_diff_key($one, ['old' => 0]))->toBe(array_diff_key($other, ['old' => 0]));
    foreach ([$theirs, $nowhere] as $address) {
        // import_images never tried it, so it is not left out either
        expect(mcpAnswer(mcpTool($this->token, 'import_drafts', $ask($address, true)))['items'][0])->toMatchArray(['code' => 'pictures_missing', 'old' => ['pictures' => [$address]]]);
    }
    $own = mcpAnswer(mcpTool($tokenB, 'import_drafts', $ask($theirs, true), MCP_SITE_B))['items'][0];
    expect($own['outcome'])->toBe('created')->and($own)->not->toHaveKey('pictures_left_out');
});

it('writes nothing for an old page without a text until its text is sent, and compare_texts has nothing to compare', function (): void {
    mcpDrfFake([7 => ['html' => '<p>&nbsp;</p>'], 8 => ['excerpt' => str_repeat('nghiêng ', 55).'[&hellip;]']]);
    $before = mcpDrfRows();
    expect(mcpDrfSaid(mcpAnswer(mcpTool($this->token, 'import_drafts', mcpDrfAsk([['old_id' => 7]])))))->toBe(['failed no_old_text'])->and(mcpDrfRows())->toBe($before);

    $answer = mcpAnswer(mcpTool($this->token, 'import_drafts', mcpDrfAsk([['old_id' => 7, 'html' => '<p>Lời đã gõ</p>'], ['old_id' => 8]])));
    $compared = mcpAnswer(mcpTool($this->token, 'compare_texts', ['source_host' => 'cu.example', 'type' => 'page', 'items' => [['old_id' => 7, 'locale' => 'vi']]]));
    expect(mcpDrfSaid($answer))->toBe(['created', 'created'])->and($answer['items'][0])->not->toHaveKey('excerpt_shortened')->and($answer['items'][1]['excerpt_shortened'])->toBeTrue()
        ->and($compared['items'])->toBe([['old_id' => 7, 'locale' => 'vi', 'entry' => $answer['items'][0]['entry'], 'code' => 'no_old_text']]);
});

it('begins no item once its time is over, and says how to go on', function (bool $trial): void {
    $began = null;
    $written = 0;
    mcpDrfFake([7 => [], 8 => [], 9 => []], static function () use (&$began, &$written): void {
        $written = 0;
        Carbon::setTestNow($began = Carbon::now()->addSecond()->startOfSecond());
    });
    // the second item is begun in the last second of the time, the third would be begun when it is over
    DB::listen(static function (QueryExecuted $query) use (&$began, &$written): void {
        if (str_starts_with($query->sql, 'insert into "entries"')) {
            Carbon::setTestNow($began->copy()->addSeconds(++$written === 1 ? 14 : 15));
        }
    });
    $before = mcpDrfRows();
    $ask = static fn (array $ids): array => mcpDrfAsk(array_map(static fn (int $id): array => ['old_id' => $id], $ids), ['trial' => $trial]);
    set_time_limit(90);
    \App\Modules\Mcp\Server\Tools\mcpWorkerTimes()->exchangeArray([]);
    try {
        $answer = mcpAnswer(mcpTool($this->token, 'import_drafts', $ask([7, 8, 9])));
    } finally {
        set_time_limit(0);
    }
    expect(mcpDrfSaid($answer))->toBe(['created', 'created', 'not_reached not_reached'])->and([$answer['created'], $answer['not_reached'], $answer['ended']])->toBe([2, 1, 'not_reached'])
        ->and(\App\Modules\Mcp\Server\Tools\mcpWorkerTimes()->getArrayCopy())->toBe([90]);

    if ($trial) {
        expect($answer['items'][2]['next'])->toContain('send only the items not reached')->and(mcpDrfSaid(mcpAnswer(mcpTool($this->token, 'import_drafts', $ask([9])))))->toBe(['created'])
            ->and(mcpDrfRows())->toBe($before);
    } else {
        expect($answer['items'][2]['next'])->toBe('send the same call again.')->and((int) RateLimiter::attempts('mcp-drafts-website:1'))->toBe(2)
            ->and(mcpDrfSaid(mcpAnswer(mcpTool($this->token, 'import_drafts', $ask([7, 8, 9])))))->toBe(['skipped already_here', 'skipped already_here', 'created']);
    }
})->with(['a trial' => true, 'the import' => false]);

it('tells a call that ran out of time before its first item to come with fewer', function (bool $trial): void {
    Carbon::setTestNow(Carbon::now()->startOfSecond());
    mcpDrfFake([7 => [], 8 => []]);
    // the texts take all of the time
    \App\Modules\Import\Support\mcpAtParsing(static fn () => Carbon::setTestNow(Carbon::now()->addSeconds(15)));
    $before = array_slice(mcpDrfRows(), 0, 3);
    $answer = mcpAnswer(mcpTool($this->token, 'import_drafts', mcpDrfAsk([['old_id' => 7], ['old_id' => 8]], ['trial' => $trial])));

    expect(mcpDrfSaid($answer))->toBe(['not_reached not_reached', 'not_reached not_reached'])->and([$answer['created'], $answer['ended']])->toBe([0, 'not_reached'])
        ->and($answer['items'][0]['next'])->toContain('fewer')->toContain('do not send the same')
        ->and(array_slice(mcpDrfRows(), 0, 3))->toBe($before)->and((int) RateLimiter::attempts('mcp-drafts-website:1'))->toBe(0);
})->with(['a trial' => true, 'the import' => false]);

it('tells a call that met a category being moved to come again later, not that its time was up', function (bool $trial): void {
    // the import waits 300 ms here, not its own three seconds
    Event::listen(TransactionBeginning::class, static function (TransactionBeginning $e): void {
        if ($e->connectionName === 'pgsql') {
            $e->connection->statement("set local lock_timeout = '300ms'");
        }
    });
    $category = app(Tenancy::class)->enter(1, static function (): string {
        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        $category->translations()->create(['locale' => 'vi', 'name' => 'Tin', 'slug' => 'tin']);

        return (string) $category->ulid;
    });
    $ask = mcpDrfAsk(array_map(static fn (string $path): array => [
        'old_url' => 'https://cu.example/'.$path, 'kind' => 'post', 'title' => 'Tin '.$path, 'html' => '<p>Lời</p>', 'category' => $category,
    ], ['mot', 'hai', 'ba']), ['trial' => $trial]);
    $move = DB::connection('pgsql_admin');
    $move->beginTransaction();
    try {
        $move->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['document_sections:1']);   // as the move holds it
        $answer = mcpAnswer(mcpTool($this->token, 'import_drafts', $ask));
    } finally {
        $move->rollBack();
    }

    $row = static fn (int $position, string $outcome, string $sentence): array => [
        'position' => $position, 'locale' => 'vi', 'outcome' => $outcome, 'code' => 'fault', 'problem' => __($sentence, [], 'vi'),
        'next' => 'send the same call again later; after three times, stop and tell the person.', 'entry' => null,
        'old' => ['url' => $ask['items'][$position - 1]['old_url']],
    ];
    expect($answer['items'])->toBe([$row(1, 'failed', $trial ? 'import.trial_conflict' : 'entries.conflict_again'), $row(2, 'not_reached', 'import.not_reached'), $row(3, 'not_reached', 'import.not_reached')])
        ->and(array_diff_key($answer, ['items' => 0, 'run' => 0]))->toBe(['trial' => $trial, 'created' => 0, 'skipped' => 0, 'failed' => 1, 'not_reached' => 2, 'ended' => null, 'rows_cut' => []])
        ->and((int) RateLimiter::attempts('mcp-drafts-website:1'))->toBe($trial ? 0 : 1)   // those not reached are given back
        ->and(mcpDrfSaid(mcpAnswer(mcpTool($this->token, 'import_drafts', $ask))))->toBe(['created', 'created', 'created']);
})->with(['a trial' => true, 'the import' => false]);

it('parses the texts with nothing of ours open', function (): void {
    mcpDrfFake([7 => ['html' => '<p>Lời</p><img src="/f/a.png">'], 8 => []]);
    mcpAnswer(mcpTool($this->token, 'import_images', ['source_host' => 'cu.example', 'type' => 'page', 'old_ids' => [7]]));
    $open = [];
    \App\Modules\Import\Support\mcpAtParsing(static function () use (&$open): void {
        $open[] = DB::transactionLevel() > 0 || app(CurrentSite::class)->hasId();
    });
    expect(mcpAnswer(mcpTool($this->token, 'import_drafts', mcpDrfAsk([['old_id' => 7], ['old_id' => 8]], ['leave_out_pictures' => true])))['created'])->toBe(2)
        // each as it was read, each for the hash it is known by, each for its pictures, and the one with a picture once more to change it
        ->and($open)->toBe(array_fill(0, 7, false));
});

it('makes typed items without asking the old website, though another call reads one', function (): void {
    $seen = mcpDrfFake([]);
    $lock = Cache::lock(OldWebsites::LOCK, 60);
    expect((bool) $lock->get())->toBeTrue();
    $typed = ['old_url' => 'https://cu.example/ve', 'kind' => 'page', 'title' => 'Về', 'html' => '<p>Lời</p>'];
    $answer = mcpAnswer(mcpTool($this->token, 'import_drafts', mcpDrfAsk([['old_url' => 'https://cu.example/ve/con', 'kind' => 'page', 'title' => 'Con', 'html' => '', 'parent_url' => 'https://cu.example/ve/'], $typed])));
    $again = mcpAnswer(mcpTool($this->token, 'import_drafts', mcpDrfAsk([$typed])));
    $lock->release();

    expect(mcpDrfSaid($answer))->toBe(['created', 'created'])->and(mcpDrfSaid($again))->toBe(['skipped already_here'])->and($seen)->toHaveCount(0)
        ->and(DB::connection('pgsql_admin')->table('import_runs')->where('ulid', $answer['run'])->value('source_kind'))->toBe('manual');
});

it('refuses wrong fields by name before it reads', function (array $change, string $named): void {
    $seen = mcpDrfFake([7 => []]);
    $ask = array_filter([...mcpDrfAsk([['old_id' => 7]]), ...$change], static fn (mixed $value): bool => $value !== 'none');

    expect(mcpToolRefused(mcpTool($this->token, 'import_drafts', $ask), 'fields_invalid'))->toContain($named)->and($seen)->toHaveCount(0);
})->with([
    'no trial' => [['trial' => 'none'], 'trial'],
    'a trial as text' => [['trial' => '1'], 'trial'],
    'no type' => [['type' => 'none'], 'type'],
    'a type with typed items' => [['items' => [['old_url' => 'https://cu.example/a', 'kind' => 'page', 'locale' => 'vi', 'title' => 'A', 'html' => 'x']]], 'type'],
    'typed on another host' => [['type' => 'none', 'items' => [['old_url' => 'https://khac.example/a', 'kind' => 'page', 'locale' => 'vi', 'title' => 'A', 'html' => 'x']]], 'items'],
    'no items' => [['items' => []], 'items'],
    'a field of an item it does not have' => [['items' => [['old_id' => 7, 'locale' => 'vi', 'status' => 'published']]], 'items'],
]);

it('looks for no old website for a person who may not write, or a website that takes nothing', function (): void {
    $seen = mcpDrfFake([7 => []]);
    $status = static fn (string $status): int => DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => $status]);
    // a suspended or archived one is refused before any tool runs: ToolsTest
    foreach (['provisioning', 'paused'] as $closed) {
        $status($closed);
        mcpToolRefused(mcpTool($this->token, 'import_drafts', mcpDrfAsk([['old_id' => 7]])), 'website_closed');
    }
    $status('active');
    $group = app(PlatformAccess::class)->onPlatform(fn (): Role => Role::findByName('support', PermissionRegistry::GUARD));
    $group->givePermissionTo('platform.sites.manage');
    try {
        mcpToolRefused(mcpTool(mcpToken(mcpStaff('support'), mcpRegistered()), 'import_drafts', mcpDrfAsk([['old_id' => 7]])), 'forbidden');
    } finally {
        $group->revokePermissionTo('platform.sites.manage');
    }
    expect($seen)->toHaveCount(0);
});

it('writes nothing for a website that was paused while its old one was read', function (): void {
    mcpDrfFake([7 => []], fn () => DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'suspended']));
    $before = mcpDrfRows();
    mcpToolRefused(mcpTool($this->token, 'import_drafts', mcpDrfAsk([['old_id' => 7]])), 'website_closed');

    expect(mcpDrfRows())->toBe($before);
});

it('takes nothing off a new day when drafts counted in the one before were not tried', function (): void {
    $key = 'mcp-drafts-website:1';
    mcpDrfFake([7 => [], 8 => ['parent' => 99]]);
    $over = WindowOver::atQuery($key, 86_400);
    mcpTool($this->token, 'import_drafts', mcpDrfAsk([['old_id' => 7], ['old_id' => 8]]));

    expect($over())->toBeTrue()->and((int) RateLimiter::attempts($key))->toBe(1);
});

it('limits the drafts a website tries in a day, looks again before it writes, and gives back what was not tried', function (): void {
    $key = 'mcp-drafts-website:1';
    $filled = false;
    $seen = mcpDrfFake([7 => [], 8 => ['parent' => 99], 9 => []], function () use (&$filled, $key): void {
        // another call that writes while this one reads
        $filled ? RateLimiter::increment($key, 86_400, CallLimits::DRAFTS_A_DAY) : null;
    });
    mcpAnswer(mcpTool($this->token, 'import_drafts', mcpDrfAsk([['old_id' => 7], ['old_id' => 8]])));
    // the one without its parent was never tried
    expect((int) RateLimiter::attempts($key))->toBe(1);
    mcpAnswer(mcpTool($this->token, 'import_drafts', mcpDrfAsk([['old_id' => 7]])));
    expect((int) RateLimiter::attempts($key))->toBe(1);

    $filled = true;
    $before = mcpDrfRows();
    mcpToolRefused(mcpTool($this->token, 'import_drafts', mcpDrfAsk([['old_id' => 9]])), 'busy');
    expect(mcpDrfRows())->toBe($before)->and((int) RateLimiter::attempts($key))->toBe(CallLimits::DRAFTS_A_DAY + 1);

    $asked = count($seen);
    mcpToolRefused(mcpTool($this->token, 'import_drafts', mcpDrfAsk([['old_id' => 9]])), 'busy');
    expect(count($seen))->toBe($asked);
    $filled = false;
    expect(mcpAnswer(mcpTool($this->token, 'import_drafts', mcpDrfAsk([['old_id' => 9]], ['trial' => true])))['created'])->toBe(1);
});

it('logs counts only, and names the connection in the audit', function (): void {
    mcpDrfFake([7 => ['html' => '<p>Lời riêng</p><img src="/f/bimat.png">'], 8 => []]);
    $lines = new ArrayObject;
    Event::listen(MessageLogged::class, static fn (MessageLogged $line) => $lines->append([$line->message, $line->context]));
    mcpAnswer(mcpTool($this->token, 'import_drafts', mcpDrfAsk([['old_id' => 7], ['old_id' => 8]])));
    $line = array_values(array_filter($lines->getArrayCopy(), static fn (array $one): bool => $one[0] === 'mcp.tool'))[0][1];
    $audit = DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'import.run.finished')->orderByDesc('id')->value('meta');

    expect($line)->toMatchArray(['tool' => 'import_drafts', 'outcome' => 'ok', 'counts' => ['created' => 1, 'skipped' => 0, 'failed' => 1, 'not_reached' => 0]])
        ->and(json_encode($line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).$audit)->not->toContain('bimat')->not->toContain('riêng')->not->toContain('muc-')
        ->and(json_decode((string) $audit, true)['connection'])->toBe(mcpGrant($this->mcp)?->ulid);
});

it('costs a fixed number of statements a call and an item', function (): void {
    mcpDrfFake(array_fill_keys(range(1, 30), []) + array_map(static fn (int $id): array => ['html' => "<img src=\"/f/{$id}.png\"><img src=\"/f/{$id}-b.png\">"], array_combine($ids = range(31, 42), $ids)));
    $cost = function (array $ids, string $become = 'created'): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        expect(mcpAnswer(mcpTool($this->token, 'import_drafts', mcpDrfAsk(array_map(static fn (int $id): array => ['old_id' => $id], $ids), ['leave_out_pictures' => true])))[$become])->toBe(count($ids));
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $cost([30]);
    [$one, $two, $ten] = [$cost([1]), $cost([2, 3]), $cost(range(4, 13))];

    expect($ten - $one)->toBe(9 * ($two - $one))
        // what became of the pictures is looked up at once, whatever their number
        ->and($cost(range(32, 41), 'failed'))->toBe($cost([31], 'failed'));
});
