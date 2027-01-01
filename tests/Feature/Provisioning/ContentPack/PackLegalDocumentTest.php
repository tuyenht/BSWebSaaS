<?php

use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\LegalDocumentDetail;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Models\TaxonomyTranslation;
use App\Modules\Cms\Support\DocumentLibrary;
use App\Modules\Cms\Support\EntryCategoryWriter;
use App\Modules\Cms\Support\LegalDocumentFiles;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Models\Mediable;
use App\Modules\Provisioning\ContentPack\Applier;
use App\Modules\Provisioning\ContentPack\PackReader;
use App\Modules\Provisioning\ContentPack\PackRejected;
use App\Modules\Provisioning\ContentPack\Plan;
use App\Modules\Provisioning\ContentPack\PlanItem;
use App\Modules\Provisioning\ContentPack\Planner;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\Site;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Fixtures\ContentPacks;
use Tests\Fixtures\StorefrontCards;

/*
 * A content pack carries no facts of an official document, so a load never puts a post of the «Văn bản»
 * section on the website: it is refused whole, and the post stays as it was. The same when the pack
 * writes no post at all but makes the section, removes one nested in it or moves a category there: the
 * posts staff published under those categories would be official documents without their facts.
 */

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
    $this->folder = ContentPacks::use();
    $this->siteId = ContentPacks::site();
});

afterEach(fn () => ContentPacks::cleanup());

const PLD_CATEGORY = 'tax:post_cat/van-ban';
const PLD_CHILD = 'tax:post_cat/van-ban/thong-bao';
const PLD_OUTSIDE = 'tax:post_cat/noi-bo';

/** The pack with a category for the documents, one under it and one outside (no post in them), and the sections given. */
function pldPack(string $folder, array $sections = []): void
{
    ContentPacks::edit($folder, 'taxonomies.json', function (array $data): array {
        $data['items'] = array_filter($data['items'], static fn (array $item): bool => ! in_array($item['key'], [PLD_CATEGORY, PLD_CHILD, PLD_OUTSIDE], true));
        array_push($data['items'], ['key' => PLD_CATEGORY, 'name' => ['vi' => 'Văn bản']], ['key' => PLD_CHILD, 'parent' => PLD_CATEGORY, 'name' => ['vi' => 'Thông báo']], ['key' => PLD_OUTSIDE, 'name' => ['vi' => 'Nội bộ']]);
        $data['items'] = array_values($data['items']);

        return $data;
    });
    file_put_contents($folder.'/sections.json', json_encode($sections + ['items' => []], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}

/** @return array<string, mixed> a section of the pack */
function pldSection(string $key, string $category): array
{
    return ['key' => 'section:'.$key, 'label' => $key, 'entry_type' => 'post', 'category' => $category, 'sort_order' => 5];
}

/** A post staff made under the category with this slug. */
function pldStaffPost(int $siteId, string $categorySlug, string $status = 'published'): int
{
    return ContentPacks::in($siteId, function () use ($categorySlug, $status): int {
        $post = Entry::query()->create(['type' => 'post', 'status' => $status, 'published_at' => $status === 'published' ? now()->subDay() : null]);
        $post->translations()->create(['locale' => 'vi', 'title' => 'Bài của nhân viên', 'slug' => 'bai-'.$post->id, 'status' => $status, 'body' => ['blocks' => []]]);
        $post->assignCategories([(int) TaxonomyTranslation::query()->where('slug', $categorySlug)->value('taxonomy_id')]);

        return $post->id;
    });
}

/** A file of the library, attached to the post as its document; its id. */
function pldAttach(int $siteId, int $post): int
{
    return ContentPacks::in($siteId, function () use ($siteId, $post): int {
        $file = Media::query()->create(['collection' => 'library', 'slug' => 'catalogue', 'hash' => hash('sha256', 'catalogue'), 'disk' => 'r2',
            'storage_key' => "s{$siteId}/library/catalogue-abcdef123456.pdf", 'original_filename' => 'catalogue.pdf', 'mime' => 'application/pdf', 'size' => 1024]);
        Mediable::query()->create(['media_id' => $file->id, 'mediable_type' => 'entry', 'mediable_id' => $post, 'site_id' => $siteId, 'collection' => LegalDocumentFiles::COLLECTION, 'sort_order' => 0]);

        return $file->id;
    });
}

/** @return list<string> the keys of the website's sections */
function pldSections(int $siteId): array
{
    return ContentPacks::in($siteId, fn (): array => ContentSection::query()->orderBy('key')->pluck('key')->all());
}

it('refuses to put an official document without its facts on the website', function (): void {
    ContentPacks::load();
    $find = fn (): Entry => Entry::query()->whereKey(EntryTranslation::query()->where('slug', 'ra-mat-website')->value('entry_id'))->firstOrFail();
    ContentPacks::in($this->siteId, function () use ($find): void {
        $post = $find();
        $post->update(['status' => 'draft']);
        $category = $post->primaryCategory();
        // the post's category is the section's, as the pack's own section for it or a new one
        $section = ContentSection::query()->whereHas('categories', fn ($q) => $q->where('taxonomy_id', $category?->id))->first()
            ?? ContentSection::query()->create(['key' => LegalDocumentSection::KEY, 'label' => 'Văn bản', 'entry_type' => 'post', 'taxonomy_id' => $category?->id, 'permission_prefix' => 'entries', 'sort_order' => 9]);
        $section->forceFill(['key' => LegalDocumentSection::KEY])->save();
    });

    [$exit, $output] = ContentPacks::load('demo-co', ['post:ra-mat-website']);

    expect($exit)->not->toBe(0)
        ->and($output)->toContain('number, issued_on, issuer');
    ContentPacks::in($this->siteId, fn () => expect($find()->status)->toBe('draft'));
});

it('refuses to make the section on a category that holds live posts without facts, in the Trash too', function (bool $trashed): void {
    pldPack($this->folder);
    ContentPacks::load();
    $post = pldStaffPost($this->siteId, 'thong-bao');
    pldStaffPost($this->siteId, 'thong-bao', 'draft');
    if ($trashed) {
        ContentPacks::in($this->siteId, fn () => Entry::query()->findOrFail($post)->delete());
    }
    $before = pldSections($this->siteId);
    pldPack($this->folder, ['items' => [pldSection(LegalDocumentSection::KEY, PLD_CATEGORY)]]);

    [$exit, $output] = ContentPacks::load();

    expect($exit)->not->toBe(0)
        ->and($output)->toContain('issued_on or issuer: 1 (')->toContain('nothing was changed')
        ->and(pldSections($this->siteId))->toBe($before)
        ->and(ContentPacks::in($this->siteId, fn () => Entry::withTrashed()->findOrFail($post)->status))->toBe('published');
})->with(['on the website' => false, 'in the Trash' => true]);

it('makes the section on a category that holds only drafts, or live posts with their facts', function (): void {
    pldPack($this->folder);
    ContentPacks::load();
    pldStaffPost($this->siteId, 'van-ban', 'draft');
    $complete = pldStaffPost($this->siteId, 'thong-bao');
    ContentPacks::in($this->siteId, function () use ($complete): void {
        $facts = new LegalDocumentDetail(['entry_id' => $complete, 'doc_number' => '1/2026', 'issued_on' => '2026-03-01', 'issuer' => 'Chính phủ']);
        $facts->site_id = $this->siteId;
        $facts->save();
    });
    pldPack($this->folder, ['items' => [pldSection(LegalDocumentSection::KEY, PLD_CATEGORY)]]);

    [$exit, $output] = ContentPacks::load();

    expect($exit)->toBe(0, $output)->and(pldSections($this->siteId))->toContain(LegalDocumentSection::KEY);
});

it('refuses to remove a section nested in the documents when its live posts would become documents without facts', function (): void {
    $documents = pldSection(LegalDocumentSection::KEY, PLD_CATEGORY);
    pldPack($this->folder, ['items' => [$documents, pldSection('notices', PLD_CHILD)]]);
    [$exit, $output] = ContentPacks::load();
    expect($exit)->toBe(0, $output);
    pldStaffPost($this->siteId, 'thong-bao');
    pldStaffPost($this->siteId, 'thong-bao');
    pldPack($this->folder, ['items' => [$documents], 'remove' => ['section:notices']]);

    [$exit, $output] = ContentPacks::load();

    expect($exit)->not->toBe(0)
        ->and($output)->toContain('issued_on or issuer: 2 (')
        ->and(pldSections($this->siteId))->toContain('notices');
});

it('refuses to move a category with a live post without facts under the section', function (): void {
    pldPack($this->folder, ['items' => [pldSection(LegalDocumentSection::KEY, PLD_CATEGORY)]]);
    [$exit, $output] = ContentPacks::load();
    expect($exit)->toBe(0, $output);
    $post = pldStaffPost($this->siteId, 'noi-bo');

    // a pack's category is matched under the parent its key names, so the move is added to the Applier's plan line
    $apply = fn () => ContentPacks::in($this->siteId, fn () => DB::transaction(function (): void {
        $planner = app(Planner::class);
        $plan = $planner->plan(app(PackReader::class)->read('demo-co'), (string) Site::query()->value('ulid'), 'Demo', ContentPacks::HOST);
        $items = array_map(static fn (PlanItem $planned): PlanItem => $planned->item->key !== PLD_OUTSIDE ? $planned
            : new PlanItem($planned->item, PlanItem::UPDATE, $planned->current, ['parent' => PLD_CATEGORY] + $planned->desired, null, $planned->recordId), $plan->items);
        app(Applier::class)->apply(new Plan($plan->pack, $plan->siteUlid, $plan->siteName, $plan->host, $items, [], [], [], $plan->ledger, $plan->media), $planner);
    }));
    $parent = fn (): ?int => ContentPacks::in($this->siteId, fn () => Taxonomy::query()->whereKey(TaxonomyTranslation::query()->where('slug', 'noi-bo')->value('taxonomy_id'))->value('parent_id'));

    expect($apply)->toThrow(PackRejected::class, 'issued_on or issuer: 1 (')
        ->and($parent())->toBeNull();

    // with a draft there the same move goes through
    ContentPacks::in($this->siteId, fn () => Entry::query()->findOrFail($post)->update(['status' => 'draft']));
    $apply();
    expect($parent())->not->toBeNull();
});

it('refuses to make the document library on a category that holds a live post without a file', function (): void {
    pldPack($this->folder);
    ContentPacks::load();
    $post = pldStaffPost($this->siteId, 'thong-bao');
    $before = pldSections($this->siteId);
    pldPack($this->folder, ['items' => [pldSection(DocumentLibrary::KEY, PLD_CATEGORY)]]);

    [$exit, $output] = ContentPacks::load();

    expect($exit)->not->toBe(0)
        ->and($output)->toContain('documents of the library without a file: 1 (')->toContain('nothing was changed')
        ->and(pldSections($this->siteId))->toBe($before);

    // with only a draft there the section is made
    ContentPacks::in($this->siteId, fn () => Entry::query()->findOrFail($post)->update(['status' => 'draft']));
    [$exit, $output] = ContentPacks::load();
    expect($exit)->toBe(0, $output)->and(pldSections($this->siteId))->toContain(DocumentLibrary::KEY);
});

it('holds the documents staff published, then their files, before it locks a category and writes the section', function (): void {
    pldPack($this->folder);
    ContentPacks::load();
    $post = pldStaffPost($this->siteId, 'thong-bao');
    pldAttach($this->siteId, $post);
    pldPack($this->folder, ['items' => [pldSection(DocumentLibrary::KEY, PLD_CATEGORY)]]);
    $log = [];
    DB::listen(static function (QueryExecuted $query) use (&$log): void {
        $log[] = [strtolower($query->sql), $query->bindings];
    });

    [$exit, $output] = ContentPacks::load();
    $first = static fn (Closure $is): ?int => array_key_first(array_filter($log, static fn (array $query): bool => $is($query[0])));
    $posts = $first(static fn (string $sql): bool => str_contains($sql, 'from "entries"') && str_contains($sql, '"status" = ?') && str_ends_with($sql, 'order by "id" asc for update'));
    $files = $first(static fn (string $sql): bool => str_contains($sql, 'from "media"') && str_contains($sql, '"id" in (') && str_ends_with($sql, 'order by "id" asc for key share'));
    $categories = $first(static fn (string $sql): bool => str_contains($sql, 'from "taxonomies"') && str_ends_with($sql, 'for no key update'));
    $write = $first(static fn (string $sql): bool => preg_match('/^(insert into|update) "?(content_sections|taxonomies)/', $sql) === 1);

    expect($exit)->toBe(0, $output)
        ->and($posts)->not->toBeNull()->and($files)->not->toBeNull()->and($categories)->not->toBeNull()->and($write)->not->toBeNull()
        ->and($posts)->toBeLessThan($files)
        ->and($files)->toBeLessThan($categories)
        ->and($categories)->toBeLessThan($write)
        ->and(pldSections($this->siteId))->toContain(DocumentLibrary::KEY)
        ->and(ContentPacks::in($this->siteId, fn () => app(LegalDocumentFiles::class)->of([$post])))->toHaveKey($post);
});

it('keeps in the Trash the only file of a published post while a load brings the post into the library', function (): void {
    pldPack($this->folder);
    ContentPacks::load();
    $file = pldAttach($this->siteId, pldStaffPost($this->siteId, 'thong-bao'));
    ContentPacks::in($this->siteId, fn () => Media::query()->findOrFail($file)->delete());
    pldPack($this->folder, ['items' => [pldSection(DocumentLibrary::KEY, PLD_CATEGORY)]]);
    $admin = DB::connection('pgsql_admin');
    // what taking it back out asks for: nothing comes back while the load holds the file
    $free = static fn (): array => array_column($admin->select('select id from media where id = ? for update skip locked', [$file]), 'id');
    expect($free())->toBe([$file]);
    $found = null;
    DB::listen(static function (QueryExecuted $query) use ($free, &$found): void {
        if ($query->connectionName !== 'pgsql_admin' && preg_match('/^insert into "?content_sections/', strtolower($query->sql)) === 1) {
            $found = $free();
        }
    });

    [$exit, $output] = ContentPacks::load();

    expect($exit)->not->toBe(0)
        ->and($output)->toContain('documents of the library without a file: 1 (')
        ->and($found)->toBe([])
        ->and($free())->toBe([$file])
        ->and(pldSections($this->siteId))->not->toContain(DocumentLibrary::KEY);
});

it('holds the file of a document whose publishing was under way when the load began', function (): void {
    pldPack($this->folder);
    ContentPacks::load();
    $post = pldStaffPost($this->siteId, 'thong-bao', 'draft');
    $file = pldAttach($this->siteId, $post);
    pldPack($this->folder, ['items' => [pldSection(DocumentLibrary::KEY, PLD_CATEGORY)]]);
    $admin = DB::connection('pgsql_admin');
    $free = null;
    DB::listen(static function (QueryExecuted $query) use ($admin, $post, $file, &$free): void {
        $sql = strtolower($query->sql);
        if ($query->connectionName === 'pgsql_admin') {
            return;
        }
        if (str_contains($sql, 'from "entries"') && str_contains($sql, '"status" = ?') && str_ends_with($sql, 'order by "id" asc for update')) {
            $admin->table('entries')->where('id', $post)->where('status', 'draft')->update(['status' => 'published', 'published_at' => now()]);
        }
        if (preg_match('/^insert into "?content_sections/', $sql) === 1) {
            // what a move to the Trash asks for: nothing comes back while the load holds the file
            $free = $admin->select('select id from media where id = ? for update skip locked', [$file]);
        }
    });

    [$exit, $output] = ContentPacks::load();

    expect($exit)->toBe(0, $output)->and($free)->toBe([]);
});

/** A whole load as another request runs it, on a connection of its own that gives up a lock after 300 ms. @return array{0: int, 1: string} */
function pldLoadBeside(int $siteId): array
{
    config(['database.connections.pgsql_beside' => config('database.connections.pgsql')]);
    $mine = DB::getDefaultConnection();
    DB::listen(static function (QueryExecuted $query): void {
        if ($query->connectionName === 'pgsql_beside' && str_contains($query->sql, 'set_config')) {
            DB::connection('pgsql_beside')->statement("set local lock_timeout = '300ms'");
        }
    });
    DB::setDefaultConnection('pgsql_beside');
    try {
        return ContentPacks::load();
    } finally {
        DB::setDefaultConnection($mine);
        app(CurrentSite::class)->setId($siteId);
    }
}

it('makes no document library while a post without a file is being put on the website in its category', function (): void {
    pldPack($this->folder);
    ContentPacks::load();
    $post = pldStaffPost($this->siteId, 'thong-bao', 'draft');
    pldPack($this->folder, ['items' => [pldSection(DocumentLibrary::KEY, PLD_CATEGORY)]]);
    $user = User::factory()->create();
    Gate::before(static fn (): bool => true);
    $load = null;
    DB::listen(function (QueryExecuted $query) use (&$load): void {
        if ($load === null && $query->connectionName !== 'pgsql_beside' && str_starts_with($query->sql, 'update "entries"') && in_array('published', $query->bindings, true)) {
            $load = [];
            $load = pldLoadBeside($this->siteId);
        }
    });

    ContentPacks::in($this->siteId, fn () => app(PublishEntry::class)->handle(Entry::query()->findOrFail($post), 'vi', $user));

    expect($load[0] ?? null)->not->toBe(0)
        ->and($load[1] ?? '')->toContain('lock timeout')->toContain('pg_advisory_xact_lock(')
        ->and(pldSections($this->siteId))->not->toContain(DocumentLibrary::KEY);

    [$exit, $output] = ContentPacks::load();
    expect($exit)->not->toBe(0)->and($output)->toContain('documents of the library without a file: 1 (');
});

it('holds no document for a load on a website without the library, when the pack makes none', function (): void {
    pldPack($this->folder);
    ContentPacks::load();
    pldAttach($this->siteId, pldStaffPost($this->siteId, 'thong-bao'));
    $held = [];
    DB::listen(static function (QueryExecuted $query) use (&$held): void {
        if (str_contains($query->sql, 'from "entries"') && str_contains($query->sql, '"status" = ?') && str_ends_with($query->sql, 'order by "id" asc for update')) {
            $held[] = $query->sql;
        }
    });

    pldPack($this->folder, ['items' => [pldSection('noi_quy', PLD_CATEGORY)]]);
    [$exit, $output] = ContentPacks::load();
    expect($exit)->toBe(0, $output)
        ->and(pldSections($this->siteId))->toContain('noi_quy')
        ->and($held)->toBe([]);

    // the library itself, on a category of its own: from now on every load that writes a category holds them
    pldPack($this->folder, ['items' => [pldSection('noi_quy', PLD_CATEGORY), pldSection(DocumentLibrary::KEY, PLD_OUTSIDE)]]);
    [$exit, $output] = ContentPacks::load();
    expect($exit)->toBe(0, $output)->and($held)->toHaveCount(1);   // before it waits for the sections, never after
});

it('makes no official document of a post being published or re-filed, on a website with that section alone', function (string $road, bool $stored): void {
    // the website has the section, on another category, or the load makes it on the post's
    $section = pldSection(LegalDocumentSection::KEY, $stored ? PLD_OUTSIDE : PLD_CATEGORY);
    pldPack($this->folder, $stored ? ['items' => [$section]] : []);
    ContentPacks::load();
    expect(in_array(LegalDocumentSection::KEY, pldSections($this->siteId), true))->toBe($stored);
    ContentPacks::in($this->siteId, static function (): void {
        $own = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 9]);
        $own->translations()->create(['locale' => 'vi', 'name' => 'Tin riêng', 'slug' => 'tin-rieng']);
    });
    $post = $road === 'published' ? pldStaffPost($this->siteId, 'thong-bao', 'draft') : pldStaffPost($this->siteId, 'tin-rieng');
    pldPack($this->folder, ['items' => [$section, ...$stored ? [pldSection('noi_quy', PLD_CATEGORY)] : []]]);
    $user = User::factory()->create();
    Gate::before(static fn (): bool => true);
    $load = null;
    $asked = false;
    // the post's section has been read under the lock, and nothing is stored yet
    DB::listen(function (QueryExecuted $query) use (&$load, &$asked): void {
        if ($load !== null || $query->connectionName === 'pgsql_beside') {
            return;
        }
        $asked = $asked || str_contains($query->sql, 'pg_advisory_xact_lock_shared');
        if ($asked && str_contains($query->sql, 'content_section_categories')) {
            $load = [];
            $load = pldLoadBeside($this->siteId);
        }
    });

    ContentPacks::in($this->siteId, static function () use ($road, $post, $user): void {
        $entry = Entry::query()->findOrFail($post);
        $road === 'published'
            ? app(PublishEntry::class)->handle($entry, 'vi', $user)
            : app(EntryCategoryWriter::class)->assign($entry, [(int) TaxonomyTranslation::query()->where('slug', 'thong-bao')->value('taxonomy_id')], $user);
    });

    expect($load[0] ?? null)->not->toBe(0)
        ->and($load[1] ?? '')->toContain('lock timeout')->toContain('pg_advisory_xact_lock(');

    [$exit, $output] = ContentPacks::load();
    expect(pldSections($this->siteId))->not->toContain(DocumentLibrary::KEY);
    if ($stored) {
        expect($exit)->toBe(0, $output)->and(pldSections($this->siteId))->toContain('noi_quy');

        return;
    }
    expect($exit)->not->toBe(0)->and($output)->toContain('official documents without their type, number, issued_on or issuer: 1 (');
})->with(['published', 're-filed'])->with(['made by the load' => false, 'there already' => true]);
