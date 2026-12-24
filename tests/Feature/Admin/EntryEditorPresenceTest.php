<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Actions\SaveEntryDraft;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\EntryMark;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Workflow\Actions\InstantiateWorkflow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Js;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/*
 * The strip above the page and post editor's form (design 07): «… đang sửa bài này» and «… vừa lưu bài này».
 * Which editors carry it, its words, the mark that tells the browser something was written, and the
 * comparison behind the second sentence: it is said only when a save now would stop at the question
 * «… vừa được … lưu lúc …» (EntryEditorStaleSaveTest).
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    $this->travelTo('2026-12-24 03:45:00');
});

/** @param  list<string>  $rights */
function eepMember(string $name, array $rights = ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish']): User
{
    $user = User::factory()->create(['name' => $name]);
    eepIn(fn () => grantRole($user, 'eep-'.substr(md5(implode(',', $rights)), 0, 10), $rights));

    return $user->fresh() ?? $user;
}

/** Inside website $site, from a clean container as every request has. */
function eepIn(Closure $run, int $site = 1): mixed
{
    app()->forgetScopedInstances();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();

    return app(Tenancy::class)->enter($site, $run);
}

function eepCategory(string $slug): Taxonomy
{
    $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
    $category->translations()->create(['locale' => 'vi', 'name' => ucfirst($slug), 'slug' => $slug]);

    return $category;
}

/** A draft page or post of website 1; a post in the `posts` section. */
function eepEntry(string $type = 'post'): Entry
{
    return eepIn(function () use ($type): Entry {
        $entry = Entry::query()->create(['type' => $type, 'status' => 'draft', 'meta' => []]);
        $entry->translations()->create([
            'locale' => 'vi', 'title' => 'Máy tiện mới', 'slug' => 'may-tien-moi', 'status' => 'draft', 'excerpt' => 'Ra mắt',
            'body' => ['blocks' => [['type' => 'richtext_html', 'props' => ['html' => '<p>Bản đầu tiên.</p>']]]],
        ]);
        if ($type === 'post') {
            $category = eepCategory('tin-tuc');
            ContentSection::query()->create(['key' => 'posts', 'label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $category->id, 'permission_prefix' => 'entries', 'sort_order' => 1]);
            $entry->assignCategories([$category->id]);
        }

        return $entry->fresh() ?? $entry;
    });
}

function eepOpen(User $user, Entry $entry, ?string $locale = null): Testable
{
    return eepIn(fn (): Testable => Livewire::actingAs($user)->test(Editor::class, ['ulid' => $entry->ulid] + ($locale === null ? [] : ['locale' => $locale])));
}

/**
 * Another member's save from a form of their own, some seconds later.
 *
 * @param  array<string, mixed>  $values
 */
function eepSave(User $user, Entry $entry, array $values, ?string $locale = null): void
{
    test()->travel(5)->seconds();
    $form = eepOpen($user, $entry, $locale);
    eepIn(function () use ($user, $form, $values): void {
        test()->actingAs($user);
        foreach ($values as $field => $value) {
            $form->set($field, $value);
        }
        $form->call('save')->assertHasNoErrors()->assertSet('stale', null);
    });
}

/** What the strip's script gets for asking. */
function eepAsk(User $user, Testable $form): mixed
{
    return eepIn(function () use ($user, $form): mixed {
        test()->actingAs($user);

        return $form->call('savedByAnother')->effects['returns'][0] ?? null;
    });
}

/**
 * «Lịch sử phiên bản» as $user reads it: who saved each version, newest first, and the page with the newest one opened.
 *
 * @return array{list<string>, string}
 */
function eepHistory(User $user, Entry $entry): array
{
    $form = eepOpen($user, $entry);

    return eepIn(function () use ($user, $form): array {
        test()->actingAs($user);
        $rows = $form->call('loadRevisions')->get('revRows');
        $form->call('viewRevision', $rows[0]['ulid']);
        expect($form->get('revView')['sub'])->toContain($rows[0]['who']);

        return [array_column($rows, 'who'), $form->html()];
    });
}

/** Whether this form's own save stops at the question. */
function eepAsked(User $user, Testable $form): bool
{
    return eepIn(function () use ($user, $form): bool {
        test()->actingAs($user);

        return $form->set('excerpt', 'Của tôi')->call('save')->get('stale') !== null;
    });
}

/** The mark a beat of $user answers. */
function eepBeatMark(User $user, Entry $entry): string
{
    app()->forgetScopedInstances();
    foreach (app('router')->getRoutes() as $route) {
        $route->flushController();
    }
    app(TeamContext::class)->forget();

    return (string) test()->actingAs($user)->post('http://a.test/admin/edit-presence', ['kind' => 'entry', 'ulid' => $entry->ulid], ['Accept' => 'application/json'])->assertOk()->json('mark');
}

it('carries the strip on a stored page and post, with the board\'s words', function (string $type, string $here, string $saved): void {
    $form = eepOpen(eepMember('Thu Hà'), eepEntry($type));
    $presence = $form->viewData('presence');

    $form->assertSeeHtml('data-edit-presence')->assertSeeHtml('data-bs-lazy="bsEditPresence"');
    // what the browser reads out of the attribute is what the server meant
    preg_match('/x-data="bsEditPresence\(([^"]*)\)"/', $form->html(), $given);
    expect(html_entity_decode($given[1] ?? '', ENT_QUOTES | ENT_HTML5))->toBe((string) Js::from($presence))
        ->and($presence['ulid'])->toBe($form->get('ulid'))
        ->and($presence['beatUrl'])->toEndWith('/admin/edit-presence')
        ->and($presence['leaveUrl'])->toEndWith('/admin/edit-presence/leave')
        ->and($presence['words'])->toBe([
            'here' => $here,
            'hereSub' => 'Hai người cùng lưu thì bản lưu sau thay bản trước — trao đổi với :name trước khi lưu.',
            'saved' => $saved,
            'savedSub' => 'Bạn bấm lưu thì hệ thống hỏi trước để không ghi đè bản của :name.',
            'savedAnon' => ($type === 'page' ? 'Trang' : 'Bài').' này vừa được lưu ở nơi khác lúc :time',
            'savedAnonSub' => 'Bạn bấm lưu thì hệ thống hỏi trước để không ghi đè bản vừa lưu.',
            'hereOneMore' => str_replace(':name', ':name và :n người khác', $here),
            'hereMore' => str_replace(':name', ':name và :n người khác', $here),
        ]);
})->with([
    'a page' => ['page', ':name đang sửa trang này (từ :time)', ':name vừa lưu trang này lúc :time'],
    'a post' => ['post', ':name đang sửa bài này (từ :time)', ':name vừa lưu bài này lúc :time'],
]);

it('has the words in every language of the admin, each with its places', function (string $locale): void {
    $places = ['here_post' => [':name', ':time'], 'here_page' => [':name', ':time'], 'here_sub' => [':name'],
        'saved_post' => [':name', ':time'], 'saved_page' => [':name', ':time'], 'saved_sub' => [':name'],
        'saved_anon_post' => [':time'], 'saved_anon_page' => [':time'], 'saved_anon_sub' => []];
    $holds = function (string $words, string $key, array $names): void {
        preg_match_all('/:[a-z]+/', $words, $found);
        expect($words)->not->toBe('entries.ed.'.$key)->not->toContain('|')
            ->and(collect($found[0])->sort()->values()->all())->toBe($names);
    };
    foreach ($places as $key => $names) {
        $holds((string) __('entries.ed.'.$key, [], $locale), $key, $names);
    }
    // counted in the browser: one form for one person more, one for several
    foreach (['here_many_post', 'here_many_page'] as $key) {
        foreach ([1, 2] as $more) {
            $holds(trans_choice('entries.ed.'.$key, $more, [], $locale), $key, [':n', ':name', ':time']);
        }
        expect(trans_choice('entries.ed.'.$key, 1, [], $locale) !== trans_choice('entries.ed.'.$key, 2, [], $locale))->toBe($locale === 'en');
    }
})->with(['vi', 'en', 'ja', 'zh']);

it('starts with the first save of a new page, not before', function (): void {
    $hoa = eepMember('Lê Hoa');
    $form = eepIn(fn (): Testable => Livewire::actingAs($hoa)->test(Editor::class));
    $form->assertDontSeeHtml('data-edit-presence')->assertSet('storedMark', null);
    expect(eepAsk($hoa, $form))->toBeNull();

    eepIn(function () use ($hoa, $form): void {
        $this->actingAs($hoa);
        $form->set('title', 'Trang mới')->call('save')->assertHasNoErrors()->assertSeeHtml('data-edit-presence');
    });
    expect($form->get('storedMark'))->toMatch('/^[0-9a-f]{20}$/');
});

it('leaves a form that cannot be saved without it: locked by its schedule, or in the Trash', function (): void {
    $writer = eepMember('Lê Hoa', ['entries.view', 'entries.create', 'entries.edit.any']);
    $publisher = eepMember('Trần Minh');
    $entry = eepEntry('page');
    eepIn(fn () => $entry->update(['status' => 'scheduled', 'published_at' => now()->addDay()]));

    eepOpen($writer, $entry)->assertDontSeeHtml('data-edit-presence');
    eepOpen($publisher, $entry)->assertSeeHtml('data-edit-presence');

    eepIn(fn () => $entry->delete());
    eepOpen($publisher, $entry)->assertStatus(404);
});

it('gives a mark that tells nothing and is the same for the form and the beat', function (): void {
    $hoa = eepMember('Lê Hoa');
    [$one, $other] = [eepEntry('page'), eepEntry('page')];
    $mark = eepOpen($hoa, $one)->get('storedMark');

    expect($mark)->toMatch('/^[0-9a-f]{20}$/')
        ->and(eepBeatMark($hoa, $one))->toBe($mark)
        ->and(eepBeatMark($hoa, $one))->toBe($mark)
        ->and(eepBeatMark($hoa, $other))->not->toBe($mark);   // written in the same second
});

it('moves the mark with a save, another language\'s text and the filing, and this form\'s mark with its own save', function (): void {
    [$hoa, $minh] = [eepMember('Lê Hoa'), eepMember('Trần Minh')];
    $post = eepEntry();
    $form = eepOpen($hoa, $post);
    $seen = [$form->get('storedMark')];

    eepSave($minh, $post, ['title' => 'Máy tiện CNC']);
    $seen[] = eepBeatMark($hoa, $post);
    $this->travel(2)->seconds();
    eepIn(fn () => $post->translations()->create(['locale' => 'en', 'title' => 'Lathe', 'slug' => 'lathe', 'status' => 'draft', 'body' => ['blocks' => []]]));
    $seen[] = eepBeatMark($hoa, $post);
    // a category more in the second the entry itself was written in: no time moves, its texts' own neither
    // (only another main category marks those as changed)
    eepIn(fn () => $post->fresh()->touch());
    $seen[] = eepBeatMark($hoa, $post);
    eepIn(fn () => $post->assignCategories([...$post->taxonomies()->pluck('taxonomies.id')->all(), eepCategory('su-kien')->id]));
    $seen[] = eepBeatMark($hoa, $post);
    expect(array_unique($seen))->toHaveCount(5);

    $fresh = eepOpen($hoa, $post);
    $this->travel(2)->seconds();
    eepIn(function () use ($hoa, $fresh): void {
        $this->actingAs($hoa);
        $fresh->set('title', 'Của tôi')->call('save')->assertHasNoErrors()->assertSet('stale', null);
    });
    expect($fresh->get('storedMark'))->not->toBe($seen[4])->toBe(eepBeatMark($hoa, $post));
});

it('moves the mark when the file of the cover or of a share picture is deleted for good', function (string $table, string $column): void {
    $hoa = eepMember('Lê Hoa');
    $post = eepEntry();
    $file = eepIn(function () use ($table, $column, $post): Media {
        $file = Media::query()->create([
            'collection' => 'library', 'slug' => 'bia', 'hash' => str_repeat('7', 64), 'original_filename' => 'bia.png',
            'storage_key' => 'a/library/bia.png', 'disk' => 'r2', 'mime' => 'image/png', 'size' => 1024,
        ]);
        DB::table($table)->where($table === 'entries' ? 'id' : 'entry_id', $post->id)->update([$column => $file->id]);

        return $file;
    });
    $before = eepBeatMark($hoa, $post);

    // the database empties the column; no time moves
    eepIn(fn () => DB::table('media')->where('id', $file->id)->delete());

    expect(eepIn(fn () => DB::table($table)->where($table === 'entries' ? 'id' : 'entry_id', $post->id)->value($column)))->toBeNull()
        ->and(eepBeatMark($hoa, $post))->not->toBe($before);
})->with(['the cover' => ['entries', 'cover_media_id'], 'a share picture' => ['entry_translations', 'og_image_id']]);

it('says who saved live content and when, in the website\'s time, exactly when the save asks', function (): void {
    [$hoa, $minh] = [eepMember('Lê Hoa'), eepMember('Trần Minh')];
    $post = eepEntry();
    eepIn(fn () => app(PublishEntry::class)->handle($post, 'vi', $minh));
    $form = eepOpen($hoa, $post);
    expect(eepAsk($hoa, $form))->toBeNull();

    eepSave($minh, $post, ['title' => 'Máy tiện CNC']);

    expect(eepAsk($hoa, $form))->toBe(['name' => 'Trần Minh', 'time' => '10:45'])
        ->and(eepAsked($hoa, $form))->toBeTrue()
        ->and($form->get('stale')['name'])->toBe('Trần Minh');
});

it('names the platform\'s staff by what they are, in the strip, the question and the history', function (): void {
    [$hoa, $minh] = [eepMember('Lê Hoa'), eepMember('Trần Minh')];
    $staff = User::factory()->create(['name' => 'Phúc Kỹ Thuật', 'email' => 'phuc@nen-tang.test']);
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('super_admin'));
    $staff = $staff->fresh() ?? $staff;
    $post = eepEntry();
    eepIn(fn () => app(PublishEntry::class)->handle($post, 'vi', $minh));
    $form = eepOpen($hoa, $post);
    eepSave($staff, $post, ['title' => 'Máy tiện CNC']);

    expect(eepAsk($hoa, $form))->toBe(['name' => 'Nhân viên hỗ trợ', 'time' => '10:45'])
        ->and(eepAsked($hoa, $form))->toBeTrue()
        ->and($form->get('stale')['name'])->toBe('Nhân viên hỗ trợ');
    $form->assertDontSee('Phúc Kỹ Thuật')->assertDontSee('phuc@nen-tang.test');

    [$who, $html] = eepHistory($hoa, $post);
    expect($who)->toBe(['Nhân viên hỗ trợ', 'Trần Minh'])->and($html)->not->toContain('Phúc Kỹ Thuật');
    // whoever reads: the platform's staff see the website's own screen
    expect(eepHistory($staff, $post)[0])->toBe($who);
});

it('names a member of the website who is on the platform\'s staff too, and one who left after saving', function (): void {
    [$hoa, $minh, $gone] = [eepMember('Lê Hoa'), eepMember('Trần Minh'), eepMember('Người Cũ')];
    app(PlatformAccess::class)->onPlatform(fn () => $minh->assignRole('support'));
    $post = eepEntry();
    eepIn(fn () => app(PublishEntry::class)->handle($post, 'vi', $minh));
    $form = eepOpen($hoa, $post);
    eepSave($gone, $post, ['title' => 'Máy tiện CNC']);
    expect(eepAsk($hoa, $form)['name'])->toBe('Người Cũ');

    eepIn(fn () => $gone->syncRoles([]));

    expect(eepAsk($hoa, $form))->toBe(['name' => 'Người Cũ', 'time' => '10:45'])
        ->and(eepHistory($hoa, $post)[0])->toBe(['Người Cũ', 'Trần Minh']);
    // an account without a name was still a member's
    $gone->forceFill(['name' => ' '])->save();
    expect(eepHistory($hoa, $post)[0])->toBe(['(không tên)', 'Trần Minh']);
});

it('goes on calling a version the platform\'s staff saved theirs, once they left the staff or joined the website', function (): void {
    [$hoa, $minh] = [eepMember('Lê Hoa'), eepMember('Trần Minh')];
    $staff = User::factory()->create(['name' => 'Phúc Kỹ Thuật', 'email' => 'phuc@nen-tang.test']);
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('super_admin'));
    $staff = $staff->fresh() ?? $staff;
    $post = eepEntry();
    eepIn(fn () => app(PublishEntry::class)->handle($post, 'vi', $minh));
    $form = eepOpen($hoa, $post);
    eepSave($staff, $post, ['title' => 'Máy tiện CNC']);

    app(PlatformAccess::class)->onPlatform(fn () => $staff->syncRoles([]));
    [$who, $html] = eepHistory($hoa, $post);
    expect($who)->toBe(['Nhân viên hỗ trợ', 'Trần Minh'])
        ->and($html)->not->toContain('Phúc Kỹ Thuật')->not->toContain('phuc@nen-tang.test')
        ->and(eepAsk($hoa, $form)['name'])->toBe('Nhân viên hỗ trợ');

    // invited to the website later: what they save now is under their name, what they saved then is not
    eepIn(fn () => grantRole($staff, 'eep-later', ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish']));
    $staff = $staff->fresh() ?? $staff;
    eepSave($staff, $post, ['title' => 'Máy tiện CNC 2027']);
    expect(eepHistory($hoa, $post)[0])->toBe(['Phúc Kỹ Thuật', 'Nhân viên hỗ trợ', 'Trần Minh']);
});

it('reads a version that kept no capacity by what its author is today', function (): void {
    [$hoa, $minh, $gone] = [eepMember('Lê Hoa'), eepMember('Trần Minh'), eepMember('Người Cũ')];
    $post = eepEntry();
    eepIn(fn () => app(PublishEntry::class)->handle($post, 'vi', $minh));
    $form = eepOpen($hoa, $post);
    eepSave($gone, $post, ['title' => 'Máy tiện CNC']);
    DB::connection('pgsql_admin')->table('entry_revisions')->update(['by_platform' => null]);
    expect(eepHistory($hoa, $post)[0])->toBe(['Người Cũ', 'Trần Minh']);

    eepIn(fn () => $gone->syncRoles([]));

    expect(eepAsk($hoa, $form))->toBe(['name' => null, 'time' => '10:45'])
        ->and(eepHistory($hoa, $post)[0])->toBe(['Người đã rời website', 'Trần Minh']);
});

it('names no one when the history does not: a draft', function (): void {
    [$hoa, $minh] = [eepMember('Lê Hoa'), eepMember('Trần Minh')];
    $post = eepEntry();
    $form = eepOpen($hoa, $post);
    eepSave($minh, $post, ['excerpt' => 'Ra mắt tháng này']);

    expect(eepAsk($hoa, $form))->toBe(['name' => null, 'time' => '10:45'])
        ->and(eepAsked($hoa, $form))->toBeTrue();
});

it('says nothing of a write the save would not ask about', function (Closure $write): void {
    [$hoa, $minh] = [eepMember('Lê Hoa'), eepMember('Trần Minh')];
    $post = eepEntry();
    $form = eepOpen($hoa, $post);
    $this->travel(5)->seconds();
    $write($post, $minh, $hoa, $form);

    expect(eepAsk($hoa, $form))->toBeNull()
        ->and(eepAsked($hoa, $form))->toBeFalse();
})->with([
    'a status change' => [fn (Entry $post, User $minh) => eepIn(fn () => app(PublishEntry::class)->handle($post, 'vi', $minh))],
    'its category moved or renamed' => [fn (Entry $post) => eepIn(fn () => Entry::markContentChanged([$post->id]))],
    'another language\'s text' => [function (Entry $post, User $minh): void {
        eepIn(fn () => SiteLocale::query()->firstOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true]));
        eepSave($minh, $post, ['title' => 'New lathe', 'slug' => 'new-lathe'], 'en');
    }],
    'its own save' => [function (Entry $post, User $minh, User $hoa, Testable $form): void {
        eepIn(function () use ($hoa, $form): void {
            test()->actingAs($hoa);
            $form->set('title', 'Của tôi')->call('save')->assertHasNoErrors();
        });
    }],
]);

it('has nothing to say once the newer version is taken, or kept over by choice', function (string $choice): void {
    [$hoa, $minh] = [eepMember('Lê Hoa'), eepMember('Trần Minh')];
    $post = eepEntry();
    $form = eepOpen($hoa, $post);
    $old = $form->get('storedMark');
    eepSave($minh, $post, ['title' => 'Máy tiện CNC']);
    expect(eepAsked($hoa, $form))->toBeTrue()
        ->and(eepAsk($hoa, $form))->not->toBeNull();   // the question is open: a save would still ask

    $this->travel(5)->seconds();
    eepIn(function () use ($hoa, $form, $choice): void {
        $this->actingAs($hoa);
        $form->call($choice)->assertSet('stale', null);
    });
    expect(eepAsk($hoa, $form))->toBeNull()
        ->and($form->get('storedMark'))->not->toBe($old)->toBe(eepBeatMark($hoa, $post));
})->with(['takeNewer', 'keepMine']);

it('says nothing when the save is refused before the question: the pending change moved on', function (): void {
    [$hoa, $minh] = [eepMember('Lê Hoa'), eepMember('Trần Minh')];
    $post = eepEntry();
    eepIn(function () use ($post, $minh): void {
        app(PublishEntry::class)->handle($post, 'vi', $minh);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
    });
    $form = eepOpen($hoa, $post);
    $this->travel(5)->seconds();
    // the website's own version differs now, which alone is a question
    eepIn(fn () => $post->fresh()->translationFor('vi')->update(['title' => 'Máy tiện CNC']));
    expect(eepAsk($hoa, $form))->not->toBeNull();

    eepIn(fn () => app(SaveEntryDraft::class)->handle($post->fresh(), $minh, 'vi', ['title' => 'Bản của Minh']));
    expect(eepAsk($hoa, $form))->toBeNull()
        ->and(eepAsked($hoa, $form))->toBeFalse();
});

it('says nothing when the save is refused before the question: scheduled meanwhile by an approval', function (): void {
    [$hoa, $minh] = [eepMember('Lê Hoa'), eepMember('Trần Minh')];
    $post = eepEntry();
    $form = eepOpen($hoa, $post);
    eepSave($minh, $post, ['title' => 'Máy tiện CNC']);
    eepIn(fn () => $post->fresh()->forceFill(['status' => 'scheduled', 'published_at' => now()->addDay(), 'scheduled_by' => $minh->id])->save());

    expect(eepAsk($hoa, $form))->toBeNull()
        ->and(eepAsked($hoa, $form))->toBeFalse();
});

it('answers only a member who may save the entry, on its own website', function (): void {
    [$hoa, $minh] = [eepMember('Lê Hoa'), eepMember('Trần Minh')];
    $post = eepEntry();
    [$here, $there] = [eepOpen($hoa, $post), eepOpen($hoa, $post)];
    eepSave($minh, $post, ['title' => 'Máy tiện CNC']);

    eepIn(fn () => grantRole($hoa, 'editor-of-b', ['entries.view', 'entries.edit.any']), 2);
    eepIn(function () use ($hoa, $there): void {
        $this->actingAs($hoa->fresh());
        $there->call('savedByAnother')->assertStatus(404);
    }, 2);

    eepIn(function (): void {
        Role::query()->where('name', 'like', 'eep-%')->get()->each(fn (Role $role) => $role->syncPermissions(['entries.view']));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    });
    eepIn(function () use ($hoa, $here): void {
        $this->actingAs($hoa->fresh());
        $here->call('savedByAnother')->assertForbidden();
    });
});

it('asks without a lock or a write, draws nothing and leaves what is typed', function (): void {
    [$hoa, $minh] = [eepMember('Lê Hoa'), eepMember('Trần Minh')];
    $post = eepEntry();
    eepIn(fn () => app(PublishEntry::class)->handle($post, 'vi', $minh));
    $form = eepOpen($hoa, $post);
    eepSave($minh, $post, ['title' => 'Lần một']);

    $run = function () use ($hoa, $form): array {
        return eepIn(function () use ($hoa, $form): array {
            $this->actingAs($hoa);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $form->set('title', 'Đang gõ dở');
            DB::flushQueryLog();
            $form->call('savedByAnother');
            $sql = array_map(static fn (array $q): string => strtolower($q['query']), DB::getQueryLog());
            DB::disableQueryLog();

            return $sql;
        });
    };
    $sql = $run();

    expect($form->effects['returns'][0])->toBe(['name' => 'Trần Minh', 'time' => '10:45'])
        ->and($form->effects)->not->toHaveKey('html')
        ->and($form->get('title'))->toBe('Đang gõ dở')
        ->and($form->get('stale'))->toBeNull()
        ->and($sql)->not->toBeEmpty()
        ->and(array_filter($sql, static fn (string $q): bool => preg_match('/^\s*(insert|update|delete)\b|\bfor (update|share|no key update|key share)\b/', $q) === 1))->toBe([]);

    foreach (['Lần hai', 'Lần ba', 'Lần bốn'] as $title) {
        eepSave($minh, $post, ['title' => $title]);
    }
    $later = $run();
    expect(count($later))->toBe(count($sql))
        ->and(count($later))->toBeLessThanOrEqual(12);
});

it('never takes the mark from the browser, and never writes it into the entry', function (): void {
    $hoa = eepMember('Lê Hoa');
    $page = eepEntry('page');
    $form = eepOpen($hoa, $page);
    expect(fn () => eepIn(fn () => $form->set('storedMark', 'x')))->toThrow(CannotUpdateLockedPropertyException::class);

    eepIn(function () use ($page): void {
        $entry = EntryMark::with(Entry::query()->whereKey($page->id)->select('entries.*'))->sole();
        $mark = EntryMark::take($entry);
        $entry->update(['meta' => ['a' => 1]]);

        expect($mark)->toMatch('/^[0-9a-f]{20}$/')
            ->and($entry->getAttributes())->not->toHaveKey('stored_state');
    });
});
