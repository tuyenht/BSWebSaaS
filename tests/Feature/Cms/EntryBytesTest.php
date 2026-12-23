<?php

use App\Modules\Cms\Actions\DuplicateEntry;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Enums\LegalDocumentValidity;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\LegalDocumentDetail;
use App\Modules\Cms\Support\EntryBytes;
use App\Modules\Cms\Support\EntryCoverWords;
use App\Modules\Cms\Support\EntryTrash;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Services\SiteCounters;
use Illuminate\Support\Facades\DB;

/*
 * What the website's pages and posts take of its storage (EntryBytes, `entries.bytes`): every write of
 * an entry, a language or a legal document's details moves it by what it adds or takes away, whichever
 * way the row was read; the Trash still counts; a delete for good takes everything the database
 * deletes along; and the nightly recount finds nothing to correct.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

/**
 * $work in website $site, in a transaction of its own.
 *
 * @template T
 *
 * @param  Closure(): T  $work
 * @return T
 */
function ebIn(Closure $work, int $site = 1): mixed
{
    return app(Tenancy::class)->enter($site, $work);
}

/** The website's total, as committed. */
function ebTotal(int $site = 1): int
{
    return ebIn(fn (): int => app(SiteCounters::class)->read([EntryBytes::METRIC])['values'][EntryBytes::METRIC], $site);
}

/** What the rows of $site really hold, column by column, read past RLS. */
function ebTrue(int $site = 1): int
{
    return (int) DB::connection('pgsql_admin')->scalar(<<<'SQL'
        SELECT (SELECT coalesce(sum(octet_length(meta::text)), 0) FROM entries WHERE site_id = :a)
            + (SELECT coalesce(sum(octet_length(title) + octet_length(body::text) + octet_length(coalesce(excerpt, '')) + octet_length(coalesce(seo_title, ''))
                + octet_length(coalesce(seo_description, '')) + octet_length(coalesce(author_name, '')) + octet_length(coalesce(cover_alt, '')) + octet_length(coalesce(focus_keyword, ''))), 0)
                FROM entry_translations WHERE site_id = :b)
            + (SELECT coalesce(sum(octet_length(coalesce(doc_number::text, '')) + octet_length(coalesce(issuer::text, ''))), 0) FROM legal_document_details WHERE site_id = :c)
        SQL, ['a' => $site, 'b' => $site, 'c' => $site]);
}

/** @return array<string, mixed> a body with everything jsonb spells its own way */
function ebBody(string $text): array
{
    return ['blocks' => [['type' => 'rich_text', 'props' => ['html' => "<p>{$text} — «đồ gá» 👋</p>", 'ratio' => 1.5, 'n' => 3, 'on' => true, 'none' => null, 'list' => []]]]];
}

function ebEntry(string $text = 'Nội dung', string $type = 'post'): Entry
{
    $entry = Entry::query()->create(['type' => $type, 'status' => 'draft', 'meta' => ['card' => 'Thẻ', 'opts' => ['a' => 1]]]);
    $entry->translations()->create(['locale' => 'vi', 'title' => "Bài {$text}", 'slug' => "bai-{$entry->id}", 'status' => 'draft', 'body' => ebBody($text),
        'excerpt' => 'Tóm tắt', 'seo_title' => 'Tiêu đề Google', 'seo_description' => 'Mô tả', 'author_name' => 'Phòng Kỹ thuật', 'cover_alt' => 'Ảnh bìa', 'focus_keyword' => 'đồ gá']);

    return $entry;
}

/** The statements $work runs, the total's own among them. @return array{all: list<string>, total: int} */
function ebStatements(Closure $work): array
{
    $sql = [];
    DB::listen(function ($query) use (&$sql): void {
        $sql[] = $query->sql;
    });
    $work();

    return ['all' => $sql, 'total' => count(array_filter($sql, fn (string $one): bool => str_contains($one, 'INSERT INTO site_counters') || str_contains($one, 'octet_length')))];
}

it('counts a new entry, its languages and what each save changes', function (): void {
    $entry = ebIn(fn (): Entry => ebEntry());
    expect(ebTotal())->toBe(ebTrue())->toBeGreaterThan(200);

    // longer, shorter, cleared, and the entry's own data
    ebIn(fn () => EntryTranslation::query()->where('entry_id', $entry->id)->firstOrFail()->update(['title' => 'Một tiêu đề dài hơn hẳn', 'body' => ebBody(str_repeat('dài ', 300))]));
    expect(ebTotal())->toBe(ebTrue())->toBeGreaterThan(1200);
    ebIn(fn () => EntryTranslation::query()->where('entry_id', $entry->id)->firstOrFail()->update(['body' => ['blocks' => []], 'excerpt' => null, 'focus_keyword' => null]));
    expect(ebTotal())->toBe(ebTrue())->toBeLessThan(400);
    ebIn(fn () => Entry::query()->findOrFail($entry->id)->update(['meta' => []]));
    expect(ebTotal())->toBe(ebTrue());

    // a second language, then gone
    $one = ebTotal();
    ebIn(fn () => $entry->translations()->create(['locale' => 'en', 'title' => 'Post', 'slug' => "post-{$entry->id}", 'status' => 'draft', 'body' => ebBody('Text')]));
    expect(ebTotal())->toBe(ebTrue())->toBeGreaterThan($one);
    ebIn(fn () => EntryTranslation::query()->where('locale', 'en')->firstOrFail()->delete());
    expect(ebTotal())->toBe(ebTrue())->toBe($one);
});

it('counts a row the database fills with its defaults, then the first value given to it', function (): void {
    ebIn(function (): void {
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft']);
        $translation = $entry->translations()->create(['locale' => 'vi', 'title' => 'Trang', 'slug' => 'trang', 'status' => 'draft']);
        $entry->update(['meta' => ['a' => 'b']]);                   // the same instance, never told what meta held
        $translation->update(['body' => ebBody('Trang')]);
        $translation->update(['body' => ebBody('Trang sửa lại')]);  // and again, its own last write as the old value
    });

    expect(ebTotal())->toBe(ebTrue());
});

it('counts right on a row read without the column it changes, or without its website', function (): void {
    $entry = ebIn(fn (): Entry => ebEntry());

    ebIn(fn () => EntryTranslation::query()->where('entry_id', $entry->id)->firstOrFail(['id', 'entry_id', 'locale', 'title', 'site_id'])->update(['body' => ebBody('x'), 'title' => 'Ngắn']));
    expect(ebTotal())->toBe(ebTrue());
    ebIn(fn () => Entry::query()->whereKey($entry->id)->firstOrFail(['id', 'type'])->update(['meta' => ['k' => 'v']]));
    expect(ebTotal())->toBe(ebTrue());
    ebIn(fn () => EntryTranslation::query()->where('entry_id', $entry->id)->firstOrFail(['id', 'entry_id', 'site_id', 'locale'])->delete());
    expect(ebTotal())->toBe(ebTrue())->toBe(strlen('{"k": "v"}'));
});

it('keeps counting an entry in the Trash until it is deleted for good', function (): void {
    [$a, $b] = ebIn(fn (): array => [ebEntry('A'), ebEntry('B')]);
    $both = ebTotal();

    ebIn(fn () => $a->delete());
    expect(ebTotal())->toBe($both);
    ebIn(fn () => Entry::withTrashed()->findOrFail($a->id)->restore());
    expect(ebTotal())->toBe($both);

    ebIn(fn () => $a->fresh()?->delete());
    ebIn(fn () => Entry::withTrashed()->whereKey($a->id)->firstOrFail(['id', 'site_id', 'type'])->forceDelete());
    expect(ebTotal())->toBe(ebTrue())->toBeLessThan($both)->toBeGreaterThan(0);
    ebIn(fn () => $b->fresh()?->forceDelete()); // straight away, never in the Trash
    expect(ebTotal())->toBe(0)->and(ebTrue())->toBe(0);
});

it('takes a row off once when a second request deletes the copy it had read before', function (): void {
    [$gone, $kept] = ebIn(fn (): array => [ebEntry('Xóa hai lần'), ebEntry('Còn lại')]);
    $second = ebIn(fn (): Entry => Entry::query()->findOrFail($gone->id));
    [$words, $again] = ebIn(fn (): array => [EntryTranslation::query()->where('entry_id', $kept->id)->firstOrFail(), EntryTranslation::query()->where('entry_id', $kept->id)->firstOrFail()]);

    ebIn(fn () => $gone->forceDelete());
    ebIn(fn () => $second->forceDelete());                 // alone
    $gone->exists = $second->exists = true;
    ebIn(function () use ($gone, $second): void {          // and in a chunk
        EntryBytes::purging([$gone, $second]);
        $gone->forceDelete();
        $second->forceDelete();
    });
    expect(ebTotal())->toBe(ebTrue())->toBeGreaterThan(0);

    ebIn(fn () => $words->delete());
    ebIn(fn () => $again->delete());
    expect(ebTotal())->toBe(ebTrue())->toBeGreaterThan(0);

    // of two requests at once the second waits for the row: each read of what a delete takes locks it
    $last = ebIn(fn (): Entry => ebEntry('Khóa'));
    $locks = [];
    DB::listen(function ($query) use (&$locks): void {
        if (str_contains($query->sql, 'octet_length')) {
            $locks[] = str_contains($query->sql, 'FOR UPDATE');
        }
    });
    ebIn(fn () => EntryTranslation::query()->where('entry_id', $last->id)->firstOrFail()->delete());
    ebIn(fn () => $last->forceDelete());
    expect($locks)->toBe([true, true])->and(ebTotal())->toBe(ebTrue());
});

it('measures an entry again when its first delete rolled back and its text changed since', function (): void {
    $entry = ebIn(fn (): Entry => ebEntry());
    ebIn(function () use ($entry): void {
        try {
            DB::transaction(function () use ($entry): void {
                EntryBytes::purging([$entry]);
                $entry->forceDelete();
                throw new RuntimeException('this delete fails');
            });
        } catch (RuntimeException) {
        }
    });
    expect($entry->getAttributes())->not->toHaveKey('stored_bytes');
    ebIn(fn () => EntryTranslation::query()->where('entry_id', $entry->id)->firstOrFail()->update(['title' => str_repeat('Dài hơn ', 20)]));

    $entry->exists = true;
    ebIn(fn () => $entry->forceDelete());

    expect(ebTotal())->toBe(0)->and(ebTrue())->toBe(0);
});

it('takes off the cover\'s words cleared in the other languages, and writes nothing when they have none', function (): void {
    $entry = ebIn(fn (): Entry => ebEntry());
    ebIn(function () use ($entry): void {
        foreach (['en' => 'A machinist at work', 'zh' => '工人', 'ja' => null] as $locale => $words) {
            $entry->translations()->create(['locale' => $locale, 'title' => $locale, 'slug' => "{$locale}-{$entry->id}", 'status' => 'draft', 'body' => [], 'cover_alt' => $words]);
        }
        EntryTranslation::query()->where('entry_id', $entry->id)->toBase()->update(['updated_at' => '2026-01-01 00:00:00+00']);
    });
    $before = ebTotal();

    ebIn(fn () => EntryCoverWords::clearOthers($entry, 'vi'));
    expect(ebTotal())->toBe($before - strlen('A machinist at work') - strlen('工人'))->toBe(ebTrue());
    $rows = ebIn(fn (): array => EntryTranslation::query()->where('entry_id', $entry->id)->get()
        ->mapWithKeys(fn (EntryTranslation $row): array => [$row->locale => [$row->cover_alt, $row->updated_at?->year === 2026 && $row->updated_at->month === 1]])->all());
    // the words gone and the time of the change marked, on the rows that had words alone
    expect($rows)->toEqualCanonicalizing(['vi' => ['Ảnh bìa', true], 'en' => [null, false], 'zh' => [null, false], 'ja' => [null, true]]);

    $ran = ebStatements(fn () => ebIn(fn () => EntryCoverWords::clearOthers($entry, 'vi')));
    expect(array_filter($ran['all'], fn (string $sql): bool => str_starts_with($sql, 'update')))->toBe([])->and($ran['total'])->toBe(0);
});

it('counts a legal document\'s number and issuer, and takes them off with the post', function (): void {
    $entry = ebIn(fn (): Entry => ebEntry());
    $before = ebTotal();
    $detail = fn (): LegalDocumentDetail => LegalDocumentDetail::query()->findOrFail($entry->id);

    ebIn(function () use ($entry): void {
        $row = new LegalDocumentDetail(['entry_id' => $entry->id, 'doc_number' => '15/2026/NĐ-CP', 'issuer' => 'Chính phủ', 'issued_on' => '2026-03-01', 'validity' => LegalDocumentValidity::InForce]);
        $row->site_id = 1;
        $row->save();
    });
    expect(ebTotal())->toBe(ebTrue())->toBe($before + strlen('15/2026/NĐ-CP') + strlen('Chính phủ'));
    ebIn(fn () => $detail()->update(['issuer' => 'Bộ Công Thương', 'doc_number' => null]));
    expect(ebTotal())->toBe(ebTrue())->toBe($before + strlen('Bộ Công Thương'));

    ebIn(fn () => $entry->fresh()?->forceDelete());
    expect(ebTotal())->toBe(0);
});

it('empties the Trash with one read of what a whole chunk takes', function (): void {
    $gone = ebIn(fn (): array => array_map(fn (int $i): Entry => ebEntry("Cũ {$i}"), range(1, 5)));
    ebIn(fn () => ebEntry('Còn lại'));
    ebIn(function () use ($gone): void {
        foreach ($gone as $entry) {
            $entry->delete();
        }
        Entry::onlyTrashed()->toBase()->update(['deleted_at' => now()->subDays(EntryTrash::days() + 1)]);
    });

    $ran = ebStatements(fn () => $this->artisan('entries:purge-trash')->assertSuccessful());

    expect(ebIn(fn (): int => Entry::withTrashed()->count()))->toBe(1)
        ->and(ebTotal())->toBe(ebTrue())->toBeGreaterThan(0)
        ->and(count(array_filter($ran['all'], fn (string $sql): bool => str_contains($sql, 'octet_length'))))->toBe(1);
});

it('adds nothing for a write whose savepoint rolled back', function (): void {
    $entry = ebIn(fn (): Entry => ebEntry());
    $before = ebTotal();

    ebIn(function () use ($entry): void {
        foreach ([fn () => ebEntry('Không lưu'), fn () => $entry->fresh()?->forceDelete()] as $work) {
            try {
                DB::transaction(function () use ($work): void {
                    $work();
                    throw new RuntimeException('this row fails');
                });
            } catch (RuntimeException) {
            }
        }
    });

    expect(ebTotal())->toBe($before)->toBe(ebTrue());
});

it('asks nothing for a save that changes no counted text, and at most two statements for one that does', function (): void {
    $entry = ebIn(fn (): Entry => ebEntry());

    $quiet = ebStatements(fn () => ebIn(function () use ($entry): void {
        Entry::query()->findOrFail($entry->id)->update(['position' => 9]);
        EntryTranslation::query()->where('entry_id', $entry->id)->firstOrFail()->update(['slug' => 'dia-chi-moi', 'body' => ebBody('Nội dung')]);
    }));
    expect($quiet['total'])->toBe(0);

    $edit = ebStatements(fn () => ebIn(fn () => EntryTranslation::query()->where('entry_id', $entry->id)->firstOrFail()->update(['title' => 'Mới', 'body' => ebBody('Khác')])));
    expect($edit['total'])->toBe(1); // the upsert at the commit, after the one that checks the website
});

it('never moves another website\'s total', function (): void {
    ebIn(fn () => ebEntry());
    expect(ebTotal(2))->toBe(0);
    $first = ebTotal();
    ebIn(fn () => ebEntry('Website khác'), 2);

    expect(ebTotal())->toBe($first)->toBe(ebTrue())
        ->and(ebTotal(2))->toBe(ebTrue(2));
});

it('leaves nothing for the nightly recount after a mixed series of writes', function (): void {
    $editor = User::factory()->create();
    ebIn(fn () => grantRole($editor, 'eb-editor', ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish', 'entries.delete.any']));
    app(TeamContext::class)->forget();
    $editor = $editor->fresh();

    $page = ebIn(fn (): Entry => ebEntry('Trang', 'page'));
    $copy = ebIn(fn (): Entry => app(DuplicateEntry::class)->handle($page->fresh(), $editor));
    ebIn(fn () => app(PublishEntry::class)->handle($page->fresh(), 'vi', $editor));
    ebIn(fn () => $copy->translations()->firstOrFail()->update(['body' => ebBody('Bản sao đã sửa'), 'seo_title' => null]));
    ebIn(fn () => $page->fresh()?->delete());
    ebIn(fn () => Entry::withTrashed()->findOrFail($page->id)->restore());
    ebIn(fn () => $copy->fresh()?->forceDelete());
    ebIn(fn () => ebEntry('Website 2'), 2);

    expect(ebTotal())->toBeGreaterThan(200);
    $this->artisan('counters:reconcile')->expectsOutputToContain('corrected 0')->assertSuccessful();
});

it('fills the total of a website that had content before it was counted, and corrects a drifted one', function (): void {
    ebIn(fn () => ebEntry());
    ebIn(fn () => ebEntry('Website 2'), 2);
    DB::connection('pgsql_admin')->table('site_counters')->where('metric', EntryBytes::METRIC)->where('site_id', 1)->delete();
    ebIn(fn () => app(SiteCounters::class)->add(EntryBytes::METRIC, 77), 2);
    expect(ebTotal())->toBe(0);

    $this->artisan('counters:reconcile')->expectsOutputToContain('corrected 2')->assertSuccessful();

    expect(ebTotal())->toBe(ebTrue())->toBeGreaterThan(0)
        ->and(ebTotal(2))->toBe(ebTrue(2));
});
