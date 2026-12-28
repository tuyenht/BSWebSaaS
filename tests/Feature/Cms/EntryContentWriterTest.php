<?php

use App\Modules\Cms\Actions\RecordEntryRevision;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryRevision;
use App\Modules\Cms\Support\EntryContentWriter;
use App\Modules\Tenancy\Context\Tenancy;

/*
 * The writer takes content in the shape RecordEntryRevision::snapshot produces and writes it through
 * the editor's checks. It never records a revision and never moves the entry's status — those are the
 * caller's decisions, made from what write() reports (RestoreEntryRevisionTest covers the restore
 * road end to end).
 */

beforeEach(function (): void {
    seedTenancy();
});

/** A draft page with vi text and one hero block. */
function writerPage(): Entry
{
    $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => ['layout' => 'wide']]);
    $page->translations()->create([
        'locale' => 'vi', 'title' => 'Trang', 'slug' => 'trang', 'status' => 'draft', 'excerpt' => 'Tóm tắt',
        'body' => ['blocks' => [['type' => 'hero', 'props' => ['heading' => 'Tiêu đề']]]],
    ]);

    return $page->fresh();
}

it('reads the snapshot shape the revision recorder writes, unchanged', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $page = writerPage();
        $snapshot = RecordEntryRevision::snapshot($page, $page->translationFor('vi'));

        expect(app(EntryContentWriter::class)->read($snapshot, 'page'))->toBe([
            'title' => 'Trang',
            'slug' => 'trang',
            'blocks' => [['type' => 'hero', 'props' => ['heading' => 'Tiêu đề']]],
            'excerpt' => 'Tóm tắt',
            'seo_title' => null,
            'seo_description' => null,
            'og_image_id' => null,
            'template_override' => null,
            'cover_media_id' => null,
            'meta' => ['layout' => 'wide'],
            'author_name' => null,
            'cover_alt' => null,
            'focus_keyword' => null,
            'page_kind' => null, // a plain page
        ]);
    });
});

it('reads content that cannot be written today as null', function (array $change): void {
    app(Tenancy::class)->enter(1, function () use ($change): void {
        $page = writerPage();
        $snapshot = array_replace(RecordEntryRevision::snapshot($page, $page->translationFor('vi')), $change);

        expect(app(EntryContentWriter::class)->read($snapshot, 'page'))->toBeNull();
    });
})->with([
    'an unknown format' => [['v' => 99]],
    'a missing title' => [['title' => null]],
    'a retired block type' => [['body' => ['blocks' => [['type' => 'retired_slider', 'props' => []]]]]],
    'meta that is not an object' => [['meta' => 'wide']],
    'a byline longer than its column' => [['author_name' => str_repeat('a', 81)]],
    'a byline that is not text' => [['author_name' => 5]],
    'a byline holding markup' => [['author_name' => 'Phòng <b>Kỹ thuật</b>']],
    'image words longer than their column' => [['cover_alt' => str_repeat('a', 251)]],
    'image words that are not text' => [['cover_alt' => 5]],
    'image words holding markup' => [['cover_alt' => 'Ảnh <b>xưởng</b>']],
    'a focus keyword longer than its column' => [['focus_keyword' => str_repeat('a', 121)]],
    'a focus keyword that is not text' => [['focus_keyword' => 5]],
    'a page kind that does not exist' => [['page_kind' => 'shop']],
    'a page kind that is not text' => [['page_kind' => 5]],
    'a focus keyword holding markup' => [['focus_keyword' => 'gia công <b>CNC</b>']],
]);

it('reads a byline as one line of plain text, an empty one as none', function (string $typed, ?string $read): void {
    app(Tenancy::class)->enter(1, function () use ($typed, $read): void {
        $page = writerPage();
        $snapshot = array_replace(RecordEntryRevision::snapshot($page, $page->translationFor('vi')), ['author_name' => $typed]);

        $content = app(EntryContentWriter::class)->read($snapshot, 'page');
        expect($content)->toHaveKey('author_name')
            ->and($content['author_name'] ?? null)->toBe($read);
    });
})->with([
    'spaces squeezed' => ["  Phòng\n  Kỹ thuật ", 'Phòng Kỹ thuật'],
    'only spaces' => ['   ', null],
]);

it('writes one language, reports whether the shared fields changed, and records no revision', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $page = writerPage();
        $page->translations()->create(['locale' => 'en', 'title' => 'Page', 'slug' => 'page', 'status' => 'draft', 'body' => ['blocks' => []]]);
        $writer = app(EntryContentWriter::class);
        $content = $writer->read(RecordEntryRevision::snapshot($page, $page->translationFor('vi')), 'page');
        expect($content)->not->toBeNull();

        $same = $writer->write($page, 'vi', [...$content, 'title' => 'Trang mới']);
        expect($same['shared_changed'])->toBeFalse()
            ->and($same['translation']->title)->toBe('Trang mới');

        $shared = $writer->write($page->fresh(), 'vi', [...$content, 'meta' => ['layout' => 'narrow']]);
        expect($shared['shared_changed'])->toBeTrue();

        $page = $page->fresh();
        expect($page->meta)->toBe(['layout' => 'narrow'])
            ->and($page->status)->toBe('draft')
            ->and($page->translationFor('en')->title)->toBe('Page')
            ->and(EntryRevision::query()->where('entry_id', $page->id)->count())->toBe(0);
    });
});

it('takes a language written off the website out of the ones that come back with the entry, unless its text is the same', function (string $entryStatus, string $expected): void {
    app(Tenancy::class)->enter(1, function () use ($entryStatus, $expected): void {
        $page = writerPage();
        $page->translations()->update(['status' => 'published']);
        $page->update(['status' => $entryStatus]);
        $writer = app(EntryContentWriter::class);
        $content = $writer->read(RecordEntryRevision::snapshot($page, $page->translationFor('vi')), 'page');

        $writer->write($page->fresh(), 'vi', $content);
        expect($page->fresh()->translationFor('vi')->status)->toBe('published');

        $writer->write($page->fresh(), 'vi', [...$content, 'title' => 'Trang mới']);
        expect($page->fresh()->translationFor('vi')->status)->toBe($expected)
            ->and($page->fresh()->status)->toBe($entryStatus);
    });
})->with([['draft', 'draft'], ['pending', 'pending'], ['archived', 'archived'], ['scheduled', 'draft'], ['published', 'published']]);
