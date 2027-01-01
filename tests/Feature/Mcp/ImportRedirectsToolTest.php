<?php

declare(strict_types=1);

use App\Modules\Import\Support\ImportedItems;
use App\Modules\Mcp\Support\CallLimits;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\Fixtures\WindowOver;

require_once __DIR__.'/helpers.php';

/*
 * import_redirects: addresses of an old website led to the pages of the connection's website, looked up among what was
 * imported or typed, tried out and added; who may, where they may lead, and what is told, counted and written down.
 */

beforeEach(function (): void {
    mcpWebsites();
    mcpOn();
    Http::preventStrayRequests();
    $this->user = mcpStaff();
    $this->mcp = mcpRegistered();
    $this->token = mcpToken($this->user, $this->mcp, change: ['scope' => 'mcp:redirects']);
});

afterEach(function (): void {
    mcpOff();
});

/** @param  array<string, mixed>  $more */
function mcpRdtCall(string $token, array $more = [], bool $trial = false): array
{
    return mcpAnswer(mcpTool($token, 'import_redirects', $more + ['source_host' => 'cu.example', 'trial' => $trial] + (isset($more['rows']) ? [] : ['from_imported' => true])));
}

/** A page live at $path that was imported from $old. */
function mcpRdtMoved(string $old, string $path, string $status = 'published', string $locale = 'vi', int $site = 1): void
{
    mcpImported($site, $old, ['locale' => $locale, 'entry_id' => mcpPage($site, $path, $status, $locale)]);
}

/** @return list<string> the redirects of a website: language, old address, new address, kind */
function mcpRdtHeld(int $site = 1): array
{
    return DB::connection('pgsql_admin')->table('redirects')->where('site_id', $site)->whereNull('deleted_at')->orderBy('id')->get()
        ->map(static fn (object $row): string => "{$row->locale} {$row->from_path} {$row->to_path} {$row->status_code}")->all();
}

/** @return array<string, int> */
function mcpRdtCounted(): array
{
    return array_combine($tables = ['redirects', 'import_items', 'import_runs', 'audit_logs'], array_map(static fn (string $table): int => DB::connection('pgsql_admin')->table($table)->count(), $tables));
}

/** @return list<string> the outcome of each row, with its code */
function mcpRdtSaid(array $answer): array
{
    return array_map(static fn (array $row): string => rtrim($row['outcome'].' '.$row['code']), $answer['items']);
}

it('leads the old addresses of what moved to where it is live, and leaves the rest', function (): void {
    DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true, 'created_at' => now(), 'updated_at' => now()]);
    mcpRdtMoved('https://cu.example/gioi-thieu-cu/', '/gioi-thieu');
    mcpRdtMoved('https://cu.example/lien-he', '/lien-he');
    mcpRdtMoved('https://cu.example/ban-nhap-cu', '/ban-nhap', 'draft');
    mcpRdtMoved('https://cu.example/about-us', '/about', locale: 'en');
    mcpRdtMoved('https://www.cu.example/en/team-old', '/team', locale: 'en');
    mcpRdtMoved('https://khac.example/cua-trang-khac', '/cua-trang-khac-moi');
    mcpRdtMoved('https://cu.example/da-co-cu', '/da-co');
    DB::connection('pgsql_admin')->table('redirects')->insert(['site_id' => 1, 'locale' => 'vi', 'from_path' => '/da-co-cu', 'to_path' => '/lien-he', 'status_code' => 302, 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
    $before = mcpRdtCounted();
    $trial = mcpRdtCall($this->token, trial: true);
    expect(mcpRdtCounted())->toBe($before)->and([$trial['trial'], $trial['run'], $trial['created']])->toBe([true, null, 3])
        ->and((int) RateLimiter::attempts('mcp-redirects-website:1'))->toBe(0);

    $answer = mcpRdtCall($this->token);
    expect($answer['items'])->toBe($trial['items'])->and($answer['next_cursor'])->toBeNull()->and($answer['run'])->toBeString()
        ->and($answer['items'][0])->toBe(['position' => 1, 'outcome' => 'created', 'code' => null, 'problem' => null, 'next' => null, 'old' => ['from' => '/gioi-thieu-cu/', 'to' => '/gioi-thieu']])
        ->and(array_slice(mcpRdtHeld(), 1))->toBe(['vi /gioi-thieu-cu /gioi-thieu 301', 'en /team-old /team 301', 'vi /about-us /en/about 301']);

    $this->get('http://a.test/gioi-thieu-cu/')->assertStatus(301)->assertRedirect('http://a.test/gioi-thieu');
    $this->get('http://a.test/about-us')->assertStatus(301)->assertRedirect('http://a.test/en/about');
    $this->get('http://a.test/en/team-old')->assertStatus(301)->assertRedirect('http://a.test/en/team');

    // nothing is left to do then: zeros, not an error
    expect(mcpRdtCall($this->token))->toMatchArray(['run' => null, 'created' => 0, 'skipped' => 0, 'failed' => 0, 'items' => [], 'more_items' => 0, 'next_cursor' => null]);
});

it('leads one old address of two languages to the page of the language it is opened in', function (): void {
    DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true, 'created_at' => now(), 'updated_at' => now()]);
    mcpRdtMoved('https://cu.example/hai-thu-tieng', '/both', locale: 'en');
    mcpRdtMoved('https://cu.example/hai-thu-tieng', '/ca-hai');

    expect(mcpRdtSaid(mcpRdtCall($this->token)))->toBe(['created', 'skipped source_changed'])->and(mcpRdtHeld())->toBe(['vi /hai-thu-tieng /ca-hai 301']);
});

it('refuses an old address under the code of another language than its page has, wherever that would lead', function (): void {
    DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true, 'created_at' => now(), 'updated_at' => now()]);
    mcpRdtMoved('https://cu.example/en/ve-cu', '/ve');
    // the same path is live in English too, but it is another page
    mcpPage(1, '/ve', locale: 'en');

    expect(mcpRdtSaid(mcpRdtCall($this->token)))->toBe(['failed fields_invalid'])->and(mcpRdtHeld())->toBe([]);
});

it('goes through all pages to the end, past those that are refused each time', function (): void {
    $most = ImportedItems::MOVED;
    // known apart by its query only: refused each time
    mcpRdtMoved('https://cu.example/index.php?p=1', '/mot');
    $admin = DB::connection('pgsql_admin');
    $page = mcpPage(1, '/yen');
    foreach (array_chunk(range(2, $most), 200) as $some) {
        $admin->table('import_items')->insert(array_map(static fn (int $n): array => [
            'ulid' => (string) Str::ulid(), 'site_id' => 1, 'item_kind' => 'page', 'locale' => 'vi', 'entry_id' => $page, 'status' => 'created',
            'source_key' => DB::raw("decode('".hash('sha256', (string) $n)."', 'hex')"), 'source_url' => 'https://khac.example/'.$n,
        ], $some));
    }
    mcpRdtMoved('https://cu.example/hai-cu', '/hai');
    mcpImported(1, 'https://cu.example/anh.jpg', ['item_kind' => 'media', 'locale' => '']);

    foreach ([true, false] as $trial) {
        $first = mcpRdtCall($this->token, trial: $trial);
        $second = mcpRdtCall($this->token, ['cursor' => $first['next_cursor']], $trial);
        expect(mcpRdtSaid($first))->toBe(['failed fields_invalid'])->and($first['items'][0]['problem'])->toContain('?')
            ->and(mcpRdtSaid($second))->toBe(['created'])->and($second['next_cursor'])->toBeNull();
    }
    expect(mcpRdtHeld())->toBe(['vi /hai-cu /hai 301']);
});

it('refuses a cursor of another tool or website', function (): void {
    foreach (range(1, 51) as $n) {
        mcpImported(1, 'https://cu.example/p-'.$n);
    }
    $listed = mcpAnswer(mcpTool(mcpToken($this->user, mcpRegistered()), 'list_imported'))['cursor'];
    foreach ([$listed, 'abc'] as $cursor) {
        expect(mcpToolRefused(mcpTool($this->token, 'import_redirects', ['source_host' => 'cu.example', 'trial' => true, 'from_imported' => true, 'cursor' => $cursor]), 'fields_invalid'))->toContain('cursor');
    }
});

it('keeps a typed redirect in the language its old address is opened in', function (): void {
    DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true, 'created_at' => now(), 'updated_at' => now()]);
    mcpPage(1, '/about', locale: 'en');
    // live in both languages, but another page
    mcpPage(1, '/ve');
    mcpPage(1, '/ve', locale: 'en');
    $answer = mcpRdtCall($this->token, ['rows' => [
        ['from' => '/about-us', 'to' => '/en/about'], ['from' => 'https://cu.example/en/team-old', 'to' => '/en/about'], ['from' => 'https://a.test/en/old', 'to' => 'https://a.test/en/ve'],
        ['from' => '/en/ve-cu', 'to' => '/ve'], ['from' => '/en/tam', 'to' => '/ve', 'code' => 302], ['from' => '/vi/en/xa', 'to' => '/en/about'],
    ]]);

    expect(mcpRdtSaid($answer))->toBe(['created', 'created', 'created', 'failed fields_invalid', 'failed fields_invalid', 'created'])
        ->and(array_unique(array_column(array_slice($answer['items'], 3, 2), 'problem')))->toBe([__('import.address_prefixed', [], 'vi')])
        ->and(mcpRdtHeld())->toBe(['vi /about-us /en/about 301', 'en /team-old /about 301', 'en /old /ve 301', 'en /xa /about 301']);
    $this->get('http://a.test/en/xa')->assertStatus(301)->assertRedirect('http://a.test/en/about');
    $this->get('http://a.test/about-us')->assertStatus(301)->assertRedirect('http://a.test/en/about');
    $this->get('http://a.test/en/team-old')->assertStatus(301)->assertRedirect('http://a.test/en/about');
});

it('says of typed rows what each came to, adds the good ones, and skips them the next time', function (): void {
    mcpPage(1, '/moi');
    mcpPage(1, '/song');
    mcpPage(1, '/nhap', 'draft');
    $rows = [
        ['from' => 'https://cu.example/cu', 'to' => '/moi'], ['from' => '/tam', 'to' => '/nhap', 'code' => 302],
        ['from' => '/ra-ngoai', 'to' => 'https://evil.example/x'], ['from' => '/a?p=12', 'to' => '/moi'],
        ['from' => '/cu/', 'to' => '/moi'], ['from' => '/chua-dang', 'to' => '/nhap'], ['from' => '/song', 'to' => '/moi'],
        ['from' => 'https://khac.example/cu', 'to' => '/moi'],
    ];
    $said = ['created', 'created', 'failed fields_invalid', 'failed fields_invalid', 'skipped already_here', 'failed fields_invalid', 'skipped already_here', 'failed fields_invalid'];
    $trial = mcpRdtCall($this->token, ['rows' => $rows], trial: true);
    expect(mcpRdtSaid($trial))->toBe($said)->and(mcpRdtHeld())->toBe([]);

    $answer = mcpRdtCall($this->token, ['rows' => $rows]);
    expect(mcpRdtSaid($answer))->toBe($said)->and($answer['items'])->toBe($trial['items'])->and($answer)->not->toHaveKey('next_cursor')
        ->and([$answer['created'], $answer['skipped'], $answer['failed'], $answer['not_reached'], $answer['more_items']])->toBe([2, 2, 4, 0, 0])
        ->and(mcpRdtHeld())->toBe(['vi /cu /moi 301', 'vi /tam /nhap 302'])
        // one that is skipped costs a place too: the import keeps a note of it
        ->and((int) RateLimiter::attempts('mcp-redirects-website:1'))->toBe(8)
        ->and(DB::connection('pgsql_admin')->table('import_runs')->where('ulid', $answer['run'])->value('source_kind'))->toBe('manual');
    foreach ($answer['items'] as $row) {
        expect(($row['next'] === null) === ($row['code'] === null))->toBeTrue();
    }

    expect(mcpRdtSaid(mcpRdtCall($this->token, ['rows' => [$rows[0], ['to' => '/song'] + $rows[1]]])))->toBe(['skipped already_here', 'skipped source_changed']);
    DB::connection('pgsql_admin')->table('redirects')->where('from_path', '/cu')->update(['deleted_at' => now()]);
    expect(mcpRdtSaid(mcpRdtCall($this->token, ['rows' => [$rows[0]]])))->toBe(['skipped draft_deleted']);
});

it('never finds or changes anything of another website', function (): void {
    mcpRdtMoved('https://cu.example/cua-b-cu', '/cua-b', site: 2);

    expect(mcpRdtCall($this->token)['items'])->toBe([])
        // a page of the other website is no page to lead to
        ->and(mcpRdtSaid(mcpRdtCall($this->token, ['rows' => [['from' => '/cua-b-cu', 'to' => '/cua-b']]])))->toBe(['failed fields_invalid'])
        ->and(mcpRdtHeld())->toBe([])->and(mcpRdtHeld(2))->toBe([]);
});

it('refuses wrong fields by name', function (array $change, string $named): void {
    $ask = array_filter([...['source_host' => 'cu.example', 'trial' => true, 'from_imported' => true], ...$change], static fn (mixed $value): bool => $value !== 'none');

    expect(mcpToolRefused(mcpTool($this->token, 'import_redirects', $ask), 'fields_invalid'))->toContain($named);
})->with([
    'no trial' => [['trial' => 'none'], 'trial'],
    'a trial as text' => [['trial' => 'true'], 'trial'],
    'neither of the two' => [['from_imported' => 'none'], 'from_imported, rows'],
    'both' => [['rows' => [['from' => '/a', 'to' => '/b']]], 'from_imported, rows'],
    'from_imported false' => [['from_imported' => false], 'from_imported'],
    'an empty list' => [['from_imported' => 'none', 'rows' => []], 'rows'],
    'a cursor with rows' => [['from_imported' => 'none', 'rows' => [['from' => '/a', 'to' => '/b']], 'cursor' => 'abc'], 'cursor'],
    'a field it does not have' => [['external' => true], 'external'],
]);

it('takes no name of another website that runs here, nor one that is none', function (string $host, string $code): void {
    mcpToolRefused(mcpTool($this->token, 'import_redirects', ['source_host' => $host, 'trial' => true, 'from_imported' => true]), $code);
})->with(['another one here' => ['b.test', 'source_is_this_website'], 'an address' => ['https://cu.example/', 'source_host_invalid']]);

it('leads the old addresses on when the old domain is this website\'s own by now, with or without www', function (string $host): void {
    mcpRdtMoved('https://a.test/gioi-thieu-cu', '/gioi-thieu');

    expect(mcpRdtSaid(mcpRdtCall($this->token, ['source_host' => $host])))->toBe(['created'])
        ->and(mcpRdtSaid(mcpRdtCall($this->token, ['source_host' => $host, 'rows' => [['from' => 'https://a.test/menu-cu', 'to' => '/gioi-thieu']]])))->toBe(['created'])
        ->and(mcpRdtHeld())->toBe(['vi /gioi-thieu-cu /gioi-thieu 301', 'vi /menu-cu /gioi-thieu 301']);
})->with(['a.test', 'www.a.test']);

it('adds nothing for a person who may not change the settings, or a website that is not open', function (): void {
    mcpRdtMoved('https://cu.example/cu', '/moi');
    $ask = ['source_host' => 'cu.example', 'trial' => false, 'from_imported' => true];
    $looked = false;
    DB::listen(static function (QueryExecuted $query) use (&$looked): void {
        $looked = $looked || str_contains($query->sql, 'from "import_items"');
    });
    foreach (['provisioning', 'paused'] as $closed) {
        DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => $closed]);
        mcpToolRefused(mcpTool($this->token, 'import_redirects', $ask), 'website_closed');
    }
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'active']);
    $group = app(PlatformAccess::class)->onPlatform(fn (): Role => Role::findByName('support', PermissionRegistry::GUARD));
    $group->givePermissionTo('platform.sites.manage');
    try {
        mcpToolRefused(mcpTool(mcpToken(mcpStaff('support'), mcpRegistered(), change: ['scope' => 'mcp:redirects']), 'import_redirects', $ask), 'forbidden');
    } finally {
        $group->revokePermissionTo('platform.sites.manage');
    }

    expect(mcpRdtHeld())->toBe([])->and($looked)->toBeFalse();
});

it('limits the redirects a website tries in a day, and looks again before it writes', function (): void {
    mcpRdtMoved('https://cu.example/cu', '/moi');
    $key = 'mcp-redirects-website:1';
    $ask = ['source_host' => 'cu.example', 'trial' => false, 'from_imported' => true];
    $filled = false;
    DB::listen(static function (QueryExecuted $query) use (&$filled, $key): void {
        // another call that writes while this one looks them up
        if (! $filled && str_contains($query->sql, 'from "import_items"')) {
            $filled = true;
            RateLimiter::increment($key, 86_400, CallLimits::REDIRECTS_A_DAY);
        }
    });
    mcpToolRefused(mcpTool($this->token, 'import_redirects', $ask), 'busy');
    expect($filled)->toBeTrue()->and(mcpRdtHeld())->toBe([])->and((int) RateLimiter::attempts($key))->toBe(CallLimits::REDIRECTS_A_DAY);

    mcpToolRefused(mcpTool($this->token, 'import_redirects', ['source_host' => 'cu.example', 'trial' => false, 'rows' => [['from' => '/cu', 'to' => '/moi']]]), 'busy');
    // and without room nothing is looked up
    $filled = false;
    mcpToolRefused(mcpTool($this->token, 'import_redirects', $ask), 'busy');
    expect($filled)->toBeFalse();
    expect(mcpRdtCall($this->token, trial: true)['created'])->toBe(1);
});

it('gives every place back when the website is closed while the redirects are looked up', function (): void {
    mcpRdtMoved('https://cu.example/cu', '/moi');
    $closed = false;
    DB::listen(static function (QueryExecuted $query) use (&$closed): void {
        if (! $closed && str_contains($query->sql, 'from "import_items"')) {
            $closed = true;
            DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'paused']);
        }
    });
    mcpToolRefused(mcpTool($this->token, 'import_redirects', ['source_host' => 'cu.example', 'trial' => false, 'from_imported' => true]), 'website_closed');

    expect($closed)->toBeTrue()->and(mcpRdtHeld())->toBe([])->and((int) RateLimiter::attempts('mcp-redirects-website:1'))->toBe(0);
});

it('takes nothing off a new day when redirects counted in the one before were not tried', function (): void {
    mcpRdtMoved('https://cu.example/cu', '/moi');
    $key = 'mcp-redirects-website:1';
    $closed = false;
    DB::listen(static function (QueryExecuted $query) use (&$closed): void {
        if (! $closed && str_contains($query->sql, 'from "import_items"')) {
            $closed = true;
            DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'paused']);
        }
    });
    $over = WindowOver::atQuery($key, 86_400);
    mcpToolRefused(mcpTool($this->token, 'import_redirects', ['source_host' => 'cu.example', 'trial' => false, 'from_imported' => true]), 'website_closed');

    expect($over())->toBeTrue()->and((int) RateLimiter::attempts($key))->toBe(1);
});

it('begins no list once its time is over, says to send the same call again, and counts nothing', function (): void {
    mcpRdtMoved('https://cu.example/cu', '/moi');
    Carbon::setTestNow(Carbon::now()->startOfSecond());
    $late = true;
    DB::listen(static function (QueryExecuted $query) use (&$late): void {
        if ($late && str_contains($query->sql, 'from "import_items"')) {
            $late = false;
            Carbon::setTestNow(Carbon::now()->addSeconds(10));
        }
    });
    $answer = mcpRdtCall($this->token);
    expect(mcpRdtSaid($answer))->toBe(['not_reached not_reached'])->and($answer['not_reached'])->toBe(1)->and($answer['items'][0]['next'])->toContain('same call again')
        ->and(mcpRdtHeld())->toBe([])->and((int) RateLimiter::attempts('mcp-redirects-website:1'))->toBe(0)
        ->and(mcpRdtSaid(mcpRdtCall($this->token)))->toBe(['created']);
});

it('logs counts only, and names the connection in the audit, never an address', function (): void {
    mcpPage(1, '/bi-mat-moi');
    $lines = new ArrayObject;
    Event::listen(MessageLogged::class, static fn (MessageLogged $line) => $lines->append([$line->message, $line->context]));
    mcpRdtCall($this->token, ['rows' => [['from' => '/bi-mat-cu', 'to' => '/bi-mat-moi'], ['from' => '/bi-mat?a=1', 'to' => '/bi-mat-moi']]]);
    $line = array_values(array_filter($lines->getArrayCopy(), static fn (array $one): bool => $one[0] === 'mcp.tool'))[0][1];
    $audit = DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'import.run.finished')->orderByDesc('id')->value('meta');

    expect($line)->toMatchArray(['tool' => 'import_redirects', 'outcome' => 'ok', 'counts' => ['created' => 1, 'skipped' => 0, 'failed' => 1, 'not_reached' => 0]])
        ->and(json_encode($line, JSON_UNESCAPED_SLASHES).$audit)->not->toContain('bi-mat')
        ->and(json_decode((string) $audit, true)['connection'])->toBe(mcpGrant($this->mcp)?->ulid);
});

it('reads as often for five hundred items as for one, and has added them well before the worker\'s time is over', function (): void {
    $cost = function (): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $began = hrtime(true);
        $answer = mcpRdtCall($this->token);
        DB::disableQueryLog();

        return [$answer['created'], count(DB::getQueryLog()), (hrtime(true) - $began) / 1e9];
    };
    mcpRdtMoved('https://cu.example/dau-cu', '/dau');
    $cost();
    mcpRdtMoved('https://cu.example/mot-cu', '/mot');
    [$one, $few] = $cost();
    foreach (range(1, 500) as $n) {
        mcpRdtMoved("https://cu.example/nhieu-{$n}-cu", "/nhieu-{$n}");
    }
    DB::connection('pgsql_admin')->table('import_items')->where('source_url', 'like', '%dau-cu')->orWhere('source_url', 'like', '%mot-cu')->update(['entry_id' => null]);
    [$many, $most, $seconds] = $cost();

    // each redirect is written by a statement of its own; those already here are looked for some hundreds at a time
    expect([$one, $many])->toBe([1, 500])->and($most - $few - ($many - $one))->toBeBetween(0, 3)->and($seconds)->toBeLessThan(20.0);
    fwrite(STDERR, sprintf("\n500 redirects: %.2f s\n", $seconds));
});
