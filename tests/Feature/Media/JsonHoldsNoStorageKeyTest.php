<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Settings\SetHeadingDecor;
use App\Modules\Cms\Actions\ApplyEntryDraft;
use App\Modules\Cms\Actions\DuplicateEntry;
use App\Modules\Cms\Actions\RecordEntryRevision;
use App\Modules\Cms\Actions\RestoreEntryRevision;
use App\Modules\Cms\Actions\SaveEntryDraft;
use App\Modules\Cms\Enums\RevisionKind;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\EntryRevision;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Provisioning\Actions\SeedAnVinhContent;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Fixtures\ContentPacks;
use Tests\Fixtures\StorefrontCards;

/*
 * A file is named by its row in the content a website stores, never by its storage key: a key would
 * have to be rewritten when the file moves, and names nothing to any reader. Every JSON column of the
 * database is searched for a value equal to a key of the media table after each writer has run, so a
 * column added later is covered without being listed here.
 */

/** Columns that may hold a key: a media row's own notes (where it was moved from) and the write-once trail of what happened. */
const JSON_KEY_EXEMPT = ['media', 'audit_logs', 'jobs', 'failed_jobs'];

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
    Storage::fake('r2');
});

/**
 * Read past row-level security on a connection of its own, so only what is committed is seen: call it
 * outside Tenancy::enter().
 *
 * @return list<string> "table.column: key" for every JSON string value equal to a media row's key
 */
function storedKeys(): array
{
    $admin = DB::connection('pgsql_admin');
    $found = [];
    $columns = $admin->select("select c.table_name, c.column_name from information_schema.columns c
        join pg_class r on r.relname = c.table_name and r.relnamespace = 'public'::regnamespace and not r.relispartition
        where c.table_schema = 'public' and c.data_type in ('jsonb', 'json')");
    foreach ($columns as $column) {
        if (in_array($column->table_name, JSON_KEY_EXEMPT, true)) {
            continue;
        }
        $rows = $admin->select("select distinct v #>> '{}' as held from \"{$column->table_name}\" t,
            jsonb_path_query(t.\"{$column->column_name}\"::jsonb, 'strict $.** ? (@.type() == \"string\")') v
            where v #>> '{}' in (select storage_key from media)");
        foreach ($rows as $row) {
            $found[] = "{$column->table_name}.{$column->column_name}: {$row->held}";
        }
    }

    return $found;
}

/** A library row of the current site. */
function keyedMedia(string $name, string $mime = 'image/png'): Media
{
    $extension = $mime === 'application/pdf' ? 'pdf' : 'png';

    return Media::query()->create([
        'collection' => 'library', 'slug' => $name, 'hash' => hash('sha256', $name), 'disk' => 'r2', 'size' => 1024,
        'storage_key' => "a/library/{$name}-0123456789ab.{$extension}", 'mime' => $mime, 'original_filename' => "{$name}.{$extension}",
    ]);
}

it('finds a key stored anywhere in a JSON column (the search below is not blind)', function (): void {
    seedTenancy();
    $key = app(Tenancy::class)->enter(1, function (): string {
        $media = keyedMedia('bia');
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => ['deep' => [['x' => $media->storage_key]]]]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'A', 'slug' => 'a', 'status' => 'draft', 'body' => ['blocks' => [['type' => 'cta', 'props' => ['button_url_do' => ['k' => 'file', 'file' => $media->storage_key]]]]]]);

        return $media->storage_key;
    });

    expect(storedKeys())->toEqualCanonicalizing(["entries.meta: {$key}", "entry_translations.body: {$key}"]);
});

it('stores no storage key in any JSON value when a content pack is loaded, with covers, block pictures and a file button', function (): void {
    $folder = ContentPacks::use();
    $siteId = ContentPacks::site();
    File::put($folder.'/media/profile.pdf', "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n");
    ContentPacks::edit($folder, 'media.json', function (array $media): array {
        $media['slots'][] = ['slot' => 'profile', 'kind' => 'document', 'file' => 'media/profile.pdf'];

        return $media;
    });
    ContentPacks::item($folder, 'pages.json', 'page:/gioi-thieu', function (array $page): array {
        $page['body']['vi'][] = ['type' => 'cta', 'props' => ['heading' => 'Hồ sơ', 'button_label' => 'Tải hồ sơ', 'button_url_do' => ['k' => 'file', 'file' => ['media' => 'profile']]]];

        return $page;
    });

    [, $plan] = ContentPacks::run('demo-co', ['--media' => true]);
    [$exit, $output] = ContentPacks::run('demo-co', ['--media' => true, '--apply' => true, '--plan' => ContentPacks::fingerprint($plan)]);
    expect($exit)->toBe(0, $output);
    [$exit, $output] = ContentPacks::load();
    ContentPacks::cleanup();

    expect($exit)->toBe(0, $output)
        ->and(ContentPacks::in($siteId, fn (): int => Entry::query()->whereNotNull('cover_media_id')->count()))->toBeGreaterThan(0)
        ->and(storedKeys())->toBe([]);
});

it('stores no storage key in any JSON value when the seeders run, twice', function (): void {
    $siteId = StorefrontCards::site('Đo tốc độ', 'cwv.platform.test');
    $this->artisan('site:seed-measurement', ['--host' => 'cwv.platform.test'])->assertSuccessful();
    $anVinh = StorefrontCards::site('An Vinh', 'anvinh.platform.test');
    foreach ([1, 2] as $run) {
        app(Tenancy::class)->enter($anVinh, fn () => app(SeedAnVinhContent::class)->handle());
        expect(storedKeys())->toBe([], "run {$run}");
    }
    expect(app(Tenancy::class)->enter($siteId, fn (): int => Media::query()->count()))->toBeGreaterThan(0);
});

it('stores no storage key in any JSON value when an entry holding one is saved, copied, held back, applied or restored', function (): void {
    seedTenancy();
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();

    $in = fn (Closure $step): mixed => app(Tenancy::class)->enter(1, $step);
    $cover = $in(fn (): Media => keyedMedia('bia'));
    $doc = $in(fn (): Media => keyedMedia('ho-so', 'application/pdf'));
    $mask = $in(fn (): Media => keyedMedia('hoa-van'));
    $keyMeta = ['image_url' => $cover->storage_key, 'subtitle' => 'Phụ'];
    $actor = $in(function (): User {
        $user = User::factory()->create();
        grantRole($user, 'editor', ['entries.create', 'entries.edit.any', 'entries.publish', 'media.view', 'settings.manage']);

        return $user->fresh();
    });
    $page = fn (string $slug, string $status = 'draft'): Entry => $in(fn (): Entry => tap(
        Entry::query()->create(['type' => 'page', 'status' => $status, 'published_at' => $status === 'published' ? now() : null, 'author_id' => $actor->id, 'meta' => ['subtitle' => 'Phụ']]),
        fn (Entry $entry) => $entry->translations()->create(['locale' => 'vi', 'title' => 'T', 'slug' => $slug, 'status' => $status, 'body' => ['blocks' => []]]),
    ));
    $button = fn (array $do): array => [['type' => 'cta', 'props' => ['heading' => 'Tải', 'button_label' => 'Tải', 'button_url_do' => ['k' => 'file'] + $do]]];

    // the editor: a picture and a document picked, a body the browser sent with a file's key refused
    $new = $page('soan');
    $in(fn () => Livewire::actingAs($actor)->test(Editor::class, ['ulid' => $new->ulid])
        ->call('openCoverPicker')->call('togglePickerItem', $cover->id)->call('insertPicked')
        ->set('blocks', $button(['media' => $doc->ulid]))->call('save')->assertHasNoErrors());
    $refused = $page('soan-cu');
    $in(fn () => Livewire::actingAs($actor)->test(Editor::class, ['ulid' => $refused->ulid])
        ->set('blocks', $button(['file' => $doc->storage_key]))->call('save')->assertHasErrors('blocks'));
    expect($in(fn (): ?int => $new->fresh()->cover_media_id))->toBe($cover->id)
        ->and(storedKeys())->toBe([], 'editor');

    // a change held back, handed a key, then applied
    $live = $page('dang-chay', 'published');
    $draft = $in(fn (): EntryDraft => app(SaveEntryDraft::class)->handle($live, $actor, 'vi', ['title' => 'Mới'], ['meta' => $keyMeta]));
    expect($in(fn (): bool => EntryDraft::query()->whereKey($draft->id)->exists()))->toBeTrue()
        ->and(storedKeys())->toBe([], 'held back');
    $in(fn () => app(ApplyEntryDraft::class)->handle($live->fresh(), $actor, $draft->fresh()->version()));
    expect($in(fn (): string => $live->fresh()->translationFor('vi')->title))->toBe('Mới')
        ->and(storedKeys())->toBe([], 'applied');

    // a copy of, and a version of, an entry that still holds a key: neither writes it again
    $old = $page('ban-cu');
    $in(fn () => $old->update(['meta' => $keyMeta]));
    expect(storedKeys())->toBe(["entries.meta: {$cover->storage_key}"]);
    $copy = $in(fn (): Entry => app(DuplicateEntry::class)->handle($old->fresh(), $actor)->fresh());
    expect($copy->meta)->toBe(['subtitle' => 'Phụ'])
        ->and(storedKeys())->toBe(["entries.meta: {$cover->storage_key}"], 'copied');
    $in(function () use ($old, $actor, $keyMeta): void {
        $revision = EntryRevision::query()->create(['entry_id' => $old->id, 'locale' => 'vi', 'kind' => RevisionKind::Edit, 'snapshot' => ['meta' => $keyMeta] + RecordEntryRevision::snapshot($old, $old->translationFor('vi'))]);
        app(RestoreEntryRevision::class)->handle($revision, $actor);
        $revision->delete();
    });
    expect($in(fn (): array => $old->fresh()->meta))->toBe(['subtitle' => 'Phụ'])
        ->and(storedKeys())->toBe([], 'restored');

    // the heading decoration: the picture by its row
    $this->actingAs($actor);
    $in(fn () => app(SetHeadingDecor::class)->handle(['style' => 'wave', 'mask_ulid' => $mask->ulid]));
    expect(storedKeys())->toBe([], 'heading decoration');
});
