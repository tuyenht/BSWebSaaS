<?php

declare(strict_types=1);

use App\Modules\Identity\Models\User;
use App\Modules\Import\Actions\ImportImages as BringImages;
use App\Modules\Import\Support\ImportedItems;
use App\Modules\Import\WordPress\SourceHost;
use App\Modules\Import\WordPress\WpItem;
use App\Modules\Import\WordPress\WpItems;
use App\Modules\Import\WordPress\WpPicture;
use App\Modules\Mcp\Enums\ToolProblem;
use App\Modules\Mcp\Exceptions\ToolRefused;
use App\Modules\Mcp\Server\Tools\ImportImages;
use App\Modules\Mcp\Support\CallLimits;
use App\Modules\Mcp\Support\Connection;
use App\Modules\Mcp\Support\OldWebsites;
use App\Modules\Mcp\Support\OpenWebsite;
use App\Modules\Media\Jobs\DropFreedObjects;
use App\Modules\Media\Services\ExternalImageFetcher;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Http\SafeHttp;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;

require_once __DIR__.'/helpers.php';

/*
 * import_images: the pictures of named items of an old website into the library of the connection's website, a call
 * at a time to the end of them; who may, what is open meanwhile, and what is told, logged and written down. DNS is
 * answered here and every request faked.
 */

beforeEach(function (): void {
    mcpWebsites();
    mcpOn();
    Storage::fake('r2');
    Queue::fake([DropFreedObjects::class]);
    config(['media.storage_enforce' => false, 'media.driver' => 'cloudflare', 'media.cloudflare.base' => 'https://img.example.net']);
    Http::preventStrayRequests();
    // the items are read through SafeHttp, the pictures through ExternalImageFetcher, which looks names up by itself
    app()->instance(SafeHttp::class, new SafeHttp(static fn (string $host): array => ['93.184.216.34']));
    $this->lookedUp = new ArrayObject;
    app()->instance(ExternalImageFetcher::class, new class(app(CurrentSite::class), $this->lookedUp) extends ExternalImageFetcher
    {
        /** @param  ArrayObject<int, string>  $lookedUp */
        public function __construct(CurrentSite $current, private ArrayObject $lookedUp)
        {
            parent::__construct($current);
        }

        #[Override]
        protected function resolveHostIps(string $host): array
        {
            $this->lookedUp->append($host);

            return [$host === 'trong.example' ? '10.0.0.5' : '93.184.216.34'];
        }
    });
    $this->user = mcpStaff();
    $this->mcp = mcpRegistered();
    $this->token = mcpToken($this->user, $this->mcp);
});

afterEach(function (): void {
    mcpOff();
});

/** A 1×1 PNG; another $tail makes another file. */
function mcpPicFile(string $tail): string
{
    return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true).$tail;
}

/** @param  list<string>  $names  of files on the old website, or addresses from its root, or whole ones */
function mcpPicText(array $names): string
{
    return '<p>Lời riêng</p>'.implode('', array_map(static fn (string $name): string => '<img src="'.(str_contains($name, ':') || $name[0] === '/' ? $name : 'https://cu.example/f/'.$name).'">', $names));
}

/**
 * The old website: its pages by id with their text, the covers they have, and what each picture answers (a status
 * or a closure called first; its file for every other). Every request is noted with what was open here meanwhile.
 *
 * @param  array<int, string>  $pages
 * @param  array<string, int|Closure>  $files  by the name of the file
 * @param  array<int, string>  $covers  address by page id
 * @return ArrayObject<int, array{url: string, inside: bool}>
 */
function mcpPicFake(array $pages, array $files = [], array $covers = [], ?Closure $reading = null): ArrayObject
{
    $seen = new ArrayObject;
    Http::fake(['*' => static function (Request $request) use ($pages, $files, $covers, $reading, $seen) {
        $url = $request->url();
        $seen->append(['url' => $url, 'inside' => DB::transactionLevel() > 0 || app(CurrentSite::class)->hasId()]);
        if (! str_contains($url, '/wp-json/')) {
            $name = basename((string) parse_url($url, PHP_URL_PATH));
            $answer = $files[$name] ?? 200;
            $answer = $answer instanceof Closure ? $answer() ?? 200 : $answer;

            return $answer === 200 ? Http::response(mcpPicFile($name)) : Http::response('', $answer);
        }
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $ids = array_map(intval(...), explode(',', (string) $query['include']));
        if (str_contains($url, '/media')) {
            $body = array_map(static fn (int $id): array => ['id' => $id, 'source_url' => $covers[$id - 1000]], $ids);
        } else {
            $reading === null ? null : $reading();
            $body = array_map(static fn (int $id): array => [
                'id' => $id, 'type' => 'page', 'link' => "https://cu.example/trang-{$id}/", 'slug' => "trang-{$id}", 'title' => ['rendered' => "Trang {$id}"], 'parent' => 0,
                'content' => ['rendered' => $pages[$id], 'protected' => false], 'featured_media' => isset($covers[$id]) ? 1000 + $id : 0,
            ], array_values(array_filter($ids, static fn (int $id): bool => isset($pages[$id]))));
        }

        return Http::response((string) json_encode($body), 200, ['Content-Type' => 'application/json']);
    }]);

    return $seen;
}

/** @param  array<string, mixed>  $more */
function mcpPicCall(string $token, array $more = [], string $ulid = MCP_SITE_A): TestResponse
{
    return mcpTool($token, 'import_images', [...['source_host' => 'cu.example', 'type' => 'page', 'old_ids' => [7]], ...$more], $ulid);
}

/** @return list<string> the names of the pictures that were asked for */
function mcpPicAsked(ArrayObject $seen): array
{
    return array_values(array_map(static fn (string $url): string => basename($url), array_filter(array_column($seen->getArrayCopy(), 'url'), static fn (string $url): bool => ! str_contains($url, '/wp-json/'))));
}

function mcpPicSite(string $status): void
{
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => $status]);
}

function mcpPicCount(string $table, int $site = 1): int
{
    return DB::connection('pgsql_admin')->table($table)->where('site_id', $site)->count();
}

it('brings in the pictures of the text and the cover, with nothing of ours open while it waits, and only once', function (): void {
    $seen = mcpPicFake([7 => mcpPicText(['a.png', 'a-300x200.png', 'mat.png']), 8 => mcpPicText(['a.png'])], ['mat.png' => 404], [7 => 'https://cu.example/f/bia.png']);
    $first = mcpAnswer(mcpPicCall($this->token, ['old_ids' => [7, 8, 9]]));

    expect($first)->toMatchArray([
        'pictures' => 3, 'here' => 2, 'brought' => 2, 'left' => 0, 'goes_on' => false, 'more_failed' => 0, 'without_alt' => 2, 'more_pictures' => 0,
        'items_missing' => [['old_id' => 9, 'code' => 'old_item_gone']], 'covers_not_read' => [],
    ])->and($first['failed'])->toBe([['old_id' => 7, 'code' => 'not_found', 'problem' => __('import.picture_not_found', [], 'vi'), 'old' => ['address' => 'https://cu.example/f/mat.png']]])
        ->and(DB::connection('pgsql_admin')->table('import_runs')->orderByDesc('id')->value('ulid'))->toBe($first['run'])
        ->and(mcpPicAsked($seen))->toBe(['bia.png', 'a.png', 'mat.png'])
        ->and(array_filter(array_column($seen->getArrayCopy(), 'inside')))->toBe([])
        ->and([mcpPicCount('media'), app(CurrentSite::class)->hasId(), DB::transactionLevel()])->toBe([2, false, 0]);

    // sent again only the one that failed is tried again
    $again = mcpAnswer(mcpPicCall($this->token, ['old_ids' => [7, 8, 9]]));
    expect([$again['here'], $again['brought'], $again['goes_on'], mcpPicAsked($seen)])->toBe([2, 0, false, ['bia.png', 'a.png', 'mat.png', 'mat.png']]);
});

it('makes no run when every picture is here already', function (): void {
    mcpPicFake([7 => mcpPicText(['a.png'])]);
    mcpAnswer(mcpPicCall($this->token));
    $again = mcpAnswer(mcpPicCall($this->token));

    expect([$again['here'], $again['brought'], $again['run'], mcpPicCount('import_runs')])->toBe([1, 0, null, 1]);
});

it('comes to the end of the pictures for a caller who follows goes_on, though many fail for ever', function (): void {
    $names = array_map(static fn (int $n): string => "{$n}.png", range(1, 60));
    mcpPicFake([7 => mcpPicText(array_slice($names, 0, 30)), 8 => mcpPicText(array_slice($names, 30))], array_fill_keys(array_slice($names, 0, 25), 404));
    $brought = [];
    do {
        $answer = mcpAnswer(mcpPicCall($this->token, ['old_ids' => [7, 8]]));
        $brought[] = $answer['brought'];
        // the old website is asked for so many a minute
        $this->travel(61)->seconds();
    } while ($answer['goes_on'] && count($brought) < 10);

    // 20 a call in the order of the texts, of which the first 25 fail; then 20 of those once more, for the last
    // call that brought some in had not tried them
    expect($brought)->toBe([0, 15, 20, 0])
        ->and([$answer['pictures'], $answer['here'], $answer['left'], count($answer['failed']), $answer['more_failed']])->toBe([60, 35, 0, 20, 5]);
});

it('fetches a picture and a cover within the old website from there, and tells one that failed as it was written', function (): void {
    $seen = mcpPicFake([7 => mcpPicText(['/f/a.png', '/f/mat.png', '/\trong.example/x.png'])], ['mat.png' => 404], [7 => '/f/bia.png']);
    $answer = mcpAnswer(mcpPicCall($this->token));
    $asked = array_values(array_filter(array_column($seen->getArrayCopy(), 'url'), static fn (string $url): bool => ! str_contains($url, '/wp-json/')));

    expect($asked)->toBe(['https://cu.example/f/bia.png', 'https://cu.example/f/a.png', 'https://cu.example/f/mat.png'])
        ->and([$answer['pictures'], $answer['here'], $answer['brought'], $answer['covers_not_read']])->toBe([4, 2, 2, []])
        ->and(array_column($answer['failed'], 'code'))->toBe(['not_found', 'fields_invalid'])
        ->and(array_column(array_column($answer['failed'], 'old'), 'address'))->toBe(['/f/mat.png', '/\trong.example/x.png'])
        ->and(array_unique($this->lookedUp->getArrayCopy()))->toBe(['cu.example']);
});

it('refuses wrong fields by name before it reads', function (array $fields, string $named): void {
    $seen = mcpPicFake([7 => '']);

    expect(mcpToolRefused(mcpPicCall($this->token, $fields), 'fields_invalid'))->toContain($named)->and($seen)->toHaveCount(0);
})->with([
    'no ids' => [['old_ids' => []], 'old_ids'],
    'too many' => [['old_ids' => range(1, 26)], 'old_ids'],
    'one twice' => [['old_ids' => [7, 7]], 'old_ids'],
    'an id in digits' => [['old_ids' => ['7']], 'old_ids'],
    'an address' => [['picture' => 'https://cu.example/f/a.png'], 'picture'],
]);

it('looks for no old website for a person who may not add pictures, or a website that takes none', function (): void {
    $seen = mcpPicFake([7 => mcpPicText(['a.png'])]);
    mcpPicSite('provisioning');
    mcpToolRefused(mcpPicCall($this->token), 'website_closed');
    mcpPicSite('active');

    $group = app(PlatformAccess::class)->onPlatform(fn (): Role => Role::findByName('support', PermissionRegistry::GUARD));
    $group->givePermissionTo('platform.sites.manage');
    try {
        // before the host is judged: one that is none would be refused as that
        mcpToolRefused(mcpPicCall(mcpToken(mcpStaff('support'), mcpRegistered()), ['source_host' => 'localhost']), 'forbidden');
    } finally {
        $group->revokePermissionTo('platform.sites.manage');
    }
    expect($seen)->toHaveCount(0);
});

it('downloads nothing for a website that was paused while its old one was read', function (): void {
    $seen = mcpPicFake([7 => mcpPicText(['a.png'])], reading: static fn () => mcpPicSite('paused'));
    mcpToolRefused(mcpPicCall($this->token), 'website_closed');
    $lock = Cache::lock(OldWebsites::LOCK, 5);

    expect(mcpPicAsked($seen))->toBe([])->and($lock->get() && $lock->release())->toBeTrue();
});

it('stops when the website is paused between two pictures, and keeps those that came', function (): void {
    $seen = mcpPicFake([7 => mcpPicText(['a.png', 'b.png', 'c.png'])], ['b.png' => static fn () => mcpPicSite('paused')]);
    mcpToolRefused(mcpPicCall($this->token), 'website_closed');

    expect(mcpPicAsked($seen))->toBe(['a.png', 'b.png'])->and(mcpPicCount('media'))->toBe(1);
});

it('stops when the right is taken away between two pictures, and says what it did until then', function (): void {
    $id = $this->user->id;
    $seen = mcpPicFake([7 => mcpPicText(['a.png', 'b.png', 'c.png'])], ['b.png' => static function () use ($id): void {
        DB::connection('pgsql_admin')->table('model_has_roles')->where('model_id', $id)->delete();
    }]);
    $answer = mcpAnswer(mcpPicCall($this->token));

    expect([$answer['here'], $answer['brought'], $answer['left'], $answer['goes_on'], array_column($answer['failed'], 'code'), $answer['more_failed']])
        ->toBe([1, 1, 2, false, ['forbidden'], 0])
        ->and(mcpPicAsked($seen))->toBe(['a.png', 'b.png'])->and(mcpPicCount('media'))->toBe(1);
});

it('says that the time was over when the reading left none for the pictures', function (): void {
    $seen = mcpPicFake([]);
    $tool = app(ImportImages::class);
    $about = [new Connection(mcpGrant($this->mcp), $this->user, ['mcp:import']), app(OpenWebsite::class), SourceHost::of('cu.example', ['moi.example'])];
    $read = new WpItems([new WpItem(id: 7, type: 'page', link: 'https://cu.example/trang-7/', html: mcpPicText(['a.png']))]);
    // the tool's own two steps after a reading that ended a second too late: no test can wait those 20 seconds
    $until = hrtime(true) - 1_000_000_000;
    $round = (new ReflectionMethod($tool, 'follow'))->invoke($tool, ...[...$about, $read, $until]);
    $problem = null;
    try {
        (new ReflectionMethod($tool, 'tell'))->invoke($tool, ...[...$about, ['old_ids' => [7]], $round, $until]);
    } catch (ToolRefused $refused) {
        $problem = $refused->problem;
    }

    expect($problem)->toBe(ToolProblem::OutOfTime)->and($seen)->toHaveCount(0)->and(mcpPicCount('import_items'))->toBe(0);
});

it('says what it did until the storage was full, and does not go on', function (): void {
    $seen = mcpPicFake([7 => mcpPicText(['a.png', 'b.png'])]);
    config(['media.storage_enforce' => true]);
    deleteAllPlans();
    $admin = DB::connection('pgsql_admin');
    $plan = (int) $admin->table('plans')->insertGetId(['key' => 'mcp-pic', 'name' => 'Nhỏ', 'is_active' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => 'media.storage_mb', 'value' => json_encode(0)]);
    $admin->table('sites')->where('id', 1)->update(['plan_id' => $plan]);
    Cache::flush();
    try {
        $answer = mcpAnswer(mcpPicCall($this->token));
    } finally {
        $admin->statement('truncate tenant_history restart identity cascade');
        deleteAllPlans();
        Cache::flush();
    }

    expect([$answer['here'], $answer['left'], $answer['goes_on'], array_column($answer['failed'], 'code')])->toBe([0, 2, false, ['storage_full']])
        ->and(mcpPicAsked($seen))->toBe([]);
});

it('takes no picture from inside the network, and gives its address without the query', function (): void {
    $seen = mcpPicFake([7 => mcpPicText(['https://trong.example/thu@mail.example/x.png?X-Signature=bimat', 'a.png'])]);
    $this->user->forceFill(['preferences' => ['locale' => 'en']])->save();
    $said = mcpPicCall($this->token);
    $answer = mcpAnswer($said);

    // its name was looked up and is refused for the address it leads to: nothing was asked for there
    expect($this->lookedUp->getArrayCopy())->toBe(['trong.example', 'cu.example'])->and(mcpPicAsked($seen))->toBe(['a.png'])
        ->and([$answer['brought'], array_column($answer['failed'], 'code')])->toBe([1, ['fetch_failed']])
        // in the language of the person
        ->and($answer['failed'][0]['problem'])->toBe(__('import.picture_fetch_failed', [], 'en'))
        ->and($answer['failed'][0]['old']['address'])->toStartWith('https://trong.example/')
        ->and((string) $said->getContent())->not->toContain('bimat')->not->toContain('mail.example');
});

it('tells a website nothing of what another one brought in', function (): void {
    $seen = mcpPicFake([7 => mcpPicText(['a.png'])]);
    mcpAnswer(mcpPicCall($this->token));
    $answer = mcpAnswer(mcpPicCall(mcpToken($this->user, mcpRegistered(), MCP_SITE_B), ulid: MCP_SITE_B));

    expect([$answer['here'], $answer['brought'], mcpPicAsked($seen)])->toBe([1, 1, ['a.png', 'a.png']])
        ->and([mcpPicCount('media', 1), mcpPicCount('media', 2)])->toBe([1, 1]);
});

it('names a picture whose file is in the Trash, and does not bring it back', function (): void {
    $seen = mcpPicFake([7 => mcpPicText(['a.png'])]);
    mcpAnswer(mcpPicCall($this->token));
    DB::connection('pgsql_admin')->table('media')->where('site_id', 1)->update(['deleted_at' => now()]);
    $answer = mcpAnswer(mcpPicCall($this->token));

    expect([$answer['here'], $answer['left'], $answer['goes_on'], array_column($answer['failed'], 'code')])->toBe([0, 0, false, ['file_in_trash']])
        ->and(mcpPicAsked($seen))->toBe(['a.png']);
});

it('knows what became of a picture whose file was deleted for good, for a person who may see the library and one who may not', function (): void {
    $gone = false;
    mcpPicFake([7 => mcpPicText(['a.png'])], ['a.png' => static function () use (&$gone): ?int {
        return $gone ? 404 : null;
    }]);
    $uploader = User::factory()->create();
    app(Tenancy::class)->enter(1, static fn () => grantRole($uploader, 'mcp-pic-uploader', ['media.upload']));
    $uploader = $uploader->fresh();
    $key = (string) WpPicture::address('https://cu.example/f/a.png')?->key;
    $states = fn (): array => array_map(static fn (User $person): ?string => app(Tenancy::class)->enter(1, static fn (): array => app(ImportedItems::class)->pictures($person, [$key]))[$key] ?? null, [$this->user, $uploader]);
    mcpAnswer(mcpPicCall($this->token));
    expect($states())->toBe(['here', 'here']);

    DB::connection('pgsql_admin')->table('media')->where('site_id', 1)->update(['deleted_at' => now()]);
    expect($states())->toBe(['trash', 'here']);
    DB::connection('pgsql_admin')->table('media')->where('site_id', 1)->delete();
    expect($states())->toBe([null, 'here']);

    // tried again it fails: not one that was never tried
    $gone = true;
    $answer = mcpAnswer(mcpPicCall($this->token));
    expect([$answer['here'], $answer['left'], array_column($answer['failed'], 'code')])->toBe([0, 0, ['not_found']])->and($states())->toBe(['failed', 'here']);

    $gone = false;
    $answer = mcpAnswer(mcpPicCall($this->token));
    expect([$answer['here'], $answer['brought']])->toBe([1, 1])->and($states())->toBe(['here', 'here']);
});

it('looks at the day again once no other call can count, before it downloads', function (): void {
    $seen = mcpPicFake([7 => mcpPicText(['a.png'])], reading: static fn () => RateLimiter::increment('mcp-pictures-website:1', 86_400, CallLimits::PICTURES_A_DAY - BringImages::MAX_ITEMS + 1));
    mcpToolRefused(mcpPicCall($this->token), 'busy');

    expect($seen)->toHaveCount(1)->and(mcpPicAsked($seen))->toBe([])->and(mcpPicCount('import_runs'))->toBe(0);
});

it('limits the pictures a website tries in a day, and counts those it tried', function (): void {
    $key = 'mcp-pictures-website:1';
    $seen = mcpPicFake([7 => mcpPicText(['a.png', 'mat.png'])], ['mat.png' => 404]);
    mcpAnswer(mcpPicCall($this->token));
    expect((int) RateLimiter::attempts($key))->toBe(2)
        // at the old website the reading of the item counts with them
        ->and((int) RateLimiter::attempts('mcp-old-host:cu.example'))->toBe(3);

    RateLimiter::increment($key, 86_400, CallLimits::PICTURES_A_DAY - BringImages::MAX_ITEMS - 1);
    $before = count($seen);
    $text = mcpToolRefused(mcpPicCall($this->token), 'busy');
    preg_match('/wait (\d+) seconds/', $text, $wait);

    expect(count($seen))->toBe($before)->and((int) $wait[1])->toBeGreaterThan(80_000)->toBeLessThanOrEqual(86_400)
        // each website has its own day
        ->and(mcpAnswer(mcpPicCall(mcpToken($this->user, mcpRegistered(), MCP_SITE_B), ulid: MCP_SITE_B))['brought'])->toBe(1);
});

it('has the website rest for as long as the pictures took, too', function (): void {
    $this->freezeSecond();
    mcpPicFake([7 => mcpPicText(['a.png'])], ['a.png' => fn () => $this->travel(9)->seconds()]);
    mcpAnswer(mcpPicCall($this->token));
    // 9 seconds of rest are let pass and added to the next one; 11 would not be
    mcpAnswer(mcpPicCall($this->token));

    expect((float) Cache::get('mcp-old-rest:1') - now()->getTimestamp())->toBe(9.0);
});

it('logs counts only, and names the connection in the audit', function (): void {
    mcpPicFake([7 => mcpPicText(['bimat.png', 'mat.png'])], ['mat.png' => 404]);
    $lines = new ArrayObject;
    Event::listen(MessageLogged::class, static fn (MessageLogged $line) => $lines->append([$line->message, $line->context]));
    mcpAnswer(mcpPicCall($this->token));
    $line = array_values(array_filter($lines->getArrayCopy(), static fn (array $one): bool => $one[0] === 'mcp.tool'))[0][1];
    $audit = DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'import.run.finished')->orderByDesc('id')->value('meta');

    expect($line)->toMatchArray(['tool' => 'import_images', 'outcome' => 'ok', 'requests' => 1, 'counts' => ['pictures' => 2, 'here' => 1, 'brought' => 1, 'left' => 0, 'more_pictures' => 0, 'failed' => 1]])
        ->and(json_encode($line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).$audit)->not->toContain('mat.png')->not->toContain('riêng')
        ->and(json_decode((string) $audit, true)['connection'])->toBe(mcpGrant($this->mcp)?->ulid);
});

it('costs a fixed number of statements a call and a picture', function (): void {
    $cost = function (int $id): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        mcpAnswer(mcpPicCall($this->token, ['old_ids' => [$id]]));
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $names = static fn (string $of, int $many): array => array_map(static fn (int $n): string => "{$of}{$n}.png", range(1, $many));
    mcpPicFake([1 => mcpPicText($names('w', 2)), 2 => mcpPicText($names('a', 1)), 3 => mcpPicText($names('b', 2)), 4 => mcpPicText($names('c', 11))]);
    $cost(1);
    [$one, $two, $many] = [$cost(2), $cost(3), $cost(4)];

    expect($many - $one)->toBe(10 * ($two - $one))
        // nothing new: looking up a few pictures costs what looking up many does
        ->and($cost(4))->toBe($cost(2))->toBeLessThan($one);
});
