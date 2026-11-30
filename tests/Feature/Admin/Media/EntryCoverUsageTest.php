<?php

use App\Modules\Admin\Livewire\Media\Library;
use App\Modules\Admin\Support\MediaUsageLocator;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Support\EntryCoverUsage;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Models\Mediable;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * An entry's featured picture is the row entries.cover_media_id names (these tests used to name it by
 * its storage key in entries.meta, which no reader follows now). Its "in use" row (mediables, collection `cover`) is written with every save of the
 * entry, so the library counts it on the tile, filters it and lists it in the drawer from that row
 * alone, the same answer in all three, and never reads the entries' meta to do it.
 */

beforeEach(fn () => seedTenancy());

function coverMedia(string $slug, int $site = 1): Media
{
    return app(Tenancy::class)->enter($site, fn (): Media => Media::query()->create([
        'collection' => 'library', 'slug' => $slug, 'hash' => hash('sha256', $site.$slug),
        'storage_key' => "s{$site}/library/{$slug}-abcdef123456.png", 'disk' => 'r2',
        'mime' => 'image/png', 'size' => 1024,
    ]));
}

/** @return list<int> the media ids of the entry's cover rows */
function coverRows(Entry $entry): array
{
    return array_map('intval', Mediable::query()->where('mediable_type', 'entry')->where('mediable_id', $entry->id)
        ->where('collection', EntryCoverUsage::COLLECTION)->orderBy('media_id')->pluck('media_id')->all());
}

it('writes the featured picture’s row with the entry, swaps it with the picture and drops it with it', function (): void {
    $a = coverMedia('a');
    $b = coverMedia('b');
    $theirs = coverMedia('theirs', 2);

    app(Tenancy::class)->enter(1, function () use ($a, $b, $theirs): void {
        $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'cover_media_id' => $a->id, 'meta' => []]);
        expect(coverRows($entry))->toBe([$a->id]);

        $entry->update(['cover_media_id' => $b->id, 'meta' => ['display_date' => '2026-11-25']]);
        expect(coverRows($entry))->toBe([$b->id]);

        // another meta key changes, the picture does not: no statement on mediables
        DB::flushQueryLog();
        DB::enableQueryLog();
        $entry->update(['meta' => ['display_date' => '2026-11-26']]);
        $sql = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();
        expect(implode(' ', $sql))->not->toContain('mediables');

        $entry->update(['cover_media_id' => null]);
        expect(coverRows($entry))->toBe([]);

        // what meta holds writes no row: a key (this site's or another's), a glyph, an outside address
        foreach ([$a->storage_key, $theirs->storage_key, 'shield', 'https://cdn.example.test/a.jpg'] as $value) {
            $entry->update(['meta' => ['image_url' => $value]]);
            expect(coverRows($entry))->toBe([]);
        }
    });
});

it('counts a post’s featured picture on its tile, in the filter and in the drawer alike, never reading the entries’ meta', function (): void {
    $cover = coverMedia('cover');
    $unused = coverMedia('unused');

    app(Tenancy::class)->enter(1, function () use ($cover, $unused): void {
        Entry::query()->create(['type' => 'post', 'status' => 'published', 'cover_media_id' => $cover->id, 'meta' => []]);
        $locator = app(MediaUsageLocator::class);
        $files = Media::query()->whereIn('id', [$cover->id, $unused->id])->orderBy('id')->get();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $counts = $locator->countsFor($files);
        $used = Media::query()->whereIn('id', [$cover->id, $unused->id]);
        $locator->constrain($used, true, liveOwners: true);
        $usedIds = $used->pluck('id')->all();
        $sql = strtolower(implode(' ', array_column(DB::getQueryLog(), 'query')));
        DB::disableQueryLog();

        expect(collect($counts)->sortKeys()->all())->toBe([$cover->id => 1, $unused->id => 0])
            ->and($usedIds)->toBe([$cover->id])
            ->and($sql)->not->toContain('image_url')
            ->and(collect($locator->usagesFor($cover, 'vi'))->pluck('role')->all())->toBe(['cover']);
    });
});

it('says «Chưa dùng» for the picture of a post in the Trash, keeps it from deletion, and forgets it with the post', function (): void {
    $cover = coverMedia('cover');

    app(Tenancy::class)->enter(1, function () use ($cover): void {
        $post = Entry::query()->create(['type' => 'post', 'status' => 'published', 'cover_media_id' => $cover->id, 'meta' => []]);
        $post->delete();
        $locator = app(MediaUsageLocator::class);

        expect($locator->countsFor(Media::query()->whereKey($cover->id)->get()))->toBe([$cover->id => 0])
            ->and($locator->usagesFor($cover, 'vi'))->toBe([]);
        $kept = Media::query()->whereKey($cover->id);
        $locator->constrain($kept, false);
        expect($kept->exists())->toBeFalse(); // who may send a file to the Trash still reads it as used

        $post->forceDelete();
        expect(coverRows($post))->toBe([]);
    });
});

it('rebuilds the featured pictures’ rows of content written past the model, and drops the rows of entries gone', function (): void {
    $cover = coverMedia('cover');

    [$quiet, $gone] = app(Tenancy::class)->enter(1, function () use ($cover): array {
        $quiet = Entry::query()->create(['type' => 'post', 'status' => 'published', 'meta' => []]);
        Entry::query()->whereKey($quiet->id)->update(['cover_media_id' => $cover->id]);
        $gone = Entry::query()->create(['type' => 'post', 'status' => 'published', 'meta' => []]);
        Mediable::query()->create(['media_id' => $cover->id, 'mediable_type' => 'entry', 'mediable_id' => $gone->id, 'collection' => EntryCoverUsage::COLLECTION]);
        Entry::query()->whereKey($gone->id)->forceDelete(); // past the model: no observer

        expect(coverRows($quiet))->toBe([])->and(coverRows($gone))->toBe([$cover->id]);

        return [$quiet, $gone];
    });

    $this->artisan('media:reconcile-content-usage')->assertSuccessful();

    app(Tenancy::class)->enter(1, function () use ($quiet, $gone, $cover): void {
        expect(coverRows($quiet))->toBe([$cover->id])->and(coverRows($gone))->toBe([]);
    });
});

/** @return list<int> the ids of every cover row of site 1, to tell a kept row from a rewritten one */
function coverRowIds(): array
{
    return array_map('intval', DB::connection('pgsql_admin')->table('mediables')->where('site_id', 1)
        ->where('collection', EntryCoverUsage::COLLECTION)->orderBy('id')->pluck('id')->all());
}

it('rebuilds the cover rows of posts in the Trash too, idempotently, and the Trash question then calls their picture used', function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    Storage::fake('r2');
    app()->setLocale('vi');

    $cover = coverMedia('cover');
    $other = coverMedia('other');
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['media.view', 'media.upload', 'media.delete.any']));

    [$trashed, $live] = app(Tenancy::class)->enter(1, function () use ($cover, $other): array {
        // a post that sat in the Trash before the cover rows existed: written past the model
        $trashed = Entry::query()->create(['type' => 'post', 'status' => 'published', 'meta' => []]);
        Entry::query()->whereKey($trashed->id)->update(['cover_media_id' => $cover->id, 'deleted_at' => now()]);
        $live = Entry::query()->create(['type' => 'post', 'status' => 'published', 'cover_media_id' => $cover->id, 'meta' => []]);
        // drift on the live post: a stale row naming another file and a purged file's NULL row
        Mediable::query()->where('mediable_id', $live->id)->where('collection', EntryCoverUsage::COLLECTION)->delete();
        foreach ([$other->id, null] as $media) {
            DB::table('mediables')->insert(['media_id' => $media, 'mediable_type' => 'entry', 'mediable_id' => $live->id,
                'site_id' => 1, 'collection' => EntryCoverUsage::COLLECTION, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }

        return [$trashed, $live];
    });

    $this->artisan('media:reconcile-content-usage')->assertSuccessful();
    $after = coverRowIds();
    app(Tenancy::class)->enter(1, function () use ($trashed, $live, $cover): void {
        expect(coverRows($trashed))->toBe([$cover->id])->and(coverRows($live))->toBe([$cover->id]);
    });

    // a second run changes nothing: the same rows, none rewritten
    $this->artisan('media:reconcile-content-usage')->assertSuccessful();
    expect(coverRowIds())->toBe($after)->and($after)->toHaveCount(2);

    app(Tenancy::class)->enter(1, function () use ($user, $cover, $live): void {
        $live->forceDelete(); // only the post in the Trash uses the picture now

        Livewire::actingAs($user)->test(Library::class)
            ->call('openDetail', $cover->ulid)
            ->call('trashDetail')
            ->assertSet('askTrashOpen', true);

        // without its row the Trash question still reads the trashed post's cover
        Mediable::query()->where('collection', EntryCoverUsage::COLLECTION)->delete();
        $used = Media::query()->whereKey($cover->id);
        app(MediaUsageLocator::class)->constrain($used, true);
        expect($used->exists())->toBeTrue();
    });
});

it('keeps the cover row of a post back from the Trash, and makes it match a picture changed while it was there', function (): void {
    $a = coverMedia('a');
    $b = coverMedia('b');

    app(Tenancy::class)->enter(1, function () use ($a, $b): void {
        $post = Entry::query()->create(['type' => 'post', 'status' => 'published', 'cover_media_id' => $a->id, 'meta' => []]);
        $post->delete();
        expect(coverRows($post))->toBe([$a->id]);
        $post->restore();
        expect(coverRows($post))->toBe([$a->id]);

        $post->delete();
        Entry::withTrashed()->whereKey($post->id)->update(['cover_media_id' => $b->id]); // past the model
        $post = Entry::withTrashed()->findOrFail($post->id);
        $post->restore();
        expect(coverRows($post))->toBe([$b->id]);
    });
});

it('never undoes a cover change that commits while the rebuild runs', function (): void {
    $a = coverMedia('a');
    $b = coverMedia('b');

    $post = app(Tenancy::class)->enter(1, fn (): Entry => Entry::query()->create(['type' => 'post', 'status' => 'published', 'cover_media_id' => $a->id, 'meta' => []]));

    // between the rebuild's INSERT and its DELETE another session saves the post with picture B
    // and commits, its rows swapped as the observer swaps them
    $fired = false;
    DB::listen(function (QueryExecuted $query) use (&$fired, $post, $a, $b): void {
        if ($fired || $query->connectionName === 'pgsql_admin' || ! str_contains($query->sql, 'INSERT INTO mediables')) {
            return;
        }
        $fired = true;
        $other = DB::connection('pgsql_admin');
        $other->table('entries')->where('id', $post->id)->update(['cover_media_id' => $b->id]);
        $other->table('mediables')->where('mediable_id', $post->id)->where('collection', EntryCoverUsage::COLLECTION)->where('media_id', $a->id)->delete();
        $other->table('mediables')->insert(['media_id' => $b->id, 'mediable_type' => 'entry', 'mediable_id' => $post->id,
            'site_id' => 1, 'collection' => EntryCoverUsage::COLLECTION, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    });

    app(Tenancy::class)->enter(1, fn () => EntryCoverUsage::reconcileSite(1));

    expect($fired)->toBeTrue();
    app(Tenancy::class)->enter(1, fn () => expect(coverRows($post))->toBe([$b->id]));
});

// A storage key in meta used to write the row when there was no id; it names no picture now.
it('reads a cover named by id alone, never a key in meta, in the row, the rebuild and the Trash question', function (): void {
    $byId = coverMedia('by-id');
    $byKey = coverMedia('by-key');
    $theirs = coverMedia('theirs', 2);
    $trashed = coverMedia('trashed');

    app(Tenancy::class)->enter(1, function () use ($byId, $byKey, $theirs, $trashed): void {
        // a new id on a post still holding an old key: only the id counts
        $post = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => ['image_url' => $byKey->storage_key]]);
        expect(coverRows($post))->toBe([]);
        EntryCoverUsage::reconcileSite(1);
        expect(coverRows($post))->toBe([]);
        $keyUsed = Media::query()->whereKey($byKey->id);
        app(MediaUsageLocator::class)->constrain($keyUsed, true);
        expect($keyUsed->exists())->toBeFalse();
        $post->update(['cover_media_id' => $byId->id]);
        expect(coverRows($post))->toBe([$byId->id]);

        // another site's file is refused by the database (the same-site key): the post keeps its cover
        expect(fn () => DB::transaction(fn () => $post->update(['cover_media_id' => $theirs->id])))
            ->toThrow(QueryException::class, 'entries_cover_media_id_same_site_foreign');
        $post->refresh();
        expect($post->cover_media_id)->toBe($byId->id)->and(coverRows($post))->toBe([$byId->id]);

        // an id naming a file in the Trash beside the old key of a live one: the id's file keeps its use
        $trashed->delete();
        $held = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => ['image_url' => $byKey->storage_key]]);
        $held->update(['cover_media_id' => $trashed->id]);
        expect(coverRows($held))->toBe([$trashed->id]);

        // by id alone, written past the model, then rebuilt from the id
        $quiet = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => []]);
        Entry::query()->whereKey($quiet->id)->update(['cover_media_id' => $byId->id]);
        expect(coverRows($quiet))->toBe([]);
        EntryCoverUsage::reconcileSite(1);
        expect(coverRows($quiet))->toBe([$byId->id])
            ->and(coverRows($post))->toBe([$byId->id])
            ->and(coverRows($held))->toBe([$trashed->id]);

        // the rebuild writes the same rows from nothing
        Mediable::query()->where('collection', EntryCoverUsage::COLLECTION)->delete();
        DB::table('mediables')->insert(['media_id' => $byKey->id, 'mediable_type' => 'entry', 'mediable_id' => $held->id, 'site_id' => 1, 'collection' => EntryCoverUsage::COLLECTION, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
        EntryCoverUsage::reconcileSite(1);
        expect(coverRows($held))->toBe([$trashed->id])
            ->and(coverRows($post))->toBe([$byId->id])
            ->and(coverRows($quiet))->toBe([$byId->id]);

        // the protective reading keeps a file named only by an id out of the Trash, without its row
        Mediable::query()->where('collection', EntryCoverUsage::COLLECTION)->delete();
        $used = Media::query()->whereKey($byId->id);
        app(MediaUsageLocator::class)->constrain($used, true);
        $unused = Media::query()->whereKey($byId->id);
        app(MediaUsageLocator::class)->constrain($unused, false);
        expect($used->exists())->toBeTrue()->and($unused->exists())->toBeFalse();
    });
});

it('leaves no cover on this website\'s entries when their picture is deleted for good, and touches no other website\'s', function (): void {
    Storage::fake('r2');
    $pic = coverMedia('mat');
    $keep = coverMedia('con');
    $ownPic = coverMedia('cua-ho', 2);

    [$byId, $mixed, $other] = app(Tenancy::class)->enter(1, function () use ($pic, $keep): array {
        $byId = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'cover_media_id' => $pic->id, 'meta' => ['subtitle' => 'Phụ']]);
        // a row from before the writers dropped the key: the id and the same file's key beside it
        $mixed = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'cover_media_id' => $pic->id, 'meta' => ['image_url' => $pic->storage_key]]);
        $other = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'cover_media_id' => $keep->id, 'meta' => []]);
        expect(coverRows($byId))->toBe([$pic->id]);

        return [$byId, $mixed, $other];
    });
    // another website's entry cannot name this file (the same-site key refuses it); one naming its own file stays
    $theirs = app(Tenancy::class)->enter(2, function () use ($pic, $ownPic): Entry {
        expect(fn () => DB::transaction(fn () => Entry::query()->create(['type' => 'post', 'status' => 'draft', 'cover_media_id' => $pic->id, 'meta' => []])))
            ->toThrow(QueryException::class, 'entries_cover_media_id_same_site_foreign');
        expect(Entry::query()->where('cover_media_id', $pic->id)->exists())->toBeFalse();

        return Entry::query()->create(['type' => 'post', 'status' => 'draft', 'cover_media_id' => $ownPic->id, 'meta' => []]);
    });

    app(Tenancy::class)->enter(1, function () use ($pic): void {
        $pic->delete();
        $pic->forceDelete();
    });

    app(Tenancy::class)->enter(1, function () use ($byId, $mixed, $other, $keep): void {
        $byId = Entry::query()->find($byId->id);
        $mixed = Entry::query()->find($mixed->id);
        expect($byId->cover_media_id)->toBeNull()
            ->and($byId->meta)->toBe(['subtitle' => 'Phụ'])
            ->and($mixed->cover_media_id)->toBeNull()
            ->and($mixed->meta)->not->toHaveKey('image_url')   // no old key left to fall back to
            ->and(Entry::query()->find($other->id)->cover_media_id)->toBe($keep->id);
    });
    expect(app(Tenancy::class)->enter(2, fn (): mixed => Entry::query()->find($theirs->id)->cover_media_id))->toBe($ownPic->id);
});
