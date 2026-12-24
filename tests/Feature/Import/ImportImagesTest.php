<?php

use App\Modules\Cms\Support\EntryProseBody;
use App\Modules\Identity\Models\User;
use App\Modules\Import\Actions\ImportImages;
use App\Modules\Import\Data\ImportBatch;
use App\Modules\Import\Data\ImportedPicture;
use App\Modules\Import\Data\ImportItemResult;
use App\Modules\Import\Data\ImportReport;
use App\Modules\Import\Enums\ImportChannel;
use App\Modules\Import\Enums\ImportProblem;
use App\Modules\Import\Enums\ImportSource;
use App\Modules\Import\Exceptions\ImportFault;
use App\Modules\Import\Models\ImportRun;
use App\Modules\Import\Support\LocalPictures;
use App\Modules\Media\Jobs\DropFreedObjects;
use App\Modules\Media\Models\Media;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Support\Bytes;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Exceptions\SiteNotActive;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../../Fixtures/import-disk.php';

/*
 * Pictures of an old website brought into the library: downloaded with no website context and no
 * transaction open, the original size first, one file for every size and every copy, judged by its bytes,
 * each stored with its row or not at all, within limits, and only for a member who may upload here.
 */

/** Where the old website's pictures are: a public address, so that no name is looked up. */
const IPX_OLD = 'https://93.184.216.34/wp-content/uploads/';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy(); // sites 1 (a.test) / 2 (b.test)
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity');
    Storage::fake('r2');
    Queue::fake([DropFreedObjects::class]);
    config(['media.storage_enforce' => false, 'media.driver' => 'cloudflare', 'media.cloudflare.base' => 'https://img.example.net']);
    app()->setLocale('vi');
    $this->asked = $this->seconds = [];
    $this->openWhileAsking = false;
    $this->temporary = glob(sys_get_temp_dir().'/import-*');
});

afterEach(function (): void {
    // whatever a test does: nothing is held open while the old website is waited for, and no copy is left behind
    expect($this->openWhileAsking)->toBeFalse()
        ->and(glob(sys_get_temp_dir().'/import-*'))->toBe($this->temporary);
});

/** A 1×1 PNG; another $tail makes another file. */
function ipxPng(string $tail = ''): string
{
    return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true).$tail;
}

/**
 * The old website: what each address answers (bytes, a status, or a closure giving either or an answer);
 * 404 for every other. Notes what was asked for, the seconds it was given, and whether anything was open then.
 *
 * @param  array<string, string|int|Closure>  $files  by the path under IPX_OLD, or a full address
 */
function ipxOld(array $files): void
{
    Http::fake(function (Request $request, array $options) use ($files): PromiseInterface {
        $test = test();
        $test->seconds = [...$test->seconds, $options['timeout']];
        $test->asked = [...$test->asked, str_replace(IPX_OLD, '', $request->url())];
        if (app(CurrentSite::class)->hasId() || DB::connection()->transactionLevel() > 0) {
            $test->openWhileAsking = true;
        }
        $answer = $files[str_replace(IPX_OLD, '', $request->url())] ?? 404;
        $answer = $answer instanceof Closure ? $answer() : $answer;

        return match (true) {
            is_int($answer) => Http::response('<h1>Không có</h1>', $answer),
            is_string($answer) => Http::response($answer),
            default => $answer,
        };
    });
}

/** An address that takes $seconds of the call's time, then answers $answer, or never does. */
function ipxSlow(string|int|null $answer = null, int $seconds = ImportImages::SECONDS): Closure
{
    return function () use ($answer, $seconds): string|int {
        test()->travel($seconds)->seconds();

        return $answer ?? throw new ConnectionException('không trả lời');
    };
}

/**
 * The same call, sent again as long as its answer says that this helps, each time with the time two pictures may take.
 *
 * @param  list<string>  $pictures
 * @return list<ImportReport>
 */
function ipxFollow(array $pictures, User $actor): array
{
    test()->freezeSecond();
    $reports = [];
    do {
        $reports[] = $report = ipxImport($pictures, $actor, stopAt: now()->addSeconds(2 * ImportImages::SECONDS));
    } while ($report->goesOn && count($reports) < 30);

    return $reports;
}

/** @return list<string> the sentences of the pictures $report did not reach, each once */
function ipxLeft(ImportReport $report): array
{
    $left = array_filter($report->items, static fn (ImportItemResult $item): bool => $item->code === ImportProblem::NotReached);

    return array_values(array_unique(array_column($left, 'problem')));
}

function ipxMember(array $permissions = ['media.view', 'media.upload'], int $site = 1): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'ipx-'.implode('-', $permissions).$site, $permissions));

    return $user->fresh() ?? $user;
}

/** @param  list<string|ImportedPicture>  $pictures  paths under IPX_OLD, or full addresses */
function ipxImport(array $pictures, User $actor, int $site = 1, mixed ...$more): ImportReport
{
    $items = array_map(static fn (string|ImportedPicture $one): ImportedPicture => $one instanceof ImportedPicture ? $one : ipxPicture($one), $pictures);

    return app(ImportImages::class)->handle($site, new ImportBatch(ImportSource::WpRest, ImportChannel::Mcp, 'old.example', $items, ...$more), $actor);
}

function ipxPicture(string $address, ?string $alt = null): ImportedPicture
{
    return new ImportedPicture(preg_match('~^(https?:)?//|^[a-z]+:~i', $address) === 1 || $address === '' || $address[0] === '/' ? $address : IPX_OLD.$address, $alt);
}

/** @return list<string> each picture's outcome, with its code when it has one */
function ipxSaid(ImportReport $report): array
{
    return array_map(static fn (ImportItemResult $item): string => $item->outcome->value.($item->code === null ? '' : ' '.$item->code->value), $report->items);
}

/** The rows of $table on website $site, read past row security. */
function ipxRows(string $table, int $site = 1): array
{
    return DB::connection('pgsql_admin')->table($table)->where('site_id', $site)->orderBy('id')->get()->all();
}

/** Every stored file, once the copies that lost their row were looked at. */
function ipxStored(): array
{
    $jobs = Queue::pushed(DropFreedObjects::class);
    test()->travel(16)->minutes();
    $jobs->each(fn (DropFreedObjects $job) => app()->call([$job, 'handle']));
    test()->travelBack();

    return Storage::disk('r2')->allFiles();
}

/** Run $then while website 1's plan holds $megabytes and refuses more. */
function ipxRoom(int $megabytes, Closure $then): void
{
    config(['media.storage_enforce' => true]);
    deleteAllPlans();
    Cache::flush();
    $admin = DB::connection('pgsql_admin');
    $plan = (int) $admin->table('plans')->insertGetId(['key' => 'ipx-plan', 'name' => 'Nhỏ', 'is_active' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => 'media.storage_mb', 'value' => json_encode($megabytes)]);
    $admin->table('sites')->where('id', 1)->update(['plan_id' => $plan]);
    try {
        $then();
    } finally {
        $admin->statement('truncate tenant_history restart identity cascade');
        deleteAllPlans();
        Cache::flush();
    }
}

/** Do $then the first time the import runs a statement that holds $sql, inside the step that ran it. */
function ipxWhenRun(string $sql, Closure $then): void
{
    $done = false;
    DB::listen(function (QueryExecuted $query) use ($sql, $then, &$done): void {
        if (! $done && str_contains($query->sql, $sql)) {
            $done = true;
            $then();
        }
    });
}

/** A fault while the first picture is written; $then once that step is undone, before anything else is done about it. */
function ipxFaultThen(Closure $then): void
{
    ipxWhenRun('update import_items i set', function () use ($then): void {
        $done = false;
        Event::listen(TransactionRolledBack::class, function () use ($then, &$done): void {
            if (! $done) {
                $done = true;
                $then();
            }
        });

        throw new RuntimeException('hỏng khi ghi');
    });
}

function ipxDropConnection(): void
{
    DB::select('select pg_terminate_backend(pg_backend_pid())');
}

function ipxTakeRights(User $from): void
{
    DB::connection('pgsql_admin')->table('model_has_roles')->where('model_id', $from->id)->delete();
}

/** The one run of the call was ended, and one audit row says the same: created, skipped, failed, not reached. */
function ipxEnded(int ...$counts): void
{
    $run = ipxRows('import_runs')[0];
    $audits = DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'import.run.finished')->get()->all();
    $meta = json_decode((string) ($audits[0]->meta ?? '[]'), true);
    expect($run->finished_at)->not->toBeNull()
        ->and([$run->created_count, $run->skipped_count, $run->failed_count])->toBe(array_slice($counts, 0, 3))
        ->and($audits)->toHaveCount(1)
        ->and([$meta['run'], $meta['created'], $meta['skipped'], $meta['failed'], $meta['not_reached']])->toBe([$run->ulid, ...$counts]);
}

/** What became of the library's file number $index of website 1. */
function ipxLose(string $how, User $by, int $index = 0): void
{
    app(Tenancy::class)->enter(1, function () use ($how, $by, $index): void {
        $file = Media::query()->orderBy('id')->get()[$index];
        $file->forceFill(['deleted_by' => $by->id, 'deleted_at' => $how === 'trash' ? now() : null])->saveQuietly();
        if ($how === 'purge') {
            DB::table('media')->where('id', $file->id)->delete();
        }
    });
}

it('brings pictures in under opaque names, with one run and one audit row that name no address', function (): void {
    ipxOld(['a.png' => ipxPng(), 'nha-may.jpg' => ipxPng('b')]);
    $writer = ipxMember();

    $report = ipxImport([ipxPicture('a.png', 'Nhà máy'), ipxPicture('nha-may.jpg', ' ')], $writer, connection: '01JFZZZZZZZZZZZZZZZZZZZZZZ');

    $files = ipxRows('media');
    $items = ipxRows('import_items');
    $run = ipxRows('import_runs')[0];
    $audit = DB::connection('pgsql_admin')->table('audit_logs')->get()->all();
    expect(ipxSaid($report))->toBe(['created', 'created'])
        ->and([$report->withoutAlt, $report->trial, $report->runUlid])->toBe([1, false, $run->ulid])
        ->and(array_column($report->items, 'mediaUlid'))->toBe(array_column($files, 'ulid'))
        ->and(array_column($report->items, 'itemUlid'))->toBe(array_column($items, 'ulid'))
        ->and(array_unique(array_column($files, 'created_by')))->toBe([$writer->id])
        // the ending is the one of the real type, whatever the address says
        ->and(array_column($files, 'original_filename'))->toBe(['a.png', 'nha-may.png'])
        ->and(array_column($files, 'mime'))->toBe(['image/png', 'image/png'])
        ->and(ipxStored())->toEqualCanonicalizing(array_column($files, 'storage_key'))
        ->and(array_column($items, 'media_id'))->toBe(array_column($files, 'id'))
        ->and(array_unique(array_column($items, 'item_kind')))->toBe(['media'])
        ->and(array_unique(array_column($items, 'locale')))->toBe([''])
        ->and(array_unique(array_column($items, 'status')))->toBe(['created'])
        ->and([$run->created_count, $run->skipped_count, $run->failed_count])->toBe([2, 0, 0])
        ->and($run->finished_at)->not->toBeNull()
        ->and($audit)->toHaveCount(1)
        ->and($audit[0]->action)->toBe('import.run.finished')
        ->and((string) $audit[0]->meta)->toContain('01JFZZZZZZZZZZZZZZZZZZZZZZ')->not->toContain('nha-may');
});

describe('which file', function (): void {
    it('takes the original and knows every size of it, in the call and in the next one', function (): void {
        ipxOld(['may.png' => ipxPng(), 'may-300x200.png' => ipxPng('small')]);
        $writer = ipxMember();

        $first = ipxImport(['may-300x200.png', 'may-1024x683.png?w=600'], $writer);
        $again = ipxImport(['may-150x150.png', 'http://93.184.216.34/wp-content/uploads/may.png?ver=2'], $writer);

        expect(ipxSaid($first))->toBe(['created', 'skipped already_here'])
            ->and(ipxSaid($again))->toBe(['skipped already_here', 'skipped already_here'])
            ->and($this->asked)->toBe(['may.png'])
            ->and(ipxRows('media'))->toHaveCount(1)
            ->and(ipxRows('import_items'))->toHaveCount(1)
            ->and(array_unique(array_column([...$first->items, ...$again->items], 'mediaUlid')))->toBe([ipxRows('media')[0]->ulid]);
    });

    it('takes the address as written when the old website has no original', function (int $gone): void {
        ipxOld(['bang.png' => $gone, 'bang-600x1200.png' => ipxPng('1'), 'bang-1200x2400.png' => ipxPng('2')]);

        expect(ipxSaid(ipxImport(['bang-600x1200.png', 'bang-1200x2400.png'], ipxMember())))->toBe(['created', 'created'])
            // that there is no original is asked once
            ->and($this->asked)->toBe(['bang.png', 'bang-600x1200.png', 'bang-1200x2400.png'])
            ->and(array_column(ipxRows('import_items'), 'source_url'))->toBe([IPX_OLD.'bang-600x1200.png', IPX_OLD.'bang-1200x2400.png']);
    })->with([404, 410]);

    it('brings in the original when the first address seen is that of a smaller copy', function (string $small): void {
        ipxOld(['may.png' => ipxPng(), $small => ipxPng('small')]);
        $writer = ipxMember();

        expect(ipxSaid(ipxImport([$small, 'may.png'], $writer)))->toBe(['created', 'skipped already_here'])
            ->and(ipxSaid(ipxImport(['may.png?w=1200', 'may-1024x683.png?ssl=1'], $writer)))->toBe(['skipped already_here', 'skipped already_here'])
            ->and($this->asked)->toBe(['may.png'])
            ->and(ipxRows('media')[0]->hash)->toBe(hash('sha256', ipxPng()))
            ->and(array_column(ipxRows('import_items'), 'source_url'))->toBe([IPX_OLD.'may.png']);
    })->with(['may.png?w=300', 'may.png?resize=300,200&ssl=1', 'may-300x200.png', 'may-300x200.png?w=300']);

    it('takes a copy that only a parameter gives, and says on its row where it came from', function (): void {
        ipxOld(['may.png?w=600' => ipxPng()]);
        $writer = ipxMember();

        expect(ipxSaid(ipxImport(['may.png?w=600'], $writer)))->toBe(['created'])
            ->and(ipxSaid(ipxImport(['may.png?w=300'], $writer)))->toBe(['skipped already_here'])
            ->and($this->asked)->toBe(['may.png', 'may.png?w=600'])
            ->and(array_column(ipxRows('import_items'), 'source_url'))->toBe([IPX_OLD.'may.png?w=600']);
    });

    it('takes the address as written when the old website denies it without its size', function (int $denied, string $written, string $original): void {
        ipxOld([$original => $denied, $written => ipxPng()]);
        $writer = ipxMember();

        expect(ipxSaid(ipxImport([$written], $writer)))->toBe(['created'])
            ->and($this->asked)->toBe([$original, $written])
            ->and(array_column(ipxRows('import_items'), 'source_url'))->toBe([IPX_OLD.$written])
            ->and(ipxSaid(ipxImport([$written], $writer)))->toBe(['skipped already_here'])
            ->and($this->asked)->toHaveCount(2);
    })->with([401, 403])->with([
        'a parameter' => ['may.png?w=300', 'may.png'],
        'a parameter beside a signature' => ['may.png?w=300&s=abc', 'may.png?s=abc'],
        'a name and a parameter' => ['may-300x200.png?w=300', 'may.png'],
    ]);

    it('asks each address once when the old website denies them all', function (): void {
        ipxOld(['may.png' => 403, 'may.png?w=300' => 403, 'may.png?w=600' => 500, 'may-300x200.png' => ipxPng()]);

        // a smaller copy that only its name tells apart is not taken for the original
        $report = ipxImport(['may.png?w=300', 'may.png?w=300', 'may.png?w=600', 'may-300x200.png'], ipxMember());

        expect(array_unique(ipxSaid($report)))->toBe(['failed fetch_failed'])
            ->and($this->asked)->toBe(['may.png', 'may.png?w=300', 'may.png?w=600'])
            ->and(array_column(ipxRows('import_items'), 'source_url'))->toBe([IPX_OLD.'may.png']);
    });

    it('checks the address as written like any other', function (): void {
        $away = Http::response('', 302, ['Location' => 'http://169.254.169.254/x.png']);
        ipxOld(['may.png' => 403, 'may.png?w=300' => fn () => $away, 'http://169.254.169.254/x.png' => ipxPng()]);

        expect(ipxSaid(ipxImport(['may.png?w=300'], ipxMember())))->toBe(['failed fetch_failed'])
            ->and($this->asked)->toBe(['may.png', 'may.png?w=300']);
    });

    it('no longer calls the original failed once the smaller copy came in', function (): void {
        ipxOld(['may.png' => 500, 'may-300x200.png' => ipxPng('small')]);
        $writer = ipxMember();
        expect(ipxSaid(ipxImport(['may-300x200.png'], $writer)))->toBe(['failed fetch_failed']);

        Http::swap(new Factory);
        ipxOld(['may-300x200.png' => ipxPng('small')]);
        expect(ipxSaid(ipxImport(['may-300x200.png'], $writer)))->toBe(['created']);

        [$original, $small] = ipxRows('import_items');
        expect([$original->source_url, $original->status, $original->problem, $original->media_id])->toBe([IPX_OLD.'may.png', 'skipped', null, null])
            ->and([$small->source_url, $small->status, $small->problem])->toBe([IPX_OLD.'may-300x200.png', 'created', null]);
    });

    it('does not take a small copy because the original failed for now', function (): void {
        ipxOld(['may.png' => 500, 'may-300x200.png' => ipxPng('small')]);
        $writer = ipxMember();

        expect(ipxSaid(ipxImport(['may-300x200.png'], $writer)))->toBe(['failed fetch_failed'])
            ->and(ipxRows('media'))->toBe([]);

        $item = ipxRows('import_items')[0];
        expect([$item->status, $item->media_id, $item->problem])->toBe(['failed', null, __('import.picture_fetch_failed')]);
        Http::swap(new Factory);
        ipxOld(['may.png' => ipxPng()]);
        expect(ipxSaid(ipxImport(['may-300x200.png'], $writer)))->toBe(['created'])
            ->and(ipxRows('import_items'))->toHaveCount(1)
            ->and(ipxRows('import_items')[0]->status)->toBe('created');
    });

    it('keeps one file for the same content at two addresses', function (): void {
        ipxOld(['a.png' => ipxPng(), 'b.png' => ipxPng()]);

        $report = ipxImport(['a.png', 'b.png'], ipxMember());

        [$a, $b] = ipxRows('import_items');
        expect(ipxSaid($report))->toBe(['created', 'skipped already_here'])
            ->and($report->items[1]->problem)->toBe(__('import.picture_same_file'))
            ->and(ipxRows('media'))->toHaveCount(1)
            ->and($a->media_id)->toBe($b->media_id);
    });

    it('stores one file when another call brings the same picture in meanwhile', function (): void {
        $writer = ipxMember();
        $other = null;
        ipxOld(['a.png' => function () use ($writer, &$other): string {
            if ($other === null) {
                $other = false;
                $other = ipxImport(['a.png'], $writer);
            }

            return ipxPng();
        }]);

        $report = ipxImport(['a.png'], $writer);

        expect(ipxSaid($other))->toBe(['created'])
            ->and(ipxSaid($report))->toBe(['skipped already_here'])
            ->and(ipxRows('media'))->toHaveCount(1)
            ->and(ipxRows('import_items'))->toHaveCount(1)
            ->and(ipxStored())->toHaveCount(1);
    });
});

describe('a picture no longer in the library', function (): void {
    it('is reported and not brought back when it is in the Trash, by address and by content', function (): void {
        ipxOld(['a.png' => ipxPng(), 'b.png' => ipxPng()]);
        $writer = ipxMember(['media.view', 'media.upload', 'media.delete.any']);
        ipxImport(['a.png'], $writer);
        ipxLose('trash', $writer);

        $report = ipxImport(['a.png', 'b.png'], $writer);
        $file = ipxRows('media');

        expect(ipxSaid($report))->toBe(['failed file_in_trash', 'failed file_in_trash'])
            ->and($report->items[0]->problem)->toBe(__('import.picture_in_trash'))
            ->and(array_column($report->items, 'mediaUlid'))->toBe([$file[0]->ulid, $file[0]->ulid])
            ->and($this->asked)->toBe(['a.png', 'b.png'])
            ->and($file)->toHaveCount(1)
            ->and($file[0]->deleted_at)->not->toBeNull();

        // restored by a person, it is used, with no download
        DB::connection('pgsql_admin')->table('media')->update(['deleted_at' => null]);
        expect(ipxSaid(ipxImport(['a.png', 'b.png'], $writer)))->toBe(['skipped already_here', 'skipped already_here'])
            ->and($this->asked)->toHaveCount(2);
    });

    it('comes in again after it was deleted for good', function (): void {
        ipxOld(['a.png' => ipxPng()]);
        $writer = ipxMember();
        ipxImport(['a.png'], $writer);
        ipxLose('purge', $writer);

        expect(ipxSaid(ipxImport(['a.png'], $writer)))->toBe(['created'])
            ->and(ipxRows('media'))->toHaveCount(1)
            ->and(ipxRows('import_items')[0]->media_id)->toBe(ipxRows('media')[0]->id);
    });

    it('is told without the file\'s ulid to a member who may see it but not restore it', function (array $rights): void {
        ipxOld(['a.png' => ipxPng(), 'b.png' => ipxPng()]);
        $owner = ipxMember();
        ipxImport(['a.png'], $owner);
        ipxLose('trash', $owner);

        // a.png is known by its address, b.png by its content
        $report = ipxImport(['a.png', 'b.png'], ipxMember($rights));

        expect(ipxSaid($report))->toBe(['failed file_in_trash', 'failed file_in_trash'])
            ->and(array_unique(array_column($report->items, 'problem')))->toBe([__('media.err_in_trash')])
            ->and(array_column($report->items, 'mediaUlid'))->toBe([null, null])
            ->and($this->asked)->toBe(['a.png', 'b.png'])
            ->and(ipxRows('media')[0]->deleted_at)->not->toBeNull();
    })->with([
        'a library reader' => [['media.view', 'media.upload']],
        'one who may delete only their own' => [['media.view', 'media.upload', 'media.delete.own']],
    ]);

    it('is told to a member who may not see the library in the words of one still here', function (string $how, array $rights): void {
        ipxOld(['a.png' => ipxPng(), 'b.png' => ipxPng('b')]);
        $owner = ipxMember();
        ipxImport(['a.png', 'b.png'], $owner);
        ipxLose($how, $owner);

        // a.png is gone, b.png is still here
        $report = ipxImport(['a.png', 'b.png'], ipxMember($rights));
        [$gone, $here] = $report->items;

        expect(ipxSaid($report))->toBe(['skipped already_here', 'skipped already_here'])
            ->and($gone->problem)->toBe($here->problem)
            ->and($gone->mediaUlid)->toBeNull()
            ->and($this->asked)->toBe(['a.png', 'b.png']);
    })->with([
        'in the Trash, an uploader only' => ['trash', ['media.upload']],
        'in the Trash, an uploader who may delete' => ['trash', ['media.upload', 'media.delete.any']],
        'deleted, an uploader only' => ['purge', ['media.upload']],
    ]);

    it('gives the same content in the Trash no other answer than one in the library, twice', function (): void {
        ipxOld(['a.png' => ipxPng(), 'b.png' => ipxPng('b'), 'a2.png' => ipxPng(), 'b2.png' => ipxPng('b')]);
        $owner = ipxMember();
        ipxImport(['a.png', 'b.png'], $owner);
        ipxLose('trash', $owner);
        $uploader = ipxMember(['media.upload']);

        foreach ([1, 2] as $time) {
            [$gone, $here] = ipxImport(['a2.png', 'b2.png'], $uploader)->items;
            expect([$gone->outcome, $gone->code, $gone->problem, $gone->mediaUlid])->toBe([$here->outcome, $here->code, $here->problem, $here->mediaUlid]);
        }
        expect($this->asked)->toBe(['a.png', 'b.png', 'a2.png', 'b2.png']);
    });
});

describe('what is refused', function (): void {
    it('goes by the bytes, whatever the address says, and leaves the others', function (string $bytes): void {
        ipxOld(['a.jpg' => $bytes, 'b.png' => ipxPng()]);

        $report = ipxImport(['a.jpg', 'b.png'], ipxMember());

        expect(ipxSaid($report))->toBe(['failed type_refused', 'created'])
            ->and($report->items[0]->problem)->toBe(__('import.picture_type'))
            ->and(ipxStored())->toHaveCount(1);
    })->with([
        'PHP' => ['<?php echo 1;'],
        'SVG' => ['<svg xmlns="http://www.w3.org/2000/svg"><script>x()</script></svg>'],
        'AVIF' => [pack('N', 32).'ftypavif'.pack('N', 0).'avifmif1miafMA1A'.str_repeat("\0", 64)],
        'a page' => ['<!doctype html><title>Trang chủ</title>'],
        'PDF' => ["%PDF-1.4\n%%EOF"],
    ]);

    it('keeps a GIF with script text as a GIF', function (): void {
        ipxOld(['a.php' => 'GIF89a'.pack('vv', 1, 1)."\x00\x00\x00<script>x()</script>;"]);

        expect(ipxSaid(ipxImport(['a.php'], ipxMember())))->toBe(['created']);
        $file = ipxRows('media')[0];
        expect([$file->mime, $file->original_filename])->toBe(['image/gif', 'a.gif'])
            ->and($file->storage_key)->toEndWith('.gif');
    });

    it('says when a file is too large, gone or not to be had', function (): void {
        ipxOld(['to.png' => str_repeat('x', ImportImages::MAX_FILE_BYTES + 1), 'loi.png' => 503, 'rong.png' => '', 'ok.png' => ipxPng()]);

        $report = ipxImport(['to.png', 'mat.png', 'loi.png', 'rong.png', 'ok.png'], ipxMember());

        expect(ipxSaid($report))->toBe(['failed too_large', 'failed not_found', 'failed fetch_failed', 'failed fetch_failed', 'created'])
            ->and(array_column(ipxRows('import_items'), 'status'))->toBe(['failed', 'failed', 'failed', 'failed', 'created'])
            ->and(ipxRows('import_runs')[0]->failed_count)->toBe(4);
    });

    it('never goes to a private address, another port or an address with a user name, by a redirect either', function (string $to, string $code, string $sentence): void {
        $away = Http::response('', 302, ['Location' => $to]);
        ipxOld(['a.png' => fn () => $away, $to => ipxPng()]);

        $report = ipxImport(['a.png', $to], ipxMember());

        expect(array_unique(ipxSaid($report)))->toBe(['failed '.$code])
            ->and($report->items[0]->problem)->toBe(__($sentence))
            ->and($this->asked)->toBe(['a.png'])
            ->and(ipxRows('media'))->toBe([]);
    })->with([
        // answered as a website that cannot be reached: nobody learns which inner names exist
        'loopback' => ['http://127.0.0.1/x.png', 'fetch_failed', 'import.picture_fetch_failed'],
        'metadata' => ['http://169.254.169.254/x.png', 'fetch_failed', 'import.picture_fetch_failed'],
        'a port' => ['https://93.184.216.34:8443/x.png', 'fields_invalid', 'import.picture_address_refused'],
        'http on the port of https' => ['http://93.184.216.34:443/x.png', 'fields_invalid', 'import.picture_address_refused'],
        'a user name' => ['https://a:b@93.184.216.34/x.png', 'fields_invalid', 'import.picture_address_refused'],
    ]);

    it('answers an address that is none, and keeps no row for it', function (string $address): void {
        ipxOld(['b.png' => ipxPng()]);

        $report = ipxImport([$address, 'b.png'], ipxMember());

        expect(ipxSaid($report))->toBe(['failed fields_invalid', 'created'])
            ->and($report->items[0]->problem)->toBe(__('import.picture_address_invalid'))
            ->and($this->asked)->toBe(['b.png'])
            ->and(ipxRows('import_items'))->toHaveCount(1);
    })->with([
        'none' => '', 'a path' => '/wp-content/a.png', 'data' => 'data:image/png;base64,AAAA', 'another scheme' => 'ftp://93.184.216.34/a.png',
        'control characters' => IPX_OLD."a\x00b.png", 'not text' => IPX_OLD."\xff.png", 'too long' => IPX_OLD.str_repeat('a', 2048).'.png',
        'a user name' => 'https://admin@93.184.216.34/a.png',
    ]);

    it('takes a picture whose name holds what no file name may', function (string $name): void {
        Http::fake(['*' => Http::response(ipxPng())]);

        expect(ipxSaid(ipxImport([$name], ipxMember())))->toBe(['created'])
            ->and(ipxRows('media')[0]->original_filename)->toEndWith('.png')->not->toMatch('/[\x00-\x1F]/');
    })->with(['a%00b.png', 'a%0d%0ab.png', '%ff%fe.png', '"><b>x.png', '..%2F..%2Fx.png', 'ảnh nhà máy.png', str_repeat('a', 1500).'.png']);

    it('refuses the call as a whole before anything is asked for', function (): void {
        ipxOld([]);
        $writer = ipxMember();

        expect(fn () => ipxImport(['a.png'], ipxMember(['media.view'])))->toThrow(AuthorizationException::class, __('import.pictures_forbidden'))
            ->and(fn () => ipxImport(['a.png'], ipxMember(site: 2)))->toThrow(AuthorizationException::class)
            ->and(fn () => ipxImport([], $writer))->toThrow(ValidationException::class)
            ->and(fn () => ipxImport(array_fill(0, 21, 'a.png'), $writer))->toThrow(ValidationException::class)
            ->and(fn () => ipxImport(['a.png'], $writer, trial: true))->toThrow(InvalidArgumentException::class);
        DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'suspended']);
        expect(fn () => ipxImport(['a.png'], $writer))->toThrow(SiteNotActive::class)
            ->and($this->asked)->toBe([])
            ->and(ipxRows('import_runs'))->toBe([]);
    });
});

describe('pictures that fail', function (): void {
    it('come last in the next call, so that the others have their turn', function (): void {
        $big = str_repeat('x', ImportImages::MAX_FILE_BYTES + 1);
        ipxOld([...array_fill_keys(['1.png', '2.png', '3.png', '4.png', '5.png', '6.png'], $big), '7.png' => ipxPng('7'), '8.png' => ipxPng('8')]);
        $all = ['1.png', '2.png', '3.png', '4.png', '5.png', '6.png', '7.png', '8.png'];
        $writer = ipxMember();

        $first = ipxImport($all, $writer);
        expect(ipxSaid($first))->toBe([...array_fill(0, 6, 'failed too_large'), 'not_reached not_reached', 'not_reached not_reached'])
            ->and($first->goesOn)->toBeTrue();

        $this->asked = [];
        $second = ipxImport($all, $writer);
        // the answers are in the caller's order
        expect(ipxSaid($second))->toBe([...array_fill(0, 5, 'failed too_large'), 'not_reached not_reached', 'created', 'created'])
            // two came in, so one more call may help
            ->and($second->goesOn)->toBeTrue()
            ->and(array_column($second->items, 'position'))->toBe(range(1, 8))
            ->and(array_column($second->items, 'source'))->toBe(array_map(static fn (string $name): string => IPX_OLD.$name, $all))
            ->and($this->asked)->toBe(['7.png', '8.png', '1.png', '2.png', '3.png', '4.png', '5.png']);

        // and among themselves the one that waited longest is first
        $this->asked = [];
        $third = ipxImport($all, $writer);
        expect($this->asked)->toBe(['6.png', '1.png', '2.png', '3.png', '4.png', '5.png'])
            // no picture is left
            ->and($third->goesOn)->toBeFalse();
    });

    it('come last too when they were brought in once and deleted for good since', function (): void {
        $this->freezeSecond();
        $gone = false;
        $lost = function () use (&$gone): string|int {
            return $gone ? ipxSlow()() : ipxPng((string) count(test()->asked));
        };
        ipxOld(['1.png' => $lost, '2.png' => $lost, '3.png' => ipxPng('3')]);
        $writer = ipxMember();
        ipxImport(['1.png', '2.png'], $writer);
        ipxLose('purge', $writer);
        ipxLose('purge', $writer);
        $gone = true;
        $this->asked = [];

        [$first, $second, $more] = [...ipxFollow(['1.png', '2.png', '3.png'], $writer), null, null];

        expect(ipxSaid($first))->toBe(['failed fetch_failed', 'failed fetch_failed', 'not_reached not_reached'])
            ->and(ipxSaid($second))->toBe(['failed fetch_failed', 'failed fetch_failed', 'created'])
            ->and($more)->toBeNull()
            ->and($this->asked)->toBe(['1.png', '2.png', '3.png', '1.png', '2.png'])
            // still known as brought in once
            ->and(array_column(ipxRows('import_items'), 'status'))->toBe(['created', 'created', 'created'])
            ->and(array_column(ipxRows('import_items'), 'problem'))->toBe([__('import.picture_fetch_failed'), __('import.picture_fetch_failed'), null]);
    });

    it('are not those that were here or in the Trash until they were deleted for good', function (): void {
        ipxOld(['1.png' => ipxPng('1'), '2.png' => ipxPng('2'), '2b.png' => ipxPng('2'), 'mat.png' => 404]);
        $writer = ipxMember(['media.view', 'media.upload', 'media.delete.any']);
        ipxImport(['1.png', '2.png', '2b.png', 'mat.png'], $writer);
        ipxLose('trash', $writer);
        expect(ipxSaid(ipxImport(['1.png', '2.png'], $writer)))->toBe(['failed file_in_trash', 'skipped already_here']);
        DB::connection('pgsql_admin')->table('media')->delete();
        $this->asked = [];

        expect(ipxSaid(ipxImport(['mat.png', '1.png', '2.png', '2b.png'], $writer)))->toBe(['failed not_found', 'created', 'created', 'skipped already_here'])
            ->and($this->asked)->toBe(['1.png', '2.png', '2b.png', 'mat.png']);
    });

    it('are downloaded once in a call, however often they are named', function (): void {
        ipxOld(['to.png' => str_repeat('x', ImportImages::MAX_FILE_BYTES + 1), 'loi.png' => 503, 'ok.png' => ipxPng()]);

        $report = ipxImport(['to.png', 'to.png', 'to-300x200.png', 'loi.png', 'loi.png?w=300', 'mat.png', 'mat.png', 'ok.png'], ipxMember());

        expect(ipxSaid($report))->toBe([
            'failed too_large', 'failed too_large', 'failed too_large', 'failed fetch_failed', 'failed fetch_failed', 'failed not_found', 'failed not_found', 'created',
        ])
            ->and($this->asked)->toBe(['to.png', 'loi.png', 'mat.png', 'ok.png'])
            ->and($report->items[2]->itemUlid)->toBe($report->items[0]->itemUlid)
            ->and(ipxRows('import_items'))->toHaveCount(4);
    });

    it('have the time of one picture for every address together', function (int $status, string $written): void {
        ipxOld(['may.png' => function () use ($status): int {
            usleep(1_200_000);

            return $status;
        }, $written => ipxPng()]);

        expect(ipxSaid(ipxImport([$written], ipxMember())))->toBe(['created'])
            ->and($this->seconds)->toHaveCount(2)
            ->and($this->seconds[0])->toBeGreaterThan(9)->toBeLessThanOrEqual(ImportImages::SECONDS)
            ->and($this->seconds[1])->toBeGreaterThan(5)->toBeLessThanOrEqual(ImportImages::SECONDS - 1.2);
    })->with([[404, 'may-300x200.png'], [403, 'may.png?w=300']]);

    it('leave no file record when the storage did not keep the file', function (): void {
        ipxOld(['a.png' => ipxPng(), 'b.png' => ipxPng('b')]);
        $disk = Storage::disk('r2');
        $kept = false;
        $failing = Mockery::mock($disk);
        $failing->shouldReceive('put')->andReturnUsing(function (mixed ...$file) use ($disk, &$kept): bool {
            return $kept ? $disk->put(...$file) : ! ($kept = true);
        });
        Storage::set('r2', $failing);

        $report = ipxImport(['a.png', 'a.png?ver=2', 'b.png'], ipxMember());

        [$a, $b] = ipxRows('import_items');
        expect(ipxSaid($report))->toBe(['failed fault', 'failed fault', 'created'])
            ->and($this->asked)->toBe(['a.png', 'b.png'])
            ->and([$a->status, $a->problem, $a->media_id, $b->status])->toBe(['failed', __('import.fault'), null, 'created'])
            ->and(array_column(ipxRows('media'), 'id'))->toBe([$b->media_id])
            ->and($disk->allFiles())->toBe([ipxRows('media')[0]->storage_key]);
        ipxEnded(1, 0, 2, 0);
    });
});

describe('whether to send the same call again', function (): void {
    it('is answered no once every picture had its turn, though some fail every time', function (): void {
        ipxOld(['1.png' => ipxSlow(), '2.png' => ipxSlow(), '3.png' => ipxSlow()]);

        $reports = ipxFollow(['1.png', '2.png', '3.png'], ipxMember());

        expect($reports)->toHaveCount(2)
            ->and(ipxSaid($reports[0]))->toBe(['failed fetch_failed', 'failed fetch_failed', 'not_reached not_reached'])
            ->and(ipxLeft($reports[0]))->toBe([__('import.not_reached')])
            ->and(ipxSaid($reports[1]))->toBe(['failed fetch_failed', 'not_reached not_reached', 'failed fetch_failed'])
            ->and(ipxLeft($reports[1]))->toBe([__('import.picture_not_reached')])
            ->and($this->asked)->toBe(['1.png', '2.png', '3.png', '1.png']);
    });

    it('brings a large batch in whole, past those that never answer', function (int $slow, int $calls): void {
        $lost = array_map(static fn (int $n): string => 'mat'.$n.'.png', $slow === 0 ? [] : range(1, $slow));
        $good = array_map(static fn (int $n): string => $n.'.png', range(1, ImportImages::MAX_ITEMS - $slow));
        ipxOld([...array_fill_keys($lost, ipxSlow()), ...array_combine($good, array_map(static fn (string $name): Closure => ipxSlow(ipxPng($name), 5), $good))]);

        $reports = ipxFollow([...$lost, ...$good], ipxMember());

        expect($reports)->toHaveCount($calls)
            ->and(ipxRows('media'))->toHaveCount(count($good))
            ->and(array_slice(ipxSaid($reports[$calls - 1]), $slow))->not->toContain('not_reached not_reached');
    })->with(['none' => [0, 5], 'three' => [3, 7]]);

    it('brings a batch in whole though every picture failed before', function (): void {
        $names = array_map(static fn (int $n): string => $n.'.png', range(1, ImportImages::MAX_ITEMS));
        $writer = ipxMember();
        $isDown = true;
        ipxOld(array_combine($names, array_map(static function (string $name) use (&$isDown): Closure {
            return static function () use (&$isDown, $name): string|int {
                return $isDown ? 503 : ipxSlow(ipxPng($name), 5)();
            };
        }, $names)));
        $down = ipxImport($names, $writer);
        $isDown = false;

        $reports = ipxFollow($names, $writer);

        expect(array_unique(ipxSaid($down)))->toBe(['failed fetch_failed'])
            ->and($down->goesOn)->toBeFalse()
            ->and($reports)->toHaveCount(5)
            ->and(ipxLeft($reports[0]))->toBe([__('import.not_reached')])
            ->and(ipxRows('media'))->toHaveCount(ImportImages::MAX_ITEMS)
            ->and($reports[4]->goesOn)->toBeFalse();
    });

    it('is answered yes when the share ran out, until the last large picture is in', function (): void {
        $names = ['1.png', '2.png', '3.png', '4.png', '5.png', '6.png', '7.png'];
        ipxOld(array_combine($names, array_map(static fn (string $name): Closure => fn (): string => ipxPng(str_repeat('x', 9 * 1024 * 1024).$name), $names)));

        $reports = ipxFollow($names, ipxMember());

        expect($reports)->toHaveCount(2)
            ->and(ipxSaid($reports[0]))->toBe([...array_fill(0, 6, 'created'), 'not_reached not_reached'])
            ->and(ipxSaid($reports[1]))->toBe([...array_fill(0, 6, 'skipped already_here'), 'created']);
    });

    it('is answered no when only another name of a picture that failed is left', function (): void {
        ipxOld(['1.png' => ipxSlow(), '2.png' => ipxSlow()]);

        $reports = ipxFollow(['1.png', '2.png', '1-300x200.png'], ipxMember());

        expect($reports)->toHaveCount(1)
            ->and(ipxSaid($reports[0]))->toBe(['failed fetch_failed', 'failed fetch_failed', 'not_reached not_reached']);
    });

    it('is answered no when the call got nowhere', function (): void {
        Exceptions::fake();
        ipxOld(['a.png' => ipxSlow(), 'b.png' => ipxSlow(), 'c.png' => ipxPng()]);
        $writer = ipxMember();
        $this->freezeSecond();
        $late = ipxImport(['c.png'], $writer, stopAt: now());

        // no failure can be written down, so the next call would not know of any
        DB::listen(fn (QueryExecuted $query) => str_contains($query->sql, 'insert into "import_items"') ? throw new RuntimeException('hỏng khi ghi') : null);
        $reports = ipxFollow(['a.png', 'b.png', 'c.png'], $writer);

        expect(ipxSaid($late))->toBe(['not_reached not_reached'])
            ->and($late->goesOn)->toBeFalse()
            ->and(ipxLeft($late))->toBe([__('import.picture_not_reached')])
            ->and($reports)->toHaveCount(1)
            ->and(ipxSaid($reports[0]))->toBe(['failed fault', 'failed fault', 'not_reached not_reached'])
            ->and(ipxRows('import_items'))->toBe([]);
    });

    it('is answered no when nothing is left', function (): void {
        ipxOld(['a.png' => ipxPng()]);

        expect(ipxImport(['a.png', 'mat.png'], ipxMember())->goesOn)->toBeFalse();
    });
});

describe('what ends a call', function (): void {
    it('downloads nothing when what is here could not be read', function (Closure $then): void {
        Exceptions::fake();
        ipxOld(['a.png' => ipxPng(), 'b.png' => ipxPng('b')]);
        $writer = ipxMember();
        ipxWhenRun('as key_hex', $then);

        $report = ipxImport(['a.png', 'b.png'], $writer);
        expect(ipxSaid($report))->toBe(['not_reached not_reached', 'not_reached not_reached'])
            ->and($report->goesOn)->toBeFalse()
            ->and(ipxLeft($report))->toBe([__('import.picture_not_reached')])
            ->and($this->asked)->toBe([])
            ->and(ipxRows('import_items'))->toBe([]);
        ipxEnded(0, 0, 0, 2);
        Exceptions::assertReportedCount(1);
        // the fault gone, a later call brings them in
        expect(ipxSaid(ipxImport(['a.png', 'b.png'], $writer)))->toBe(['created', 'created']);
    })->with([
        'a fault' => [fn () => throw new RuntimeException('hỏng khi đọc')],
        'a lost connection' => [fn () => ipxDropConnection()],
    ]);

    it('tells and writes nothing for a member who lost the right before the pictures were looked up', function (): void {
        ipxOld(['a.png' => ipxPng()]);
        $writer = ipxMember();
        $first = ipxImport(['a.png'], $writer);
        Event::listen('eloquent.created: '.ImportRun::class, fn () => ipxTakeRights($writer));

        $report = ipxImport(['a.png', 'b.png'], $writer);

        expect(ipxSaid($first))->toBe(['created'])
            ->and(ipxSaid($report))->toBe(['failed forbidden', 'not_reached not_reached'])
            ->and($report->items[0]->problem)->toBe(__('import.pictures_forbidden'))
            ->and([$report->items[0]->itemUlid, $report->items[0]->mediaUlid])->toBe([null, null])
            ->and($this->asked)->toBe(['a.png'])
            ->and(ipxRows('import_items'))->toHaveCount(1)
            ->and(ipxRows('import_items')[0]->last_run_id)->toBe(ipxRows('import_runs')[0]->id);
    });

    it('ends when the right, the website or the connection is gone after a fault', function (Closure $gone, array $said, array $ended): void {
        Exceptions::fake();
        ipxOld(['a.png' => ipxPng(), 'b.png' => ipxPng('b')]);
        $writer = ipxMember();
        ipxFaultThen(fn () => $gone($writer));

        $report = ipxImport(['a.png', 'b.png'], $writer);
        expect(ipxSaid($report))->toBe($said)
            ->and($report->goesOn)->toBeFalse()
            ->and($this->asked)->toBe(['a.png'])
            ->and(ipxRows('import_items'))->toBe([])
            ->and(ipxRows('media'))->toBe([])
            ->and(ipxStored())->toBe([]);
        ipxEnded(...$ended);
    })->with([
        'the right' => [fn (User $writer) => ipxTakeRights($writer), ['failed forbidden', 'not_reached not_reached'], [0, 0, 1, 1]],
        'the website' => [
            fn () => DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'suspended']),
            ['not_reached website_closed', 'not_reached website_closed'], [0, 0, 0, 2],
        ],
        'the connection' => [
            fn () => ipxWhenRun('insert into "import_items"', ipxDropConnection(...)), ['failed connection_lost', 'not_reached not_reached'], [0, 0, 1, 1],
        ],
    ]);

    it('stores nothing for a member who lost the right during the download', function (): void {
        $writer = ipxMember();
        ipxOld(['a.png' => ipxPng(), 'b.png' => function () use ($writer): string {
            ipxTakeRights($writer);

            return ipxPng('b');
        }]);

        expect(ipxSaid(ipxImport(['a.png', 'b.png', 'c.png'], $writer)))->toBe(['created', 'failed forbidden', 'not_reached not_reached'])
            ->and($this->asked)->toBe(['a.png', 'b.png'])
            ->and(ipxRows('import_items'))->toHaveCount(1)
            ->and(ipxStored())->toHaveCount(1);
    });

    it('removes the copy a killed process left, and none that may still be in use', function (): void {
        ipxOld(['a.png' => ipxPng()]);
        $old = (string) tempnam(sys_get_temp_dir(), 'import-picture-');
        $new = (string) tempnam(sys_get_temp_dir(), 'import-picture-');
        touch($old, time() - 3700);

        ipxImport(['a.png'], ipxMember());

        $kept = array_map(is_file(...), [$old, $new]);
        @unlink($new);
        expect($kept)->toBe([false, true]);
    });

    it('stores nothing on a website closed during the download', function (): void {
        ipxOld(['a.png' => function (): string {
            DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'suspended']);

            return ipxPng();
        }]);

        expect(ipxSaid(ipxImport(['a.png', 'b.png'], ipxMember())))->toBe(['not_reached website_closed', 'not_reached website_closed'])
            ->and($this->asked)->toBe(['a.png'])
            ->and(ipxStored())->toBe([]);
    });

    it('stops at the picture there is no room for, and keeps no copy of it', function (): void {
        ipxOld(['a.png' => ipxPng(), 'to.png' => ipxPng(str_repeat('x', 1024 * 1024)), 'c.png' => ipxPng('c')]);

        ipxRoom(1, function (): void {
            $report = ipxImport(['a.png', 'to.png', 'c.png', 'a.png'], ipxMember());

            // more room comes first
            expect($report->goesOn)->toBeFalse()
                ->and(ipxSaid($report))->toBe(['created', 'failed storage_full', 'not_reached not_reached', 'skipped already_here'])
                // the file is 70 bytes over 1 MB, and a.png took 70 of the 1 MB there is
                ->and($report->items[1]->problem)->toBe(__('import.storage_left', ['size' => Bytes::size(11 * 104858), 'left' => Bytes::size(1023 * 1024)]))
                ->and($this->asked)->toBe(['a.png', 'to.png'])
                ->and(ipxRows('media'))->toHaveCount(1)
                ->and(ipxStored())->toHaveCount(1);
        });
    });

    it('downloads nothing for a website that is full already', function (): void {
        ipxOld(['a.png' => ipxPng()]);

        ipxRoom(0, function (): void {
            $report = ipxImport(['a.png', 'b.png'], ipxMember());

            expect(ipxSaid($report))->toBe(['failed storage_full', 'not_reached not_reached'])
                ->and($report->items[0]->problem)->toBe(__('import.storage_full'))
                ->and($this->asked)->toBe([]);
        });
    });

    it('begins no picture once the time is up, and still tells which are here', function (): void {
        $this->freezeSecond();
        ipxOld(['a.png' => function (): string {
            test()->travel(5)->seconds();

            return ipxPng();
        }, 'b.png' => ipxPng('b')]);
        $writer = ipxMember();

        expect(ipxSaid(ipxImport(['a.png', 'b.png', 'a.png'], $writer, stopAt: now()->addSeconds(5))))
            ->toBe(['created', 'not_reached not_reached', 'skipped already_here'])
            ->and(ipxSaid(ipxImport(['a.png', 'b.png'], $writer)))->toBe(['skipped already_here', 'created']);
    });

    it('downloads no more than its share, counting what was refused', function (): void {
        $big = str_repeat('x', ImportImages::MAX_FILE_BYTES + 1);
        ipxOld(array_fill_keys(['1.png', '2.png', '3.png', '4.png', '5.png', '6.png', '7.png'], $big));

        $report = ipxImport(['1.png', '2.png', '3.png', '4.png', '5.png', '6.png', '7.png'], ipxMember());

        expect(ipxSaid($report))->toBe([...array_fill(0, 6, 'failed too_large'), 'not_reached not_reached'])
            ->and($this->asked)->toHaveCount(6);
    });

    it('counts what was downloaded though it could not be kept on disk', function (): void {
        Exceptions::fake();
        $names = ['1.png', '2.png', '3.png', '4.png', '5.png', '6.png', '7.png'];
        ipxOld(array_fill_keys($names, ipxPng(str_repeat('x', 9 * 1024 * 1024))));
        app()->instance('test.disk-full', true);

        expect(ipxSaid(ipxImport($names, ipxMember())))->toBe([...array_fill(0, 6, 'failed fault'), 'not_reached not_reached'])
            ->and($this->asked)->toHaveCount(6)
            ->and(ipxRows('media'))->toBe([])
            ->and(array_unique(array_column(ipxRows('import_items'), 'status')))->toBe(['failed']);
        Exceptions::assertReportedCount(6);
    });

    it('counts both downloads of a picture, and begins no second one past the share', function (): void {
        $written = array_map(static fn (int $n): string => $n.'.png?w=300', range(1, 6));
        ipxOld(array_merge(...array_map(static fn (string $name): array => [
            explode('?', $name)[0] => fn () => Http::response(str_repeat('x', 6 * 1024 * 1024), 403),
            $name => ipxPng(str_repeat('x', 6 * 1024 * 1024).$name),
        ], $written)));
        $writer = ipxMember();

        $first = ipxImport($written, $writer);

        // four pictures of 12 MB, then the refusal of the fifth: the file itself could be 10 MB more
        expect(ipxSaid($first))->toBe([...array_fill(0, 4, 'created'), 'not_reached not_reached', 'not_reached not_reached'])
            ->and($this->asked)->toHaveCount(9)
            ->and($first->goesOn)->toBeTrue()
            ->and(ipxSaid(ipxImport($written, $writer)))->toBe([...array_fill(0, 4, 'skipped already_here'), 'created', 'created']);
    });

    it('undoes a picture whose row could not be written, logs no address, and goes on', function (): void {
        Exceptions::fake();
        ipxOld(['bi-mat.png' => ipxPng(), 'b.png' => ipxPng('b')]);
        $broken = false;
        DB::listen(function ($query) use (&$broken): void {
            if (! $broken && str_contains((string) $query->sql, 'update import_items i set') && str_contains((string) json_encode($query->bindings), 'bi-mat')) {
                $broken = true;
                throw new RuntimeException('hỏng ở bi-mat.png');
            }
        });

        $report = ipxImport(['bi-mat.png', 'b.png'], ipxMember());

        [$first, $second] = ipxRows('import_items');
        expect(ipxSaid($report))->toBe(['failed fault', 'created'])
            ->and([$first->status, $first->media_id, $second->status])->toBe(['failed', null, 'created'])
            ->and(ipxRows('media'))->toHaveCount(1)
            ->and(ipxStored())->toBe([ipxRows('media')[0]->storage_key]);
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (ImportFault $e): bool => ! str_contains($e->getMessage().json_encode($e->context()), 'bi-mat'));
    });
});

it('never finds another website\'s picture', function (): void {
    ipxOld(['a.png' => ipxPng()]);
    $there = ipxImport(['a.png'], ipxMember(site: 2), site: 2);

    $of = static fn (int $site): array => app(Tenancy::class)->enter($site, fn (): array => app(LocalPictures::class)->of([IPX_OLD.'a.png']));
    expect($of(1))->toBe([])
        ->and($of(2))->toHaveCount(1);

    $here = ipxImport(['a.png'], ipxMember());
    expect(ipxSaid($here))->toBe(['created'])
        ->and($here->items[0]->mediaUlid)->not->toBe($there->items[0]->mediaUlid)
        ->and($this->asked)->toHaveCount(2)
        ->and($of(1))->not->toBe($of(2));
});

it('finds the library\'s address of any size of the old ones, by one query', function (): void {
    ipxOld(['a.png' => ipxPng(), 'b.png' => ipxPng('b'), 'thung-rac.png' => ipxPng('c')]);
    $writer = ipxMember();
    ipxImport(['a-300x200.png', 'b.png', 'thung-rac.png'], $writer);
    ipxLose('trash', $writer, 2);

    app(Tenancy::class)->enter(1, function (): void {
        $old = ['x' => IPX_OLD.'a-1024x683.png?w=9', 'y' => '//93.184.216.34/wp-content/uploads/b.png', 'gone' => IPX_OLD.'thung-rac.png', 'none' => IPX_OLD.'c.png', 'bad' => 'a.png'];
        $found = [];
        $queries = countQueries(function () use ($old, &$found): void {
            $found = app(LocalPictures::class)->of($old);
        });
        $files = Media::query()->orderBy('id')->get();
        $stored = app(EntryProseBody::class)->forStorage('<p><img src="'.e($found['x']).'" alt="Máy"></p>');

        expect($queries)->toBe(1)
            ->and($found)->toBe(['x' => 'https://img.example.net/'.$files[0]->storage_key, 'y' => 'https://img.example.net/'.$files[1]->storage_key])
            ->and($stored['foreign'])->toBe(0)
            ->and($stored['html'])->toContain('data-media-id="'.$files[0]->id.'"')->toContain('alt="Máy"')
            ->and(app(LocalPictures::class)->of([]))->toBe([]);
    });
});

it('asks the database a fixed number of things per picture, and none for one that is here', function (): void {
    $names = static fn (string $set, int $count): array => array_map(static fn (int $n): string => $set.$n.'.png', range(1, $count));
    Http::fake(fn (Request $request) => Http::response(ipxPng($request->url())));
    $writer = ipxMember();
    ipxImport(['khoi-dong.png'], $writer);

    $count = static fn (string $set, int $many): int => countQueries(fn () => ipxImport($names($set, $many), $writer));
    $two = $count('a', 2);
    $twenty = $count('b', 20);
    $againTwo = $count('a', 2);
    $againTwenty = $count('b', 20);

    // the address of a smaller copy: the row of that copy is looked at too
    $sized = static fn (string $set, int $many): int => countQueries(fn () => ipxImport(array_map(
        static fn (string $name): string => str_replace('.png', '-300x200.png', $name), $names($set, $many)), $writer));
    $sizedTwo = $sized('c', 2);
    $sizedTwenty = $sized('d', 20);

    expect(($twenty - $two) / 18)->toBe(18)
        ->and(($sizedTwenty - $sizedTwo) / 18)->toBe(19)
        ->and($againTwenty)->toBe($againTwo);
});
