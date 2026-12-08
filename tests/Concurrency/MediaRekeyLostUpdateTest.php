<?php

use App\Modules\Cms\Models\Entry;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Support\MediaKey;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
 * media:rekey-site used to read a post's meta and write it back with the new key, under a row lock, so
 * a save racing it was not lost. Content names a file by its row now and the run writes no content row
 * at all, so a save that lands in the middle of a run never waits for it and is never overwritten.
 *
 * Staged on two real connections, like the other lock tests here: the rival save runs on pgsql_admin
 * with a short lock_timeout, from inside the run, right after the run moved the post's file (its
 * transaction still open), and again while it counts what names an old key.
 */

const REKEY_RACE_KEY = 'cu-race/library/hero-ab12cd.jpg';

beforeEach(function (): void {
    seedTenancy();
    Storage::fake(MediaKey::disk());
    DB::connection('pgsql_admin')->table('reserved_site_codes')->insert(['code' => 'cu-race', 'reason' => 'legacy_key', 'site_id' => 1]);
});

/** The rival save: sets the post's subtitle, as another editor's request would. False when the row stayed locked. */
function rekeyRivalSave(int $entryId, string $subtitle): bool
{
    $admin = DB::connection('pgsql_admin');

    try {
        $admin->transaction(function () use ($admin, $entryId, $subtitle): void {
            $admin->statement("SET LOCAL lock_timeout = '500ms'");
            $admin->update("update entries set meta = meta || jsonb_build_object('subtitle', ?::text) where id = ?", [$subtitle, $entryId]);
        });
    } catch (QueryException $e) {
        if (($e->errorInfo[0] ?? null) === '55P03') {   // lock_not_available
            return false;
        }

        throw $e;
    }

    return true;
}

it('holds no lock on a post while it runs, and a save in the middle of a run is kept whole', function (string $moment): void {
    Storage::disk(MediaKey::disk())->put(REKEY_RACE_KEY, 'bytes');
    $media = app(Tenancy::class)->enter(1, fn () => Media::query()->create([
        'collection' => 'library', 'slug' => 'hero', 'hash' => hash('sha256', REKEY_RACE_KEY),
        'storage_key' => REKEY_RACE_KEY, 'disk' => 'r2', 'mime' => 'image/jpeg', 'size' => 5,
    ]));
    $post = app(Tenancy::class)->enter(1, fn (): Entry => Entry::query()->create(['type' => 'post', 'status' => 'draft', 'cover_media_id' => $media->id, 'meta' => ['note' => 'giữ']]));

    $rivalFirst = null;
    DB::listen(function (QueryExecuted $query) use (&$rivalFirst, $post, $moment): void {
        $sql = strtolower($query->sql);
        if ($rivalFirst !== null || $query->connectionName === 'pgsql_admin' || ! str_contains($sql, $moment)) {
            return;
        }
        $rivalFirst = false;   // set before running it, so the rival's own queries never re-enter
        $rivalFirst = rekeyRivalSave($post->id, 'Mới');
    });

    $exit = Artisan::call('media:rekey-site', ['site' => '1', '--apply' => true]);

    expect($exit)->toBe(0, Artisan::output())
        ->and($rivalFirst)->toBeTrue();   // the rival did race the run, and no lock held it back
    $fresh = app(Tenancy::class)->enter(1, fn (): Entry => Entry::query()->findOrFail($post->id));
    expect($fresh->meta)->toEqual(['note' => 'giữ', 'subtitle' => 'Mới'])
        ->and($fresh->cover_media_id)->toBe($media->id)
        ->and(app(Tenancy::class)->enter(1, fn (): string => Media::query()->findOrFail($media->id)->storage_key))->toBe(siteCode(1).'/hero-ab12cd.jpg');
})->with(['after the key moved' => 'update media as m set storage_key', 'while it counts' => 'meta::text as doc from entries']);
