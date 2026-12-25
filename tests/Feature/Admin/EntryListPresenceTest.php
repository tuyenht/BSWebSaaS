<?php

use App\Modules\Admin\Livewire\Entries\Index;
use App\Modules\Cms\Actions\OpenLegalDocumentSection;
use App\Modules\Cms\Actions\Taxonomies\CreateTaxonomy;
use App\Modules\Cms\Data\TaxonomyData;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Support\EditPresence;
use App\Modules\Cms\Support\EditTargetKind;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Workflow\Actions\InstantiateWorkflow;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * A page, post or document somebody else has open in the editor: the list says who, leaves only reading and
 * copying on the row and refuses the rest on the server. A courtesy: nothing is locked in the data.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    $this->travelTo('2026-12-24 03:45:00'); // 10:45 in Vietnam
});

/** Inside website 1, from a clean container as every request has. */
function elpIn(Closure $run): mixed
{
    app()->forgetScopedInstances();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();

    return app(Tenancy::class)->enter(1, $run);
}

/** @param  list<string>  $rights */
function elpMember(string $name, array $rights = ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish', 'entries.delete.any']): User
{
    $user = User::factory()->create(['name' => $name]);
    elpIn(fn () => grantRole($user, 'elp-'.substr(md5(implode(',', $rights)), 0, 10), $rights));

    return $user->fresh() ?? $user;
}

function elpEntry(string $title = 'Giới thiệu', string $status = 'draft', string $type = 'page', ?int $parent = null, int $position = 1): Entry
{
    return elpIn(function () use ($title, $status, $type, $parent, $position): Entry {
        $entry = Entry::query()->create(['type' => $type, 'status' => $status, 'parent_id' => $parent, 'position' => $position, 'meta' => [],
            'published_at' => match ($status) {
                'published' => now()->subDay(), 'scheduled' => now()->addDay(), default => null
            }]);
        $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => 'muc-'.$entry->id,
            'status' => $status === 'scheduled' ? 'draft' : $status, 'body' => ['blocks' => []]]);

        return $entry->fresh() ?? $entry;
    });
}

/** $user has $entry open: the beat's own write. */
function elpHold(User $user, Entry $entry): void
{
    elpIn(fn () => app(EditPresence::class)->touch(EditTargetKind::Entry, $entry->id, $user));
}

function elpList(User $viewer, ?string $section = null): Testable
{
    return Livewire::actingAs($viewer)->test(Index::class, $section === null ? [] : ['section' => $section]);
}

/** Everything a refused action could have written. */
function elpStored(): string
{
    $admin = DB::connection('pgsql_admin');

    return json_encode([
        $admin->table('entries')->orderBy('id')->get(['id', 'status', 'deleted_at', 'parent_id', 'position', 'published_at', 'workflow_state'])->all(),
        $admin->table('entry_translations')->orderBy('id')->get(['entry_id', 'title', 'slug', 'status'])->all(),
    ], JSON_THROW_ON_ERROR);
}

it('says who has a page of the tree open, and leaves the row only to be read and copied', function (): void {
    [$me, $nam] = [elpMember('Chị Hoa'), elpMember('Anh <b>Nam')];
    $page = elpEntry();
    elpHold($nam, $page);

    elpIn(function () use ($me, $page): void {
        elpList($me)
            ->assertSee('Anh <b>Nam đang sửa')
            ->assertDontSeeHtml('<b>Nam')
            ->assertSee('Anh <b>Nam đang sửa trang này · ')
            ->assertSee('Anh <b>Nam đang sửa — bấm để xem trước')
            ->assertSee('Anh <b>Nam đang sửa trang này — đổi trạng thái sau khi họ lưu xong')
            ->assertSeeHtml('data-row-held')
            ->assertSeeHtml('wire:key="entry-'.$page->ulid.'-held"')
            ->assertSeeHtml('aria-describedby="why-')
            ->assertDontSee(route('admin.entries.edit', ['ulid' => $page->ulid]))
            ->assertDontSeeHtml('x-data="bsListPill"')
            ->assertDontSeeHtml('wire:click="movePageStep(')
            ->assertDontSeeHtml('data-move="to"')
            ->assertDontSeeHtml('wire:click="trash(')
            ->assertDontSeeHtml('data-path-edit')
            ->assertDontSeeHtml('data-guide="row-title-qe"')
            // what stays: a copy, a page under it, its address
            ->assertSeeHtml('wire:click="duplicate(')
            ->assertSeeHtml('data-child')
            ->assertSeeHtml('data-copy');
    });
});

it('leaves the row as it was when nobody else has it open', function (): void {
    [$me, $nam] = [elpMember('Chị Hoa'), elpMember('Anh Nam')];
    $page = elpEntry();
    elpHold($me, $page);
    DB::connection('pgsql_admin')->table('edit_sessions')->insert([
        'site_id' => 2, 'entry_id' => $page->id, 'user_id' => $nam->id, 'started_at' => now(), 'seen_at' => now(),
    ]);
    $free = fn () => elpIn(fn () => elpList($me)->assertDontSeeHtml('data-guide="row-lock"')->assertDontSeeHtml('-held"')
        ->assertSee(route('admin.entries.edit', ['ulid' => $page->ulid])));
    $free();   // the viewer's own session, and another website's

    elpHold($nam, $page);
    $this->travel(EditPresence::LIVE_SECONDS + 1)->seconds();
    $free();   // one that ended
    elpIn(fn () => elpList($me)->call('saveTitle', $page->ulid, 'Về chúng tôi'));
    expect(DB::connection('pgsql_admin')->table('entry_translations')->where('entry_id', $page->id)->value('title'))->toBe('Về chúng tôi');
});

it('names the first who came and counts the others, and never names the platform\'s staff', function (): void {
    [$me, $nam, $minh, $lan] = [elpMember('Chị Hoa'), elpMember('Anh Nam'), elpMember('Anh Minh'), elpMember('Chị Lan')];
    $staff = User::factory()->create(['name' => 'Phúc Kỹ Thuật']);
    elpIn(fn () => app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support')));
    [$many, $desk] = [elpEntry('Dịch vụ'), elpEntry('Liên hệ')];
    elpHold($nam, $many);
    $this->travel(5)->seconds();
    elpHold($minh, $many);
    elpHold($lan, $many);
    elpHold($staff, $desk);

    elpIn(fn () => elpList($me)
        ->assertSee('Anh Nam và 2 người khác đang sửa trang này')
        ->assertSee(__('admin.support.staff').' đang sửa')
        ->assertDontSee('Phúc Kỹ Thuật'));
});

it('refuses on the server what a held row does not offer, with the same reason', function (string $method, array $args, string $status = 'draft'): void {
    [$me, $nam] = [elpMember('Chị Hoa'), elpMember('Anh Nam')];
    elpEntry('Trang đầu', position: 1);
    $page = elpEntry('Giới thiệu', $status, position: 2);
    elpHold($nam, $page);
    $before = elpStored();

    elpIn(fn () => elpList($me)->call($method, $page->ulid, ...$args)
        ->assertDispatched('bs-toast', text: 'Anh Nam đang sửa trang này.', stay: true));

    expect(elpStored())->toBe($before);
})->with([
    'publish' => ['changeStatus', ['published']],
    'take off' => ['changeStatus', ['archived'], 'published'],
    'schedule' => ['scheduleEntry', ['2026-12-30T08:00']],
    'unschedule' => ['unschedule', [], 'scheduled'],
    'trash' => ['trash', []],
    'drag' => ['movePage', []],
    'one place up' => ['movePageStep', ['up']],
    'move to' => ['movePageTo', []],
    'the places to move to' => ['moveTargets', []],
]);

it('keeps a page and its sub-pages while somebody else has one of them open', function (bool $confirmed): void {
    [$me, $nam] = [elpMember('Chị Hoa'), elpMember('Anh Nam')];
    $page = elpEntry();
    $child = elpEntry('Lịch sử', parent: $page->id);
    $held = elpEntry('Đội ngũ', parent: $page->id, position: 2);
    elpHold($nam, $held);
    $before = elpStored();

    elpIn(fn () => elpList($me)->call('trash', $page->ulid, $confirmed)
        ->assertNotDispatched('entries-ask-trash')
        ->assertDispatched('bs-toast', text: 'Trang con «Đội ngũ» đang được sửa: Anh Nam đang sửa trang này. Chưa trang nào vào Thùng rác.', stay: true));

    expect(elpStored())->toBe($before);
})->with(['asked' => [false], 'confirmed' => [true]]);

it('says a sub-page is not the member\'s to delete before it says who has one open', function (bool $confirmed): void {
    [$me, $nam] = [elpMember('Chị Hoa', ['entries.view', 'entries.edit.any', 'entries.delete.own']), elpMember('Anh Nam')];
    $page = elpEntry();
    $child = elpEntry('Đội ngũ', parent: $page->id);
    DB::connection('pgsql_admin')->table('entries')->where('id', $page->id)->update(['author_id' => $me->id]);
    elpHold($nam, $child);
    $before = elpStored();

    elpIn(fn () => elpList($me)->call('trash', $page->ulid, $confirmed)
        ->assertNotDispatched('entries-ask-trash')
        ->assertDispatched('bs-toast', text: __('entries.trash_kids_refused'), stay: true));

    expect(elpStored())->toBe($before);
})->with(['asked' => [false], 'confirmed' => [true]]);

it('takes a sub-page along when only the member has it open, or the other session ended', function (bool $own): void {
    [$me, $nam] = [elpMember('Chị Hoa'), elpMember('Anh Nam')];
    $page = elpEntry();
    $child = elpEntry('Đội ngũ', parent: $page->id);
    elpHold($own ? $me : $nam, $child);
    if (! $own) {
        $this->travel(EditPresence::LIVE_SECONDS + 1)->seconds();
    }

    elpIn(fn () => elpList($me)->call('trash', $page->ulid, true));

    expect(DB::connection('pgsql_admin')->table('entries')->whereIn('id', [$page->id, $child->id])->whereNotNull('deleted_at')->count())->toBe(2);
})->with(['the member\'s own' => [true], 'ended' => [false]]);

it('draws the list and saves a rename when who has a row open cannot be read', function (): void {
    [$me, $nam] = [elpMember('Chị Hoa'), elpMember('Anh Nam')];
    $page = elpEntry();
    elpHold($nam, $page);
    Exceptions::fake();
    // a statement that really fails in place of the read, so the request's transaction would stay broken without a savepoint
    DB::connection()->beforeExecuting(function (string $sql, array $bindings, $connection): void {
        if (str_contains($sql, '"edit_sessions"')) {
            $connection->select('select 1 from no_such_table');
        }
    });

    elpIn(fn () => elpList($me)->assertSee('Giới thiệu')->assertDontSeeHtml('data-guide="row-lock"')
        ->call('saveTitle', $page->ulid, 'Về chúng tôi'));

    Exceptions::assertReported(QueryException::class);
    expect(DB::connection('pgsql_admin')->table('entry_translations')->where('entry_id', $page->id)->value('title'))->toBe('Về chúng tôi');
});

it('draws a plain status on a held post the approval flow offers the member no move on', function (): void {
    [$nam, $me] = [elpMember('Anh Nam'), elpMember('Chị Hoa', ['entries.view', 'entries.edit.any', 'entries.publish'])];
    elpIn(function (): void {
        $root = app(CreateTaxonomy::class)->handle('post_cat', null, new TaxonomyData(names: ['vi' => 'Tin tức']));
        ContentSection::query()->create(['key' => 'tin-tuc', 'label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $root->id,
            'permission_prefix' => 'entries', 'sort_order' => 1]);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'tin-tuc', active: true);
    });
    $post = elpEntry('Hội chợ', type: 'post');
    elpIn(fn () => $post->assignCategories([ContentSection::query()->where('key', 'tin-tuc')->firstOrFail()->taxonomy_id]));
    elpHold($nam, $post);

    elpIn(fn () => elpList($me, 'tin-tuc')->assertSee('Anh Nam đang sửa')->assertDontSee('đổi trạng thái sau khi họ lưu xong'));
});

it('says a member has no right to a change before it says who has the row open', function (): void {
    [$me, $nam] = [elpMember('Chị Hoa', ['entries.view']), elpMember('Anh Nam')];
    $page = elpEntry();
    elpHold($nam, $page);

    elpIn(fn () => elpList($me)->assertSee('Anh Nam đang sửa')
        ->call('changeStatus', $page->ulid, 'published')
        ->assertNotDispatched('bs-toast', text: 'Anh Nam đang sửa trang này.', stay: true));
});

it('keeps the field, and says nothing was saved, when typed text is refused', function (string $method, string $typed, string $opens): void {
    [$me, $nam] = [elpMember('Chị Hoa'), elpMember('Anh Nam')];
    $page = elpEntry();
    $before = elpStored();

    elpIn(function () use ($me, $nam, $page, $method, $typed, $opens): void {
        $list = elpList($me);
        app(EditPresence::class)->touch(EditTargetKind::Entry, $page->id, $nam);
        $list->call($method, $page->ulid, $typed)
            ->assertDispatched('bs-toast', text: 'Anh Nam đang sửa trang này. Thay đổi của bạn chưa được lưu.', stay: true)
            ->assertSet('typedUlid', $page->ulid)
            ->assertSeeHtml('wire:key="entry-'.$page->ulid.'"')
            ->assertSeeHtml('wire:key="typed-'.$page->ulid.'-1"')
            ->assertSeeHtml($opens)
            ->call($method, $page->ulid, $typed)
            ->assertSeeHtml('wire:key="typed-'.$page->ulid.'-2"');

        // free again: the same text is saved, and the row is an ordinary one
        app(EditPresence::class)->leave(EditTargetKind::Entry, $page->id, $nam);
        $list->call($method, $page->ulid, $typed)->assertSet('typedUlid', '')->assertDontSeeHtml('wire:key="typed-');
    });

    expect(elpStored())->not->toBe($before)->toContain($typed);
})->with([
    'title' => ['saveTitle', 'Our story', "editing = 'kept'"],
    'address' => ['saveSlug', 'our-story', "slugEd = 'kept'"],
]);

it('says nothing of a field left as it was', function (): void {
    [$me, $nam] = [elpMember('Chị Hoa'), elpMember('Anh Nam')];
    $page = elpEntry();
    elpHold($nam, $page);

    elpIn(fn () => elpList($me)->call('saveTitle', $page->ulid, 'Giới thiệu')->assertNotDispatched('bs-toast')->assertSet('typedUlid', ''));
});

it('does not move a page back while somebody else has it open', function (): void {
    [$me, $nam] = [elpMember('Chị Hoa'), elpMember('Anh Nam')];
    elpEntry('Trang đầu', position: 1);
    $page = elpEntry('Giới thiệu', position: 2);

    elpIn(function () use ($me, $nam, $page): void {
        $list = elpList($me)->call('movePageStep', $page->ulid, 'up')->assertSet('moveUndo.page', $page->ulid);
        app(EditPresence::class)->touch(EditTargetKind::Entry, $page->id, $nam);
        $moved = Entry::query()->orderBy('position')->pluck('id')->all();
        $list->call('undoMovePage')->assertDispatched('bs-toast', text: 'Anh Nam đang sửa trang này.', stay: true);
        expect(Entry::query()->orderBy('position')->pluck('id')->all())->toBe($moved);
    });
});

it('leaves a held row out of each bulk action, and counts it', function (string $action, string $from, string $column): void {
    [$me, $nam] = [elpMember('Chị Hoa'), elpMember('Anh Nam')];
    [$held, $free] = [elpEntry('Dịch vụ', $from), elpEntry('Liên hệ', $from)];
    elpHold($nam, $held);
    $stored = fn (Entry $entry): mixed => DB::connection('pgsql_admin')->table('entries')->where('id', $entry->id)->value($column);
    $before = $stored($held);

    elpIn(function () use ($me, $held, $free, $from, $action): void {
        $list = elpList($me)->set('selected', [$held->ulid, $free->ulid]);
        // the line under the bar speaks for its first button, «Đăng»: a live page is left out for being live
        if ($from === 'draft') {
            $list->assertSee('1 trang đang có người khác sửa');
        }
        $list->call($action)->assertSet('selected', []);
        // a move to the Trash is said in the list's own message, the one with «Hoàn tác»
        $action === 'bulkTrash'
            ? expect($list->get('toastMsg'))->toContain('Bỏ qua 1 trang đang có người khác sửa.')
            : $list->assertDispatched('bs-toast', fn (string $event, array $params): bool => str_contains((string) ($params['text'] ?? ''), 'Bỏ qua 1 trang đang có người khác sửa.'));
    });

    expect($stored($held))->toBe($before)->and($stored($free))->not->toBe($before);
})->with([
    'publish' => ['bulkPublish', 'draft', 'status'],
    'take off' => ['bulkUnpublish', 'published', 'status'],
    'to draft' => ['bulkDraft', 'published', 'status'],
    'trash' => ['bulkTrash', 'draft', 'deleted_at'],
]);

it('says in the message how many rows a bulk action left to somebody else, and copies a held row', function (): void {
    [$me, $nam] = [elpMember('Chị Hoa'), elpMember('Anh Nam')];
    [$held, $free] = [elpEntry('Dịch vụ'), elpEntry('Liên hệ')];
    elpHold($nam, $held);

    elpIn(function () use ($me, $held, $free): void {
        $said = '';
        elpList($me)->set('selected', [$held->ulid, $free->ulid])->call('bulkPublish')
            ->assertDispatched('bs-toast', function (string $event, array $params) use (&$said): bool {
                $said = (string) ($params['text'] ?? '');

                return true;
            });
        expect($said)->toContain('Bỏ qua 1 trang đang có người khác sửa.');

        elpList($me)->set('selected', [$held->ulid])->call('bulkDuplicate');
        expect(Entry::query()->where('type', 'page')->count())->toBe(3);
    });
});

it('refuses a workflow move on a held post, one by one and in bulk', function (): void {
    [$nam, $me] = [elpMember('Anh Nam'), elpMember('Chị Hoa', ['entries.view', 'entries.edit.any', 'entries.publish', 'entries.submit', 'entries.review', 'entries.approve'])];
    elpIn(function (): void {
        $root = app(CreateTaxonomy::class)->handle('post_cat', null, new TaxonomyData(names: ['vi' => 'Tin tức']));
        ContentSection::query()->create(['key' => 'tin-tuc', 'label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $root->id,
            'permission_prefix' => 'entries', 'sort_order' => 1]);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'tin-tuc', active: true);
    });
    $post = elpEntry('Hội chợ', type: 'post');
    elpIn(fn () => $post->assignCategories([ContentSection::query()->where('key', 'tin-tuc')->firstOrFail()->taxonomy_id]));

    elpIn(function () use ($me, $nam, $post): void {
        $html = elpList($me, 'tin-tuc')->html();
        expect(preg_match('/data-wf="([^"]+)" data-row="'.$post->ulid.'"/', $html, $found))->toBe(1);
        app(EditPresence::class)->touch(EditTargetKind::Entry, $post->id, $nam);
        $before = Entry::query()->findOrFail($post->id)->only(['status', 'workflow_state']);

        elpList($me, 'tin-tuc')->assertDontSeeHtml('data-wf="'.$found[1].'"')
            ->call('applyTransition', $post->ulid, $found[1])
            ->assertDispatched('bs-toast', text: 'Anh Nam đang sửa bài viết này.', stay: true)
            ->set('selected', [$post->ulid])->call('bulkTransition', $found[1]);

        expect(Entry::query()->findOrFail($post->id)->only(['status', 'workflow_state']))->toBe($before);
    });
});

it('calls a document a document', function (): void {
    [$me, $nam] = [elpMember('Chị Hoa'), elpMember('Anh Nam')];
    DB::connection('pgsql_admin')->table('site_features')->upsert(
        [['site_id' => 1, 'feature_key' => LegalDocumentSection::FEATURE, 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]],
        ['site_id', 'feature_key'], ['value', 'updated_at']);
    elpIn(fn () => app(OpenLegalDocumentSection::class)->handle());
    $doc = elpEntry('Nghị định về hóa đơn', type: 'post');
    elpIn(fn () => $doc->assignCategories([ContentSection::query()->where('key', LegalDocumentSection::KEY)->firstOrFail()->taxonomy_id]));
    elpHold($nam, $doc);

    elpIn(fn () => elpList($me, LegalDocumentSection::KEY)->assertSee('Anh Nam đang sửa văn bản này')
        ->call('trash', $doc->ulid)->assertDispatched('bs-toast', text: 'Anh Nam đang sửa văn bản này.', stay: true));
});

it('locks nothing in the Trash', function (): void {
    [$me, $nam] = [elpMember('Chị Hoa'), elpMember('Anh Nam')];
    $page = elpEntry();
    elpHold($nam, $page);
    elpIn(fn () => Entry::query()->findOrFail($page->id)->delete());

    elpIn(fn () => elpList($me)->call('setTab', 'trash')->assertSee('Giới thiệu')->assertDontSeeHtml('data-guide="row-lock"')
        ->call('restore', $page->ulid));
    expect(DB::connection('pgsql_admin')->table('entries')->where('id', $page->id)->value('deleted_at'))->toBeNull();
});

it('reads who is there once, however many rows are held', function (): void {
    [$me, $nam] = [elpMember('Chị Hoa'), elpMember('Anh Nam')];
    $pages = array_map(fn (int $i): Entry => elpEntry('Trang '.$i, position: $i), range(1, 20));
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = $query->sql;
    });
    $count = function () use ($me, $pages, &$statements): array {
        elpIn(fn () => elpList($me)); // warms what is read once
        $out = [];
        foreach ([[], [$pages[0]->ulid, $pages[1]->ulid]] as $ticked) {
            elpIn(function () use ($me, $ticked, &$statements, &$out): void {
                $list = elpList($me);
                $statements = [];
                $list->set('selected', $ticked);
                $out[] = [count($statements), count(array_filter($statements, fn (string $sql): bool => str_contains($sql, '"edit_sessions"')))];
            });
        }

        return $out;
    };

    elpHold($nam, $pages[0]);
    $one = $count();
    foreach (array_slice($pages, 1) as $page) {
        elpHold($nam, $page);
    }

    expect(array_column($one, 1))->toBe([1, 1])->and($count())->toBe($one);
});
