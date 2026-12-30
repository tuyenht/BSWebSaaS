<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Cms\Actions\OpenLegalDocumentSection;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Actions\SaveLegalDocument;
use App\Modules\Cms\Data\LegalDocumentData;
use App\Modules\Cms\Enums\LegalDocumentValidity;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\EntryRevision;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\LegalDocumentDetail;
use App\Modules\Cms\Models\MemberCategoryScope;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\LegalDocumentFiles;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Support\Bytes;
use App\Modules\Storefront\EdgeCache\PurgeEdgeHosts;
use App\Modules\Storefront\EdgeCache\PurgeEdgeLine;
use App\Modules\Storefront\EdgeCache\PurgePlanEdgeCache;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Workflow\Actions\InstantiateWorkflow;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
 * «Thông tin văn bản» and «Tệp văn bản» in the post editor: which posts have the two cards, and what every
 * way of saving a post does with the document's facts and files. A refusal writes nothing at all, keeps what
 * was typed and says why beside the box.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    $this->withoutMiddleware(PreventRequestForgery::class);
    foreach ([1, 2] as $site) {
        ldeSwitch($site, true);
        app(Tenancy::class)->enter($site, fn (): bool => app(OpenLegalDocumentSection::class)->handle());
    }
});

function ldeSwitch(int $siteId, bool $on): void
{
    DB::connection('pgsql_admin')->table('site_features')->upsert(
        [['site_id' => $siteId, 'feature_key' => LegalDocumentSection::FEATURE, 'value' => $on ? 'true' : 'false', 'created_at' => now(), 'updated_at' => now()]],
        ['site_id', 'feature_key'],
        ['value', 'updated_at'],
    );
}

/** @param  list<string>  $without  permissions of an editor this member lacks */
function ldeMember(string $role = 'editor', array $without = [], array $more = []): User
{
    $user = User::factory()->create();
    grantRole($user, $role, array_values(array_unique([...array_diff(
        ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish', 'entries.delete.any', 'media.view', 'media.upload'], $without,
    ), ...$more])));

    return $user->fresh();
}

function ldeKind(string $name = 'Quyết định'): Taxonomy
{
    $root = ContentSection::query()->where('key', LegalDocumentSection::KEY)->firstOrFail()->taxonomy_id;

    return Taxonomy::query()->where('parent_id', $root)
        ->whereHas('translations', fn ($t) => $t->where('locale', 'vi')->where('name', $name))->firstOrFail();
}

/** A draft filed under $category, with a written body. */
function ldePost(Taxonomy $category, string $title = 'Quy chế làm việc', array $more = []): Entry
{
    $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => [], ...$more]);
    $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => 'vb-'.$entry->id, 'status' => 'draft',
        'body' => ['blocks' => [['type' => 'richtext_html', 'props' => ['html' => '<p>Nội dung.</p>']]]]]);
    $entry->assignCategories([$category->id]);

    return $entry->fresh();
}

/** A draft document with its three facts: 15/QĐ of «Công ty Mẫu», 2026 (other ones when named). */
function ldeDoc(User $user, string $number = '15/QĐ', string $issued = '2026-03-01', string $issuer = 'Công ty Mẫu', array $more = []): Entry
{
    $entry = ldePost(ldeKind(), 'Quy chế '.$number, $more);
    ldeFacts($entry, $user, $number, $issued, $issuer);

    return $entry->fresh();
}

/** Facts written past the editor, as another member's save would. */
function ldeFacts(Entry $entry, User $user, string $number, string $issued = '2026-03-01', string $issuer = 'Công ty Mẫu'): void
{
    app(SaveLegalDocument::class)->handle($entry->fresh(), new LegalDocumentData($number, CarbonImmutable::parse($issued), $issuer, null, LegalDocumentValidity::InForce), $user);
}

/** A document on the website. */
function ldeLive(User $publisher, string $number = '15/QĐ', array $more = []): Entry
{
    $entry = ldeDoc($publisher, $number, more: $more);
    app(PublishEntry::class)->handle($entry, 'vi', $publisher);

    return $entry->fresh();
}

function ldeFile(string $slug, string $mime = 'application/pdf', int $size = 2048): Media
{
    return Media::query()->create([
        'collection' => 'library', 'slug' => $slug, 'hash' => hash('sha256', app(CurrentSite::class)->id().$slug),
        'storage_key' => 's'.app(CurrentSite::class)->id()."/library/{$slug}-abcdef123456.bin", 'disk' => 'r2',
        'original_filename' => "{$slug}.pdf", 'mime' => $mime, 'size' => $size,
    ]);
}

/** @param  list<Media>  $files */
function ldeAttach(Entry $entry, array $files, User $user): void
{
    app(LegalDocumentFiles::class)->sync($entry->fresh(), array_map(static fn (Media $file): string => $file->ulid, $files), $user);
}

/** @return list<string> the stored files, the main one first */
function ldeFilesOf(Entry $entry): array
{
    return array_column(app(LegalDocumentFiles::class)->of([$entry->id])[$entry->id] ?? [], 'ulid');
}

/** @return list<string|null>|null number, day issued, issuer, validity as stored */
function ldeStored(Entry $entry): ?array
{
    $facts = LegalDocumentDetail::query()->find($entry->id);

    return $facts === null ? null : [$facts->doc_number, $facts->issued_on?->toDateString(), $facts->issuer, $facts->validity->value];
}

function ldeOpen(User $user, Entry $entry, ?string $locale = null): mixed
{
    return Livewire::actingAs($user)->test(Editor::class, ['ulid' => $entry->ulid, ...($locale === null ? [] : ['locale' => $locale])]);
}

function ldeNew(User $user): mixed
{
    return Livewire::actingAs($user)->test(Editor::class, ['section' => LegalDocumentSection::KEY]);
}

/** A picked file, through the shared picker as the card opens it. */
function ldePick(mixed $editor, Media $file, string $replace = ''): mixed
{
    return $editor->call('openLegalPicker', $replace)->call('pickImage', $file->id);
}

/** What the last answer makes the browser do. */
function ldeScript(mixed $editor): string
{
    return (string) json_encode($editor->effects['xjs'] ?? [], JSON_UNESCAPED_SLASHES);
}

/** Whether the last answer moves the caret. */
function ldeMovesCaret(mixed $editor): bool
{
    return str_contains(ldeScript($editor), 'focus(');
}

/** Every save of a text is refused at its write, after the post's own row: while $on. */
function ldeRefuseTexts(bool &$on): void
{
    EntryTranslation::saved(function () use (&$on): void {
        if ($on) {
            throw ValidationException::withMessages(['workflow' => 'Từ chối ở giữa chừng.']);
        }
    });
}

/** What the editor of a document keeps on the device, as the browser's own code makes it (tests/js/admin-kept.test.mjs). */
function ldeKept(): array
{
    return json_decode((string) file_get_contents(base_path('tests/Fixtures/kept-legal.json')), true, flags: JSON_THROW_ON_ERROR)['kept'];
}

/** An ordinary section of posts, «Tin tức»; its category. */
function ldeNews(): Taxonomy
{
    $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 90]);
    $category->translations()->create(['locale' => 'vi', 'name' => 'Tin tức', 'slug' => 'tin-tuc']);
    ContentSection::query()->create(['key' => 'posts', 'label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $category->id, 'permission_prefix' => 'entries', 'sort_order' => 1]);
    SiteSetting::query()->create(['group_name' => 'permalinks', 'key' => 'posts', 'value' => ['pattern' => 'category']]);

    return $category;
}

describe('the cards', function (): void {
    it('draws them for a document in the place of «Chuyên mục», «Mô tả ngắn» and «Ảnh đại diện», and for no other post', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();

            ldeOpen($user, ldeDoc($user))
                ->assertSeeHtml('data-legal-facts')->assertSeeHtml('data-legal-files')
                ->assertSee('Trích yếu (tên văn bản)')
                ->assertSet('legalNumber', '15/QĐ')->assertSet('legalIssued', '2026-03-01')->assertSet('legalIssuer', 'Công ty Mẫu')
                ->assertDontSeeHtml('id="entry-cat-h"')->assertDontSeeHtml('id="entry-cover-h"')
                ->assertDontSeeHtml('id="entry-seo-excerpt"');

            ldeOpen($user, ldePost(ldeNews(), 'Khai trương'))
                ->assertDontSeeHtml('data-legal-facts')->assertDontSeeHtml('data-legal-files')
                ->assertDontSee('Trích yếu (tên văn bản)')
                ->assertSeeHtml('id="entry-cat-h"')->assertSeeHtml('id="entry-cover-h"')
                ->assertSeeHtml('id="entry-seo-excerpt"');
        });
    });

    it('draws none of them while the website does not have the section, and keeps what is stored', function (): void {
        $entry = app(Tenancy::class)->enter(1, fn (): Entry => ldeDoc(ldeMember()));
        ldeSwitch(1, false);
        app()->forgetInstance(Entitlement::class);

        app(Tenancy::class)->enter(1, function () use ($entry): void {
            ldeOpen(User::query()->latest('id')->firstOrFail(), $entry)
                ->assertDontSeeHtml('data-legal-facts')
                ->call('setLegalType', ldeKind('Thông báo')->ulid)->assertNotFound();

            expect(ldeStored($entry))->toBe(['15/QĐ', '2026-03-01', 'Công ty Mẫu', 'in_force']);
        });
    });

    it('keeps the stored cover and the other categories, though their cards are not drawn', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            $cover = ldeFile('bia', 'image/png');
            $entry = ldeDoc($user, more: ['cover_media_id' => $cover->id]);
            $entry->assignCategories([ldeKind('Quyết định')->id, ldeKind('Kế hoạch')->id]);

            ldeOpen($user, $entry)
                ->call('setLegalType', ldeKind('Thông báo')->ulid)->assertReturned(ldeKind('Thông báo')->ulid)
                ->set('legalNumber', '16/TB')->call('save')->assertHasNoErrors();

            $order = $entry->taxonomies()->orderByPivot('position')->pluck('taxonomies.id')->map(intval(...))->all();
            expect($entry->fresh()->cover_media_id)->toBe($cover->id)
                ->and($order)->toBe([ldeKind('Thông báo')->id, ldeKind('Kế hoạch')->id])
                ->and(ldeStored($entry)[0])->toBe('16/TB');
        });
    });

    it('takes no type from outside the section, and none by an id', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            $news = ldeNews();
            $entry = ldeDoc($user);

            ldeOpen($user, $entry)->call('setLegalType', $news->ulid)->assertNotFound();
            ldeOpen($user, $entry)->call('setLegalType', (string) ldeKind('Thông báo')->id)->assertNotFound();
            expect($entry->taxonomies()->pluck('taxonomies.id')->map(intval(...))->all())->toBe([ldeKind()->id]);
        });
    });

    it('reads nothing of documents when an ordinary post opens, and as much for many files as for one', function (): void {
        [$user, $plain, $one, $many] = app(Tenancy::class)->enter(1, function (): array {
            $user = ldeMember();
            $one = ldeDoc($user, '1/QĐ');
            $many = ldeDoc($user, '2/QĐ');
            ldeAttach($one, [ldeFile('t-0')], $user);
            ldeAttach($many, array_map(static fn (int $n): Media => ldeFile('n-'.$n), range(1, 12)), $user);

            return [$user, ldePost(ldeNews(), 'Khai trương'), $one, $many];
        });
        $sql = function (Entry $entry) use ($user): array {
            app()->forgetScopedInstances();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($user)->get("http://a.test/admin/content/{$entry->ulid}/edit")->assertOk();
            $log = DB::getQueryLog();
            DB::disableQueryLog();

            return $log;
        };
        $sql($one);   // the first draw fills what every later one reuses

        $about = array_filter($sql($plain), static fn (array $query): bool => str_contains($query['query'], 'legal_document_details') || in_array(LegalDocumentFiles::COLLECTION, $query['bindings'], true));
        expect($about)->toBe([])
            ->and(count($sql($many)))->toBe(count($sql($one)));
    });

    it('opens for no one without the right to change the post, nor for another website', function (): void {
        [$viewer, $editor, $here] = app(Tenancy::class)->enter(1, function (): array {
            $editor = ldeMember();

            return [ldeMember('viewer', ['entries.create', 'entries.edit.any', 'entries.publish', 'entries.delete.any']), $editor, ldeDoc($editor)];
        });
        app(TeamContext::class)->forget();
        $there = app(Tenancy::class)->enter(2, fn (): Entry => ldePost(ldeKind()));

        $this->actingAs($viewer)->get("http://a.test/admin/content/{$here->ulid}/edit")->assertForbidden();
        $this->actingAs($editor)->get("http://a.test/admin/content/{$there->ulid}/edit")->assertNotFound();
    });
});

describe('saving a draft', function (): void {
    it('stores the facts, changes them, and lets a draft lose them again', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            $entry = ldePost(ldeKind());

            $editor = ldeOpen($user, $entry)
                ->set('legalNumber', '  15/QĐ ')->set('legalIssued', '2026-03-01')->set('legalIssuer', 'Công ty Mẫu')
                ->set('legalEffective', '2026-04-01')->set('legalValidity', 'partial')
                ->call('save')->assertHasNoErrors()->assertSet('legalNumber', '15/QĐ')->assertViewHas('changes', 0);
            expect(ldeStored($entry))->toBe(['15/QĐ', '2026-03-01', 'Công ty Mẫu', 'partial'])
                ->and(LegalDocumentDetail::query()->findOrFail($entry->id)->effective_on?->toDateString())->toBe('2026-04-01');

            $editor->set('legalNumber', '16/QĐ')->call('save')->assertHasNoErrors();
            expect(ldeStored($entry)[0])->toBe('16/QĐ');

            $editor->set('legalNumber', '')->set('legalIssued', '')->set('legalIssuer', '')->call('save')->assertHasNoErrors();
            expect(ldeStored($entry))->toBe([null, null, null, 'partial']);
        });
    });

    it('refuses a day after today, a day that is none and a state that is none, writing nothing', function (string $box, Closure $value, string $why): void {
        app(Tenancy::class)->enter(1, function () use ($box, $value, $why): void {
            $user = ldeMember();
            $entry = ldeDoc($user);

            $editor = ldeOpen($user, $entry)->set('title', 'Tên mới')->set($box, $value())->call('save')
                ->assertHasErrors([$box])->assertSee(__('legal_documents.ed.'.$why))
                ->assertSet($box, $value())->assertSet('title', 'Tên mới');

            expect(ldeStored($entry))->toBe(['15/QĐ', '2026-03-01', 'Công ty Mẫu', 'in_force'])
                ->and($entry->fresh()->translationFor('vi')->title)->toBe('Quy chế 15/QĐ')
                ->and(ldeScript($editor))->toContain('entry-legal-'.strtolower(substr($box, 5)));
        });
    })->with([
        'issued after today' => ['legalIssued', fn (): string => now()->addDays(2)->toDateString(), 'future'],
        'no such day' => ['legalEffective', fn (): string => '2026-02-30', 'day_invalid'],
        'no such state' => ['legalValidity', fn (): string => 'lost', 'validity_invalid'],
    ]);

    it('says a day after today as soon as the box is left', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();

            ldeOpen($user, ldeDoc($user))->set('legalIssued', now()->addDays(2)->toDateString())->call('checkLegal')
                ->assertHasErrors(['legalIssued'])
                ->set('legalIssued', '2026-03-02')->call('checkLegal')->assertHasNoErrors();
        });
    });

    it('refuses a number this website already has, in a sentence that opens the other document', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            $other = ldeDoc($user, '15/QĐ');
            $entry = ldeDoc($user, '16/QĐ');

            $editor = ldeOpen($user, $entry)->set('title', 'Tên mới')->set('legalNumber', '15/qđ')->call('save')
                ->assertHasErrors(['legalNumber'])->assertSeeHtml('id="entry-legal-dup"')
                ->assertSee(__('legal_documents.ed.open_other'))->assertSeeHtml('/admin/content/'.$other->ulid.'/edit')
                ->assertSet('legalNumber', '15/qđ')->assertSet('title', 'Tên mới');

            expect(ldeStored($entry)[0])->toBe('16/QĐ')
                ->and($entry->fresh()->translationFor('vi')->title)->toBe('Quy chế 16/QĐ')
                ->and(ldeScript($editor))->toContain('entry-legal-number');

            // another number: the sentence goes and the save goes through
            $editor->set('legalNumber', '17/QĐ')->call('save')->assertHasNoErrors()->assertSet('legalClash', null);
            expect(ldeStored($entry)[0])->toBe('17/QĐ');
        });
    });

    it('says the number is taken without a link to a member who may not open that document', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $other = ldeDoc(ldeMember(), '15/QĐ');
            $own = ldeMember('writer', ['entries.edit.any', 'entries.publish', 'entries.delete.any'], ['entries.edit.own']);
            $entry = ldePost(ldeKind(), 'Của tôi', ['author_id' => $own->id]);

            ldeOpen($own, $entry)->set('legalNumber', '15/QĐ')->set('legalIssued', '2026-05-05')->set('legalIssuer', 'Công ty Mẫu')
                ->call('checkLegal')
                ->assertSeeHtml('id="entry-legal-dup"')->assertDontSee(__('legal_documents.ed.open_other'))
                ->assertDontSeeHtml($other->ulid);
        });
    });

    it('says a document in the Trash still holds its number, and opens the Trash', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            ldeDoc($user, '15/QĐ')->delete();
            $entry = ldeDoc($user, '16/QĐ');

            ldeOpen($user, $entry)->set('legalNumber', '15/QĐ')->call('save')
                ->assertHasErrors(['legalNumber'])->assertSee('đang ở Thùng rác')->assertSee(__('legal_documents.ed.open_trash'));
            expect(ldeStored($entry)[0])->toBe('16/QĐ');
        });
    });

    it('takes a number another website has', function (): void {
        app(Tenancy::class)->enter(2, fn (): Entry => ldeDoc(ldeMember(), '15/QĐ'));
        app(TeamContext::class)->forget();

        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            $entry = ldeDoc($user, '16/QĐ');
            ldeOpen($user, $entry)->set('legalNumber', '15/QĐ')->call('checkLegal')->assertSet('legalClash', null)
                ->call('save')->assertHasNoErrors();
            expect(ldeStored($entry)[0])->toBe('15/QĐ');
        });
    });

    it('suggests the issuers of this website only', function (): void {
        app(Tenancy::class)->enter(2, fn (): Entry => ldeDoc(ldeMember(), '1/QĐ', issuer: 'Công ty Khác'));
        app(TeamContext::class)->forget();

        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            ldeOpen($user, ldeDoc($user))->call('legalIssuerNames')->assertReturned(['Công ty Mẫu']);
        });
    });
});

describe('a new document', function (): void {
    it('is stored with its type, facts and files in one save', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            $file = ldeFile('quyet-dinh');

            $editor = ldePick(ldeNew($user)->set('title', 'Quy chế mới')->call('setLegalType', ldeKind()->ulid), $file)
                ->set('legalNumber', '15/QĐ')->set('legalIssued', '2026-03-01')->set('legalIssuer', 'Công ty Mẫu')
                ->call('save')->assertHasNoErrors();

            $entry = Entry::query()->where('ulid', $editor->get('ulid'))->firstOrFail();
            expect(ldeStored($entry))->toBe(['15/QĐ', '2026-03-01', 'Công ty Mẫu', 'in_force'])
                ->and(ldeFilesOf($entry))->toBe([$file->ulid])
                ->and($entry->taxonomies()->pluck('taxonomies.id')->map(intval(...))->all())->toBe([ldeKind()->id]);
        });
    });

    it('refused leaves no post behind, and the next save makes one', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            ldeDoc($user, '15/QĐ');
            $posts = Entry::query()->count();

            $editor = ldeNew($user)->set('title', 'Quy chế mới')->call('setLegalType', ldeKind()->ulid)
                ->set('legalNumber', '15/QĐ')->set('legalIssued', '2026-04-01')->set('legalIssuer', 'Công ty Mẫu')
                ->call('save')->assertHasErrors(['legalNumber'])
                ->assertSet('ulid', null)->assertSet('title', 'Quy chế mới')->assertSet('legalIssued', '2026-04-01');
            expect(Entry::query()->count())->toBe($posts);

            $editor->set('legalNumber', '16/QĐ')->call('save')->assertHasNoErrors();
            expect(Entry::query()->count())->toBe($posts + 1)->and($editor->get('ulid'))->not->toBeNull();
        });
    });

    it('is filed by a member limited to one type under that type, and no other', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            MemberCategoryScope::query()->create(['user_id' => $user->id, 'taxonomy_id' => ldeKind()->id]);
            app(CategoryScopes::class)->forget();

            $editor = ldeNew($user)->assertSeeHtml('data-legal-facts')
                ->assertViewHas('legalCard', fn (array $card): bool => array_column($card['types'], 'ulid') === [ldeKind()->ulid] && $card['type'] === ldeKind()->ulid)
                ->set('title', 'Quy chế mới')->set('legalNumber', '15/QĐ')->call('save')->assertHasNoErrors();
            $entry = Entry::query()->where('ulid', $editor->get('ulid'))->firstOrFail();
            expect(ldeStored($entry)[0])->toBe('15/QĐ');

            ldeOpen($user, $entry)->call('setLegalType', ldeKind('Thông báo')->ulid)->assertForbidden();
            expect($entry->taxonomies()->pluck('taxonomies.id')->map(intval(...))->all())->toBe([ldeKind()->id]);
        });
    });
});

describe('the files', function (): void {
    it('keeps the order shown: added, replaced in its place, made the main one, taken off and back', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            $entry = ldeDoc($user);
            [$a, $b, $c, $d] = array_map(ldeFile(...), ['tep-a', 'tep-b', 'tep-c', 'tep-d']);

            $editor = ldeOpen($user, $entry);
            foreach ([$a, $b, $c] as $file) {
                ldePick($editor, $file)->assertHasNoErrors();
            }
            ldePick($editor, $d, $b->ulid)->assertSet('legalFiles', [$a->ulid, $d->ulid, $c->ulid]);
            $editor->call('makeMainLegalFile', $c->ulid)->assertSet('legalFiles', [$c->ulid, $a->ulid, $d->ulid])
                ->call('dropLegalFile', $a->ulid)->assertSet('legalFiles', [$c->ulid, $d->ulid])
                ->assertSeeHtml('id="entry-legal-undo"');
            expect(ldeScript($editor))->toContain('entry-legal-undo')
                ->and(ldeFilesOf($entry))->toBe([]);   // nothing is stored before the save

            $editor->call('undoLegalFile')->assertSet('legalFiles', [$c->ulid, $a->ulid, $d->ulid])
                ->call('save')->assertHasNoErrors()->assertViewHas('changes', 0);
            expect(ldeFilesOf($entry))->toBe([$c->ulid, $a->ulid, $d->ulid])
                ->and(ldeStored($entry)[0])->toBe('15/QĐ');

            // a draft that saved by itself still offers the file back, in its place
            $editor->call('dropLegalFile', $c->ulid)->assertSee('Đã bỏ tệp «tep-c.pdf» (chưa bỏ hẳn cho tới khi lưu).')
                ->call('autosave')->assertHasNoErrors()->assertSeeHtml('id="entry-legal-undo"')
                ->assertSee('Đã bỏ tệp «tep-c.pdf». Muốn đưa tệp trở lại, hãy bấm «Hoàn tác».')->assertDontSee('chưa bỏ hẳn cho tới khi lưu');
            expect(ldeFilesOf($entry))->toBe([$a->ulid, $d->ulid]);
            $editor->call('undoLegalFile')->call('autosave')->assertHasNoErrors();
            expect(ldeFilesOf($entry))->toBe([$c->ulid, $a->ulid, $d->ulid]);

            $editor->call('dropLegalFile', $c->ulid)->call('save')->assertHasNoErrors();
            expect(ldeFilesOf($entry))->toBe([$a->ulid, $d->ulid])
                ->and(Media::query()->whereKey($c->id)->exists())->toBeTrue();   // it stays in the library
        });
    });

    it('offers no file back once the live document is updated without it', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            $entry = ldeLive($user);
            ldeAttach($entry, [$main = ldeFile('tep-chinh'), $annex = ldeFile('phu-luc')], $user);

            $editor = ldeOpen($user, $entry)->call('dropLegalFile', $annex->ulid)->assertSee('Đã bỏ tệp «phu-luc.pdf» (chưa bỏ hẳn cho tới khi lưu).');
            expect(ldeFilesOf($entry))->toBe([$main->ulid, $annex->ulid]);
            $editor->call('publish')->assertHasNoErrors()->assertSet('legalUndo', null)->assertDontSee('chưa bỏ hẳn cho tới khi lưu');
            expect(ldeFilesOf($entry))->toBe([$main->ulid])->and($entry->fresh()->status)->toBe('published');
        });
    });

    it('takes no file of a wrong kind, too heavy or already there, and says which', function (string $slug, string $mime, int $size, string $why): void {
        app(Tenancy::class)->enter(1, function () use ($slug, $mime, $size, $why): void {
            $user = ldeMember();
            $entry = ldeDoc($user);
            ldeAttach($entry, [$there = ldeFile('da-co')], $user);
            $file = $slug === 'da-co' ? $there : ldeFile($slug, $mime, $size);

            $editor = ldePick(ldeOpen($user, $entry), $file)->assertHasErrors(['legalFiles'])->assertSet('legalFiles', [$there->ulid]);
            expect($editor->errors()->first('legalFiles'))->toStartWith('Tệp «'.$file->downloadName().'»')
                ->toBe(__('legal_documents.ed.file_'.$why, ['name' => $file->downloadName(), 'size' => Bytes::size($file->size)]));
        });
    })->with([
        'a video' => ['phim', 'video/mp4', 2048, 'type'],
        'eleven megabytes' => ['nang', 'application/pdf', 11 * 1024 * 1024, 'size'],
        'twice' => ['da-co', 'application/pdf', 2048, 'twice'],
    ]);

    it('takes twenty, then says to take one off', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            $entry = ldeDoc($user);
            ldeAttach($entry, array_map(static fn (int $n): Media => ldeFile('n-'.$n), range(1, LegalDocumentFiles::MAX_FILES)), $user);

            ldeOpen($user, $entry)->assertSee(__('legal_documents.ed.files_full'))
                ->call('openLegalPicker')->assertHasErrors(['legalFiles'])->assertSet('showImagePicker', false);
        });
    });

    it('moves the caret to the name of the card while the button that adds a file is locked or not drawn', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            $entry = ldeDoc($user);
            $files = array_map(static fn (int $n): Media => ldeFile('n-'.$n), range(1, LegalDocumentFiles::MAX_FILES));
            ldeAttach($entry, array_slice($files, 1), $user);

            // the twentieth file locks the button
            $editor = ldePick(ldeOpen($user, $entry), $files[0])->assertHasNoErrors()->assertSeeHtml('id="entry-legal-files-h" tabindex="-1"');
            expect(ldeScript($editor))->toContain('entry-legal-files-h')->not->toContain('entry-legal-add');
            $editor->call('makeMainLegalFile', $files[3]->ulid);
            expect(ldeScript($editor))->toContain('entry-legal-files-h')->not->toContain('entry-legal-add');
            $editor->call('dropLegalFile', $files[5]->ulid)->call('undoLegalFile')->assertCount('legalFiles', LegalDocumentFiles::MAX_FILES);
            expect(ldeScript($editor))->toContain('entry-legal-files-h')->not->toContain('entry-legal-add');

            // a member who may not see the library has no such button
            $writer = ldeOpen(ldeMember('writer', ['media.view', 'media.upload']), $entry)->call('makeMainLegalFile', $files[4]->ulid);
            expect(ldeScript($writer))->toContain('entry-legal-files-h')->not->toContain('entry-legal-add');
        });
    });

    it('moves the caret to the name of the card while the edits of a live document wait for approval', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            $entry = ldeLive($user);
            ldeAttach($entry, [$file = ldeFile('chinh')], $user);

            $held = ldeOpen(ldeMember('writer', ['entries.publish']), $entry->fresh())->assertViewHas('legalCard', fn (array $card): bool => $card['read'])
                ->call('dropLegalFile', $file->ulid)->call('undoLegalFile');
            expect(ldeScript($held))->toContain('entry-legal-files-h')->not->toContain('entry-legal-add');

            $own = ldeOpen($user, $entry->fresh())->call('dropLegalFile', $file->ulid)->call('undoLegalFile');
            expect(ldeScript($own))->toContain('entry-legal-add');
        });
    });

    it('reads the reason a file was not taken with the button that adds one', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();

            ldePick(ldeOpen($user, ldeDoc($user))->assertSeeHtml('aria-describedby="entry-legal-add-h"'), ldeFile('phim', 'video/mp4'))
                ->assertSeeHtml('id="entry-legal-files-e"')
                ->assertSeeHtml('aria-describedby="entry-legal-add-h entry-legal-files-e"');
        });
    });

    it('takes no file of another website, nor a list sent from the browser', function (): void {
        $theirs = app(Tenancy::class)->enter(2, fn (): Media => ldeFile('cua-ho'));

        app(Tenancy::class)->enter(1, function () use ($theirs): void {
            $user = ldeMember();
            $entry = ldeDoc($user);
            ldePick(ldeOpen($user, $entry), $theirs)->assertSet('legalFiles', []);
            expect(fn () => ldeOpen($user, $entry)->set('legalFiles', [$theirs->ulid]))->toThrow(CannotUpdateLockedPropertyException::class);
        });
    });

    it('refuses a file that went to the Trash meanwhile, writing neither the text nor the facts', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            $entry = ldeDoc($user);
            $file = ldeFile('sap-xoa');

            $editor = ldePick(ldeOpen($user, $entry), $file)->set('title', 'Tên mới')->set('legalNumber', '16/QĐ');
            $file->delete();
            $editor->call('save')->assertHasErrors(['legalFiles'])->assertSee(__('legal_documents.file_missing'))
                ->assertSet('title', 'Tên mới')->assertSet('legalNumber', '16/QĐ')->assertSet('legalFiles', [$file->ulid]);

            expect(ldeStored($entry)[0])->toBe('15/QĐ')
                ->and(ldeFilesOf($entry))->toBe([])
                ->and($entry->fresh()->translationFor('vi')->title)->toBe('Quy chế 15/QĐ');
        });
    });

    it('opens the picker for no one who may not see the library', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember('writer', ['media.view', 'media.upload']);
            ldeOpen($user, ldeDoc($user))->assertDontSeeHtml('id="entry-legal-add"')->call('openLegalPicker')->assertForbidden();
        });
    });
});

describe('a save by itself', function (): void {
    it('stores the facts, and refused keeps the text, takes no focus and leaves the errors shown as they were', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            ldeDoc($user, '15/QĐ');
            $entry = ldeDoc($user, '16/QĐ');

            $editor = ldeOpen($user, $entry)->set('legalNumber', '17/QĐ')->call('autosave')->assertHasNoErrors();
            expect(ldeStored($entry)[0])->toBe('17/QĐ');

            $editor->set('title', 'Tên mới')->set('legalNumber', '15/QĐ')->call('autosave')
                ->assertHasNoErrors()->assertSeeHtml('id="entry-legal-dup"')
                ->assertSet('title', 'Tên mới')->assertSet('legalNumber', '15/QĐ');
            expect(ldeStored($entry)[0])->toBe('17/QĐ')
                ->and($entry->fresh()->translationFor('vi')->title)->toBe('Quy chế 16/QĐ')
                ->and(ldeScript($editor))->not->toContain('entry-legal-number');
        });
    });

    it('says that a file is gone, as nothing else would, and moves no caret', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            $entry = ldeDoc($user);
            $file = ldeFile('sap-xoa');

            $editor = ldePick(ldeOpen($user, $entry), $file)->set('title', 'Tên mới');
            $file->delete();
            $editor->call('autosave')->assertHasErrors(['legalFiles'])->assertSee(__('legal_documents.file_missing'))->assertSet('title', 'Tên mới');
            expect(ldeMovesCaret($editor))->toBeFalse()
                ->and($entry->fresh()->translationFor('vi')->title)->toBe('Quy chế 15/QĐ');
        });
    });

    it('refused on a new document makes no post', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            ldeDoc($user, '15/QĐ');
            $posts = Entry::query()->count();

            ldeNew($user)->set('title', 'Quy chế mới')->call('setLegalType', ldeKind()->ulid)
                ->set('legalNumber', '15/QĐ')->set('legalIssued', '2026-04-01')->set('legalIssuer', 'Công ty Mẫu')
                ->call('autosave')->assertSet('ulid', null)->assertSet('title', 'Quy chế mới');
            expect(Entry::query()->count())->toBe($posts);
        });
    });
});

describe('going on the website', function (): void {
    it('publishes nothing and saves nothing while something is missing, names it and goes to the first box', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            $entry = ldePost(ldeKind());

            $editor = ldeOpen($user, $entry)->set('title', 'Tên mới')->set('legalIssued', '2026-03-01')->call('publish')
                ->assertSee('Còn thiếu số hiệu, cơ quan ban hành.')
                ->assertDispatched('bs-toast', text: __('legal_documents.ed.t_missing'))
                ->assertSet('status', 'draft')->assertSet('legalIssued', '2026-03-01');
            expect(ldeScript($editor))->toContain('entry-legal-number')
                ->and($entry->fresh()->status)->toBe('draft')
                ->and($entry->fresh()->translationFor('vi')->title)->toBe('Quy chế làm việc')
                ->and(ldeStored($entry))->toBeNull();

            $editor->set('legalNumber', '15/QĐ')->set('legalIssuer', 'Công ty Mẫu')->call('publish')
                ->assertHasNoErrors()->assertSet('status', 'published')->assertDontSeeHtml('id="entry-legal-miss"');
            expect($entry->fresh()->status)->toBe('published')->and(ldeStored($entry)[0])->toBe('15/QĐ');
        });
    });

    it('names a missing summary beside the box it is typed in', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();

            $editor = ldeOpen($user, ldeDoc($user))->set('title', '')->call('publish')->assertSeeHtml('id="entry-legal-miss"');
            expect($editor->html())->toMatch('/aria-describedby="entry-title-c [^"]*entry-legal-miss[^"]*"\\s+aria-invalid="true"/');
        });
    });

    it('asks for the type too, first of all', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $editor = ldeNew(ldeMember())->set('title', 'Quy chế mới')
                ->set('legalNumber', '15/QĐ')->set('legalIssued', '2026-03-01')->set('legalIssuer', 'Công ty Mẫu')
                ->call('publish')->assertSee('Còn thiếu loại văn bản.')->assertSet('ulid', null);
            expect(ldeScript($editor))->toContain('entry-legal-type');
        });
    });

    it('publishes no number that is taken', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            ldeDoc($user, '15/QĐ');
            $entry = ldeDoc($user, '16/QĐ');

            ldeOpen($user, $entry)->set('legalNumber', '15/QĐ')->call('publish')->assertHasErrors(['legalNumber'])->assertSet('status', 'draft');
            expect($entry->fresh()->status)->toBe('draft')->and(ldeStored($entry)[0])->toBe('16/QĐ');
        });
    });

    it('sets no hour while something is missing', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            $entry = ldePost(ldeKind());
            $at = now()->addDays(3)->format('Y-m-d\TH:i');

            $editor = ldeOpen($user, $entry)->set('statusTo', 'scheduled')->set('scheduleAt', $at)->call('save')
                ->assertDispatched('bs-toast', text: __('legal_documents.ed.t_missing'))->assertSet('status', 'draft');
            expect($entry->fresh()->status)->toBe('draft');

            $editor->set('legalNumber', '15/QĐ')->set('legalIssued', '2026-03-01')->set('legalIssuer', 'Công ty Mẫu')
                ->call('save')->assertHasNoErrors()->assertSet('status', 'scheduled');
            expect($entry->fresh()->status)->toBe('scheduled')->and(ldeStored($entry)[0])->toBe('15/QĐ');
        });
    });

    it('goes to review without everything, and past the review only complete', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember(more: ['entries.submit', 'entries.review', 'entries.approve']);
            $entry = ldePost(ldeKind());
            app(InstantiateWorkflow::class)->handle('admin_approval', LegalDocumentSection::KEY, active: true);

            $editor = ldeOpen($user, $entry)->set('legalNumber', '15/QĐ')->call('applyTransition', 'submit')->assertHasNoErrors();
            expect($entry->fresh()->workflow_state)->toBe('pending')->and(ldeStored($entry)[0])->toBe('15/QĐ');

            $editor->call('applyTransition', 'approve')->assertSee('Còn thiếu ngày ban hành, cơ quan ban hành.');
            expect($entry->fresh()->workflow_state)->toBe('pending')->and($entry->fresh()->status)->not->toBe('published')
                ->and(ldeScript($editor))->toContain('entry-legal-issued');

            $editor->set('legalIssued', '2026-03-01')->set('legalIssuer', 'Công ty Mẫu')->call('applyTransition', 'approve')->assertHasNoErrors();
            expect($entry->fresh()->status)->toBe('published')->and(ldeStored($entry)[2])->toBe('Công ty Mẫu');
        });
    });
});

describe('a document on the website', function (): void {
    it('changes with the save, and loses none of what it needs there', function (string $road): void {
        app(Tenancy::class)->enter(1, function () use ($road): void {
            $user = ldeMember();
            $entry = ldeLive($user);

            $editor = ldeOpen($user, $entry)->set('legalNumber', '16/QĐ')->call($road)->assertHasNoErrors();
            expect(ldeStored($entry)[0])->toBe('16/QĐ');

            $editor->set('title', 'Tên mới')->set('legalNumber', '')->call($road)
                ->assertSet('title', 'Tên mới')->assertSet('legalNumber', '')->assertSeeHtml('id="entry-legal-miss"')->assertSee('số hiệu');
            expect(ldeStored($entry)[0])->toBe('16/QĐ')
                ->and($entry->fresh()->status)->toBe('published')
                ->and($entry->fresh()->translationFor('vi')->title)->toBe('Quy chế 15/QĐ')
                ->and(ldeScript($editor))->toContain('entry-legal-number');
        });
    })->with(['save', 'publish']);

    it('refused for its type alone stores nothing of the save', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            $entry = ldeLive($user);
            $versions = EntryRevision::query()->where('entry_id', $entry->id)->count();

            $editor = ldeOpen($user, $entry)->call('setLegalType', '')->set('title', 'Tên mới')->call('save')
                ->assertHasErrors()->assertSee('Còn thiếu loại văn bản.')->assertSet('title', 'Tên mới')->assertSet('status', 'published');
            expect(ldeScript($editor))->toContain('entry-legal-type')
                ->and($entry->fresh()->translationFor('vi')->title)->toBe('Quy chế 15/QĐ')
                ->and($entry->fresh()->status)->toBe('published')
                ->and($entry->taxonomies()->pluck('taxonomies.id')->map(intval(...))->all())->toBe([ldeKind()->id])
                ->and(EntryRevision::query()->where('entry_id', $entry->id)->count())->toBe($versions);

            $editor->call('setLegalType', ldeKind('Thông báo')->ulid)->call('save')->assertHasNoErrors()->assertDontSeeHtml('id="entry-legal-miss"');
            expect($entry->fresh()->translationFor('vi')->title)->toBe('Tên mới');
        });
    });

    it('clears the pages kept at the edge for a change of its text, of its facts only or of its files only', function (Closure $change): void {
        Cache::flush();
        edgeCacheRecorder();
        countEdgeLine();
        Bus::fake([PurgeEdgeLine::class, PurgePlanEdgeCache::class, PurgeEdgeHosts::class]);
        [$user, $entry, $file] = app(Tenancy::class)->enter(1, function (): array {
            $user = ldeMember();

            return [$user, ldeLive($user), ldeFile('phu-luc')];
        });
        forgetEdgePurgeLine();
        expect(edgeLineSites())->toBe([]);

        app(Tenancy::class)->enter(1, fn () => $change($user, $entry, $file));

        expect(edgeLineSites())->toBe([1]);
    })->with([
        'the text' => [fn (User $user, Entry $entry, Media $file) => ldeOpen($user, $entry)->set('title', 'Tên mới')->call('save')->assertHasNoErrors()],
        'the facts' => [fn (User $user, Entry $entry, Media $file) => ldeOpen($user, $entry)->set('legalNumber', '16/QĐ')->call('save')->assertHasNoErrors()],
        'the files' => [fn (User $user, Entry $entry, Media $file) => ldePick(ldeOpen($user, $entry), $file)->call('save')->assertHasNoErrors()],
        'the facts, with no save of the post' => [fn (User $user, Entry $entry, Media $file) => ldeFacts($entry, $user, '16/QĐ')],
        'the files, with no save of the post' => [fn (User $user, Entry $entry, Media $file) => ldeAttach($entry, [$file], $user)],
    ]);

    it('goes back to an earlier version with its facts and files as they are, and shows them', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            $entry = ldeLive($user);
            $file = ldeFile('phu-luc');
            $first = EntryRevision::query()->where('entry_id', $entry->id)->orderBy('id')->firstOrFail();

            $editor = ldePick(ldeOpen($user, $entry), $file)->set('title', 'Tên mới')->set('legalNumber', '16/QĐ')->call('save')->assertHasNoErrors();
            $editor->set('legalIssuer', 'Đang gõ dở')
                ->call('loadRevisions')->call('askRestore', $first->ulid)->call('restoreRevision')->assertReturned(true)
                ->assertSet('title', 'Quy chế 15/QĐ')
                ->assertSet('legalNumber', '16/QĐ')->assertSet('legalIssuer', 'Công ty Mẫu')->assertSet('legalFiles', [$file->ulid]);

            expect($entry->fresh()->translationFor('vi')->title)->toBe('Quy chế 15/QĐ')
                ->and(ldeStored($entry))->toBe(['16/QĐ', '2026-03-01', 'Công ty Mẫu', 'in_force'])
                ->and(ldeFilesOf($entry))->toBe([$file->ulid]);
        });
    });

    it('is only read by a member whose edits wait for approval, and its facts do not go round the approval', function (string $road): void {
        app(Tenancy::class)->enter(1, function () use ($road): void {
            $publisher = ldeMember();
            $author = ldeMember('author', ['entries.publish', 'entries.delete.any'], ['entries.submit']);
            $entry = ldeLive($publisher);
            app(InstantiateWorkflow::class)->handle('admin_approval', LegalDocumentSection::KEY, active: true);

            $editor = ldeOpen($author, $entry)
                ->assertViewHas('legalCard', fn (array $card): bool => $card['read'] && $card['why'] === __('legal_documents.ed.held'))
                ->assertDontSeeHtml('id="entry-legal-add"')
                ->set('title', 'Tên mới')->set('legalNumber', '16/QĐ')->call($road)
                ->assertHasErrors(['workflow'])->assertSet('title', 'Tên mới');
            expect(ldeStored($entry)[0])->toBe('15/QĐ')
                ->and(EntryDraft::query()->where('entry_id', $entry->id)->exists())->toBeFalse();

            // the text alone goes into the pending change
            $editor->set('legalNumber', '15/QĐ')->call('save')->assertHasNoErrors();
            expect(EntryDraft::query()->where('entry_id', $entry->id)->exists())->toBeTrue()
                ->and($entry->fresh()->translationFor('vi')->title)->toBe('Quy chế 15/QĐ');
        });
    })->with(['save', 'submitChange']);
});

it('is only read in another language, whose save leaves the facts alone', function (): void {
    DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    app(Tenancy::class)->enter(1, function (): void {
        app(SiteLocale::class)->forget();
        $user = ldeMember();
        $entry = ldeDoc($user);
        $entry->translations()->create(['locale' => 'en', 'title' => 'Working rules', 'slug' => 'working-rules', 'status' => 'draft', 'body' => ['blocks' => []]]);

        $editor = ldeOpen($user, $entry, 'en')->assertSet('locale', 'en')->assertSet('legalNumber', '15/QĐ')
            ->assertViewHas('legalCard', fn (array $card): bool => $card['read'] && ! $card['typeRead'] && $card['why'] !== null)
            ->set('title', 'New rules')->call('save')->assertHasNoErrors();
        expect(ldeStored($entry)[0])->toBe('15/QĐ')->and($entry->fresh()->translationFor('en')->title)->toBe('New rules');

        $editor->set('legalNumber', '16/QĐ')->call('save')->assertHasErrors(['workflow']);
        expect(ldeStored($entry)[0])->toBe('15/QĐ');
    });
});

it('is only read while a schedule locks the post for this member', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $writer = ldeMember('writer', ['entries.publish']);
        $entry = ldeDoc(ldeMember());
        $entry->update(['status' => 'scheduled', 'published_at' => now()->addDays(3)]);

        ldeOpen($writer, $entry)
            ->assertViewHas('legalCard', fn (array $card): bool => $card['read'] && $card['typeRead'])
            ->assertDontSeeHtml('id="entry-legal-add"')
            ->set('legalNumber', '16/QĐ')->call('save');
        expect(ldeStored($entry)[0])->toBe('15/QĐ')->and($entry->fresh()->status)->toBe('scheduled');
    });
});

describe('two people', function (): void {
    it('refuses facts typed over ones somebody else changed since, and writes nothing', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            $entry = ldeDoc($user);
            $mine = ldeOpen($user, $entry);
            ldeFacts($entry, $user, '20/QĐ');

            $mine->set('title', 'Tên mới')->set('legalIssuer', 'Ban Giám đốc')->call('save')
                ->assertHasErrors(['workflow'])->assertSet('legalIssuer', 'Ban Giám đốc')->assertSet('title', 'Tên mới');
            expect($mine->errors()->first('workflow'))->toBe(__('legal_documents.ed.changed_since'))
                ->and(ldeStored($entry))->toBe(['20/QĐ', '2026-03-01', 'Công ty Mẫu', 'in_force'])
                ->and($entry->fresh()->translationFor('vi')->title)->toBe('Quy chế 15/QĐ');

            // «Lấy bản mới» reads the facts again
            $mine->call('takeNewer')->assertSet('legalNumber', '20/QĐ')->assertSet('legalIssuer', 'Công ty Mẫu')->assertSet('legalNewer', null);
        });
    });

    it('a save by itself stores the text without the facts, moves no caret and shows both versions', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            $entry = ldeDoc($user);
            $mine = ldeOpen($user, $entry);
            ldeFacts($entry, $user, '20/QĐ');

            $mine->set('title', 'Tên mới')->set('legalIssuer', 'Ban Giám đốc')->call('autosave')
                ->assertHasNoErrors()->assertSet('legalIssuer', 'Ban Giám đốc')
                ->assertSeeHtml('id="entry-legal-newer"')->assertSee(__('legal_documents.ed.newer'))
                ->assertViewHas('legalCard', fn (array $card): bool => $card['newer'] === ['taken' => false, 'rows' => [
                    ['label' => 'Số hiệu', 'mine' => '15/QĐ', 'theirs' => '20/QĐ'],
                    ['label' => 'Cơ quan ban hành', 'mine' => 'Ban Giám đốc', 'theirs' => 'Công ty Mẫu'],
                ]])
                ->assertViewHas('changes', 1);   // the issuer typed is still not stored
            expect(ldeMovesCaret($mine))->toBeFalse()
                ->and($entry->fresh()->translationFor('vi')->title)->toBe('Tên mới')
                ->and(ldeStored($entry))->toBe(['20/QĐ', '2026-03-01', 'Công ty Mẫu', 'in_force']);

            // the text goes on being saved while the question waits
            $mine->set('title', 'Tên mới hơn')->call('autosave')->assertHasNoErrors()->assertSeeHtml('id="entry-legal-newer"');
            expect(ldeMovesCaret($mine))->toBeFalse()
                ->and($entry->fresh()->translationFor('vi')->title)->toBe('Tên mới hơn')
                ->and(ldeStored($entry)[0])->toBe('20/QĐ');
        });
    });

    it('takes the newer version with what was typed still in sight, and stores the text with it', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            $entry = ldeDoc($user);
            $mine = ldeOpen($user, $entry);
            ldeFacts($entry, $user, '20/QĐ');

            $mine->set('title', 'Tên mới')->set('legalIssuer', 'Ban Giám đốc')->call('save')->assertHasErrors(['workflow'])
                ->call('takeNewerLegal')->assertHasNoErrors()
                ->assertSet('legalNumber', '20/QĐ')->assertSet('legalIssuer', 'Công ty Mẫu')->assertSet('title', 'Tên mới')
                ->assertSee(__('legal_documents.ed.newer_taken'))->assertSee(__('entries.ed.stale_mine', ['value' => 'Ban Giám đốc']))
                ->call('save')->assertHasNoErrors()->assertDontSeeHtml('id="entry-legal-newer"');
            expect($entry->fresh()->translationFor('vi')->title)->toBe('Tên mới')
                ->and(ldeStored($entry))->toBe(['20/QĐ', '2026-03-01', 'Công ty Mẫu', 'in_force']);
        });
    });

    it('puts back what was typed after the newer version was taken, a save by itself in between', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            $entry = ldeDoc($user);
            $mine = ldeOpen($user, $entry);
            ldeFacts($entry, $user, '20/QĐ');

            $mine->set('legalIssuer', 'Ban Giám đốc')->call('autosave')->call('takeNewerLegal')
                ->set('legalNumber', '21/QĐ')->call('autosave')->assertHasNoErrors()->assertSeeHtml('id="entry-legal-newer"');
            expect(ldeStored($entry)[0])->toBe('21/QĐ');

            $mine->call('keepMyLegal')->assertSet('legalNumber', '15/QĐ')->assertSet('legalIssuer', 'Ban Giám đốc')
                ->assertDontSeeHtml('id="entry-legal-newer"')->call('save')->assertHasNoErrors();
            expect(ldeStored($entry))->toBe(['15/QĐ', '2026-03-01', 'Ban Giám đốc', 'in_force']);
        });
    });

    it('keeps what was set aside in sight when a save by itself finds the boxes stored already', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            $entry = ldeDoc($user);
            $mine = ldeOpen($user, $entry);
            ldeFacts($entry, $user, '20/QĐ');
            $mine->set('legalIssuer', 'Ban Giám đốc')->call('autosave')->call('takeNewerLegal')->set('legalNumber', '21/QĐ');
            ldeFacts($entry, $user, '21/QĐ');

            $mine->call('autosave')->assertHasNoErrors()->assertSeeHtml('id="entry-legal-newer"')
                ->assertSee(__('entries.ed.stale_mine', ['value' => 'Ban Giám đốc']));
        });
    });

    it('keeps what was typed over the version it showed, and asks again about a newer one', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            $entry = ldeDoc($user);
            $mine = ldeOpen($user, $entry);
            ldeFacts($entry, $user, '20/QĐ');

            $mine->set('legalIssuer', 'Ban Giám đốc')->call('save')->assertHasErrors(['workflow'])->call('keepMyLegal')->assertHasNoErrors();
            ldeFacts($entry, $user, '22/QĐ');
            $mine->call('save')->assertHasErrors(['workflow'])->assertSee(__('entries.ed.stale_theirs', ['value' => '22/QĐ']));
            expect(ldeStored($entry)[0])->toBe('22/QĐ');

            $mine->call('keepMyLegal')->call('save')->assertHasNoErrors()->assertViewHas('changes', 0);
            expect(ldeStored($entry))->toBe(['15/QĐ', '2026-03-01', 'Ban Giám đốc', 'in_force']);
        });
    });

    it('asks nothing when both typed the same', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            $entry = ldeDoc($user);
            $mine = ldeOpen($user, $entry);
            ldeFacts($entry, $user, '16/QĐ');

            $mine->set('title', 'Tên mới')->set('legalNumber', '16/QĐ')->call('save')->assertHasNoErrors()->assertViewHas('changes', 0);
            expect($entry->fresh()->translationFor('vi')->title)->toBe('Tên mới')->and(ldeStored($entry)[0])->toBe('16/QĐ');
        });
    });

    it('a save of the text alone leaves the other’s facts and files', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            $entry = ldeDoc($user);
            $mine = ldeOpen($user, $entry);
            ldeFacts($entry, $user, '20/QĐ');
            ldeAttach($entry, [$file = ldeFile('cua-ban-khac')], $user);

            $mine->set('title', 'Tên mới')->call('save')->assertHasNoErrors();
            expect(ldeStored($entry)[0])->toBe('20/QĐ')
                ->and(ldeFilesOf($entry))->toBe([$file->ulid])
                ->and($entry->fresh()->translationFor('vi')->title)->toBe('Tên mới');
        });
    });
});

describe('any post', function (): void {
    it('refused half way stores nothing of a new post, and the next save makes it', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            ldeNews();
            $posts = Entry::query()->count();
            $refuse = true;
            ldeRefuseTexts($refuse);

            $editor = Livewire::actingAs($user)->test(Editor::class, ['section' => 'posts'])
                ->set('title', 'Khai trương')->call('save')
                ->assertHasErrors(['workflow'])->assertSet('ulid', null)->assertSet('status', null)->assertSet('title', 'Khai trương');
            expect(Entry::query()->count())->toBe($posts);

            $refuse = false;
            $editor->call('save')->assertHasNoErrors()->assertSet('status', 'draft');
            expect(Entry::query()->count())->toBe($posts + 1)->and(Entry::query()->latest('id')->firstOrFail()->translationFor('vi')->title)->toBe('Khai trương');
        });
    });

    it('refused half way stores nothing of a post there is', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            $entry = ldePost(ldeNews(), 'Khai trương');
            $refuse = true;
            ldeRefuseTexts($refuse);

            $editor = ldeOpen($user, $entry)->set('title', 'Tên mới')->call('save')->assertHasErrors(['workflow'])->assertSet('title', 'Tên mới');
            expect($entry->fresh()->translationFor('vi')->title)->toBe('Khai trương');

            $refuse = false;
            $editor->call('save')->assertHasNoErrors()->assertViewHas('changes', 0);
            expect($entry->fresh()->translationFor('vi')->title)->toBe('Tên mới');
        });
    });

    it('refused for its category stores no other part of the save', function (): void {
        // without the section the document is edited as an ordinary post, and taking its type off is still refused
        [$user, $entry] = app(Tenancy::class)->enter(1, function (): array {
            $user = ldeMember();

            return [$user, ldeLive($user)];
        });
        ldeSwitch(1, false);
        app()->forgetInstance(Entitlement::class);

        app(Tenancy::class)->enter(1, function () use ($user, $entry): void {
            $editor = ldeOpen($user, $entry)->assertDontSeeHtml('data-legal-facts')
                ->call('toggleCategory', ldeKind()->ulid)->set('title', 'Tên mới')->call('save')
                ->assertSet('title', 'Tên mới');
            expect($editor->errors()->get('workflow'))->toBe([__('legal_documents.incomplete', ['missing' => __('legal_documents.part_type')])])
                ->and($entry->fresh()->translationFor('vi')->title)->toBe('Quy chế 15/QĐ')
                ->and($entry->taxonomies()->pluck('taxonomies.id')->map(intval(...))->all())->toBe([ldeKind()->id]);
        });
    });
});

describe('the form taken anew', function (): void {
    it('puts back what the browser kept, not the files nor a box left alone, and stores it with the next save', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            $entry = ldeDoc($user);
            ldeFacts($entry, $user, '15/QĐ', issuer: 'Cơ quan đổi sau đó');   // since the copy was kept

            ldeOpen($user, $entry)->call('restoreKept', ldeKept())
                ->assertSet('title', 'Quy chế gõ dở')->assertSet('legalNumber', '16/QĐ')->assertSet('legalIssued', '2026-05-05')
                ->assertSet('legalIssuer', 'Cơ quan đổi sau đó')->assertSet('legalFiles', [])
                ->call('restoreKept', ['legalFiles' => [ldeFile('khong-giu')->ulid]])->assertSet('legalFiles', [])
                ->call('save')->assertHasNoErrors();
            expect(ldeStored($entry))->toBe(['16/QĐ', '2026-05-05', 'Cơ quan đổi sau đó', 'expired']);
        });
    });

    it('discards what was typed', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            $entry = ldeDoc($user);

            ldePick(ldeOpen($user, $entry), ldeFile('bo-di'))->set('legalNumber', '16/QĐ')
                ->call('discardChanges')
                ->assertSet('legalNumber', '15/QĐ')->assertSet('legalFiles', [])->assertViewHas('changes', 0);
        });
    });
});

describe('a move between sections', function (): void {
    it('gives the cards to a post that comes in', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            $entry = ldePost(ldeNews(), 'Khai trương');

            ldeOpen($user, $entry)->call('moveToSection', LegalDocumentSection::KEY, ldeKind()->ulid)->assertHasNoErrors();
            ldeOpen($user, $entry->fresh())->assertSeeHtml('data-legal-facts')->assertSet('legalNumber', '');
        });
    });

    it('tells which facts a live post lacks, and leaves it where it is', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            $entry = ldePost(ldeNews(), 'Khai trương');
            app(PublishEntry::class)->handle($entry->fresh(), 'vi', $user);
            $home = $entry->fresh()->primaryCategory()?->id;

            $editor = ldeOpen($user, $entry->fresh())->call('moveToSection', LegalDocumentSection::KEY, ldeKind()->ulid)->assertHasErrors('move');

            expect($editor->errors()->first('move'))->toContain(__('legal_documents.part_number'))->not->toBe(__('entries.move.err_no_file'))
                ->and($entry->fresh()->primaryCategory()?->id)->toBe($home);
        });
    });

    it('keeps the facts and files of one that goes out, and shows them when it comes back', function (): void {
        app(Tenancy::class)->enter(1, function (): void {
            $user = ldeMember();
            $news = ldeNews();
            $entry = ldeDoc($user);
            ldeAttach($entry, [$file = ldeFile('phu-luc')], $user);

            ldeOpen($user, $entry)->call('moveToSection', 'posts', $news->ulid)->assertHasNoErrors();
            ldeOpen($user, $entry->fresh())->assertDontSeeHtml('data-legal-facts')->assertSet('legalNumber', '')
                ->set('title', 'Tin mới')->call('save')->assertHasNoErrors();
            expect(ldeStored($entry)[0])->toBe('15/QĐ');

            ldeOpen($user, $entry->fresh())->call('moveToSection', LegalDocumentSection::KEY, ldeKind()->ulid)->assertHasNoErrors();
            ldeOpen($user, $entry->fresh())->assertSet('legalNumber', '15/QĐ')->assertSet('legalFiles', [$file->ulid]);
        });
    });
});
