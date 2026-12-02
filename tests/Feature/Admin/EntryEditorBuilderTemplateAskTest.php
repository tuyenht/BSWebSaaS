<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Builder\PageTemplateLibrary;
use App\Modules\Admin\Support\Builder\TemplateMedia;
use App\Modules\Admin\Support\EntryProseBody;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Theme\Components\BlockReference;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * «Mẫu trang dựng sẵn» of «Trình dựng» (board 27) on a page that already has blocks: the editor asks
 * first («Áp mẫu … cho trang …?») and nothing changes, nothing is copied, until «Thêm vào cuối trang»
 * or «Thay toàn bộ N khối» is chosen; either is one change of the layout, so «Hoàn tác» takes it back.
 * Replacing keeps the page's limits (blocks, shared blocks, bytes). An empty page takes a template at once.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    Storage::fake('r2');
    config(['media.storage_enforce' => false]);
});

afterEach(function (): void {
    if (isset($this->tasDir)) {
        File::deleteDirectory($this->tasDir);
    }
});

/** A member of the current site with the page editor's rights and media.upload (call inside the site's tenancy). */
function tasMember(): User
{
    $user = User::factory()->create();
    grantRole($user, 'tas-editor', ['entries.view', 'entries.create', 'entries.edit.any', 'media.view', 'media.upload']);

    return $user->fresh() ?? $user;
}

/** A draft page of the current site with $blocks. */
function tasPage(User $by, array $blocks): Entry
{
    $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $by->id, 'meta' => []]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu công ty', 'slug' => 'gioi-thieu-'.Str::lower(Str::random(6)), 'status' => 'draft', 'body' => ['blocks' => $blocks]]);

    return $entry->fresh() ?? $entry;
}

/** The first template of the library that has pictures, with its blocks. */
function tasWithPictures(): array
{
    $library = app(PageTemplateLibrary::class);
    foreach ($library->templates() as $card) {
        $template = $library->template($card['key']);
        if ($template !== null && TemplateMedia::slotsIn($template['blocks']) !== []) {
            return $template;
        }
    }
    throw new RuntimeException('no template with pictures');
}

/** Two blocks the member wrote. */
function tasOwnBlocks(): array
{
    return [
        ['type' => 'hero', 'props' => ['heading' => 'Đầu trang riêng']],
        ['type' => 'cta', 'props' => ['heading' => 'Gọi ngay']],
    ];
}

/**
 * A library of its own (files in a temporary folder, read as the platform's library is), holding
 * `template:big` with $blocks; the editor reads it in place of the platform's.
 */
function tasLibrary(object $test, array $blocks): string
{
    $dir = sys_get_temp_dir().'/tas-library-'.Str::lower(Str::random(10));
    File::ensureDirectoryExists($dir);
    $test->tasDir = $dir;
    $real = base_path('database/page-templates');
    File::copy($real.'/sample-registry.json', $dir.'/sample-registry.json');
    File::copy($real.'/media.json', $dir.'/media.json');
    File::put($dir.'/block-presets.json', json_encode(['items' => []]));
    File::put($dir.'/templates.json', json_encode(['items' => [[
        'key' => 'template:big', 'group' => 'Thử', 'label' => 'Mẫu lớn', 'desc' => 'Thử giới hạn', 'icon' => 'ri-file-line',
        'body' => ['vi' => $blocks],
    ]]], JSON_UNESCAPED_UNICODE));
    app()->instance(PageTemplateLibrary::class, new PageTemplateLibrary($dir));

    return 'template:big';
}

it('applies a template to an empty page at once, asking nothing', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = tasMember();
        $template = tasWithPictures();
        $page = tasPage($member, []);

        $component = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid]);
        $version = $component->get('layoutVersion');
        $component->call('applyPageTemplate', $template['key'])
            ->assertHasNoErrors()
            ->assertReturned(['at' => 0])
            ->assertDispatched('bs-toast', fn (string $name, array $params): bool => str_contains($params['text'], __('entries.tpl.applied', ['name' => $template['label']])));

        expect(array_column($component->get('blocks'), 'type'))->toBe(array_column($template['blocks'], 'type'))
            ->and($component->get('layoutVersion'))->toBe($version + 1);
    });
});

it('asks before a template goes onto a page that has blocks, changing nothing and copying no picture', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = tasMember();
        $template = tasWithPictures();
        $page = tasPage($member, tasOwnBlocks());

        $component = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid]);
        $version = $component->get('layoutVersion');
        $component->call('applyPageTemplate', $template['key'])
            ->assertHasNoErrors()
            ->assertReturned(['ask' => ['n' => 2, 'm' => count($template['blocks']), 'name' => $template['label'], 'page' => 'Giới thiệu công ty']])
            ->assertNotDispatched('bs-toast');

        // «Huỷ» sends nothing more: the page is as it was
        expect($component->get('blocks'))->toBe(tasOwnBlocks())
            ->and($component->get('layoutVersion'))->toBe($version)
            ->and(Media::query()->withTrashed()->count())->toBe(0);

        // a mode that is not one of the two answers is the question again
        $component->call('applyPageTemplate', $template['key'], 'other')
            ->assertReturned(fn (mixed $r): bool => is_array($r) && isset($r['ask']));
        expect($component->get('blocks'))->toBe(tasOwnBlocks())
            ->and(Media::query()->withTrashed()->count())->toBe(0);
    });
});

it('asks on a written body too, naming an untitled page so', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = tasMember();
        $page = tasPage($member, [['type' => EntryProseBody::TYPE, 'props' => ['html' => '<p>Lời giới thiệu riêng</p>']]]);
        $template = tasWithPictures();

        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->assertSet('prose', true)
            ->set('title', '  ')
            ->call('applyPageTemplate', $template['key'])
            ->assertReturned(fn (mixed $r): bool => ($r['ask']['n'] ?? null) === 1 && ($r['ask']['page'] ?? null) === __('entries.untitled'))
            ->assertSet('prose', true);
    });
});

it('adds the template at the end with «Thêm vào cuối trang», as one change', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = tasMember();
        $template = tasWithPictures();
        $page = tasPage($member, tasOwnBlocks());

        $component = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid]);
        $version = $component->get('layoutVersion');
        $component->call('applyPageTemplate', $template['key'], 'append')
            ->assertHasNoErrors()
            ->assertReturned(['at' => 2])
            ->assertDispatched('bs-toast', fn (string $name, array $params): bool => str_contains($params['text'], __('entries.tpl.inserted', ['n' => count($template['blocks']), 'name' => $template['label']])));

        $blocks = $component->get('blocks');
        expect(array_slice($blocks, 0, 2))->toBe(tasOwnBlocks())
            ->and(array_column(array_slice($blocks, 2), 'type'))->toBe(array_column($template['blocks'], 'type'))
            ->and($component->get('layoutVersion'))->toBe($version + 1)
            ->and(Media::query()->count())->toBeGreaterThan(0);
    });
});

it('replaces every block with «Thay toàn bộ», and «Hoàn tác» brings them back', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = tasMember();
        $template = tasWithPictures();
        $page = tasPage($member, tasOwnBlocks());

        $component = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid]);
        // what the builder keeps as the step before (snapNow: the blocks as the editor holds them)
        $own = $component->get('blocks');
        $before = json_encode($own, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $version = $component->get('layoutVersion');
        $component->call('applyPageTemplate', $template['key'], 'replace')
            ->assertHasNoErrors()
            ->assertReturned(['at' => 0])
            ->assertDispatched('bs-toast', fn (string $name, array $params): bool => str_contains($params['text'], __('entries.tpl.replaced', ['n' => 2, 'name' => $template['label']])));

        $blocks = $component->get('blocks');
        expect(array_column($blocks, 'type'))->toBe(array_column($template['blocks'], 'type'))
            ->and(json_encode($blocks, JSON_UNESCAPED_UNICODE))->not->toContain('Đầu trang riêng')
            ->and($component->get('lookSplit'))->toBe([])
            ->and($component->get('layoutVersion'))->toBe($version + 1);
        $copied = Media::query()->count();
        expect($copied)->toBeGreaterThan(0);

        $component->call('restoreLayout', $before, $version + 1)
            ->assertReturned($version + 2);
        expect($component->get('blocks'))->toBe($own)
            ->and(json_encode($own, JSON_UNESCAPED_UNICODE))->toContain('Đầu trang riêng')
            ->and(Media::query()->count())->toBe($copied);
    });
});

it('replaces a written body as well', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = tasMember();
        $page = tasPage($member, [['type' => EntryProseBody::TYPE, 'props' => ['html' => '<p>Lời giới thiệu riêng</p>']]]);
        $template = tasWithPictures();

        $component = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->call('applyPageTemplate', $template['key'], 'replace')
            ->assertHasNoErrors()
            ->assertSet('prose', false)
            ->assertSet('bodyHtml', '');
        expect(array_column($component->get('blocks'), 'type'))->toBe(array_column($template['blocks'], 'type'));
    });
});

it('measures a replacement on the template alone: a full page may still take one in place of its blocks', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = tasMember();
        $template = tasWithPictures();
        $full = array_fill(0, ValidPageJson::MAX_BLOCKS - 1, ['type' => 'cta', 'props' => ['heading' => 'Gọi ngay']]);
        $page = tasPage($member, $full);

        $component = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->call('applyPageTemplate', $template['key'], 'append')
            ->assertHasErrors('blocks')
            ->assertReturned(['error' => __('entries.tpl.err_full', ['n' => count($template['blocks']), 'max' => ValidPageJson::MAX_BLOCKS])]);
        expect($component->get('blocks'))->toHaveCount(ValidPageJson::MAX_BLOCKS - 1)
            ->and(Media::query()->withTrashed()->count())->toBe(0);

        $component->call('applyPageTemplate', $template['key'], 'replace')->assertHasNoErrors();
        expect($component->get('blocks'))->toHaveCount(count($template['blocks']));
    });
});

it('refuses a replacement over the page\'s limits, keeping the page as it was', function (string $over): void {
    $blocks = match ($over) {
        'blocks' => array_fill(0, ValidPageJson::MAX_BLOCKS + 1, ['type' => 'cta', 'props' => ['heading' => 'Gọi ngay']]),
        'shared' => array_map(fn (): array => ['type' => BlockReference::TYPE, 'props' => ['block' => (string) Str::ulid()]], range(0, BlockReference::LIST_MAX)),
        'bytes' => array_fill(0, 4, ['type' => 'hero', 'props' => ['heading' => str_repeat('Chữ dài ', 9000)]]),
    };
    $key = tasLibrary($this, $blocks);
    $why = match ($over) {
        'blocks' => __('entries.tpl.err_full', ['n' => count($blocks), 'max' => ValidPageJson::MAX_BLOCKS]),
        'shared' => __('entries.err_block_refs_too_many', ['max' => BlockReference::LIST_MAX]),
        'bytes' => __('entries.tpl.err_big', ['max' => intdiv(ValidPageJson::MAX_BYTES, 1024)]),
    };

    app(Tenancy::class)->enter(1, function () use ($key, $why): void {
        $member = tasMember();
        $page = tasPage($member, tasOwnBlocks());

        $component = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid]);
        $version = $component->get('layoutVersion');
        $component->call('applyPageTemplate', $key, 'replace')
            ->assertHasErrors('blocks')
            ->assertReturned(['error' => $why])
            ->assertNotDispatched('bs-toast');
        expect($component->get('blocks'))->toBe(tasOwnBlocks())
            ->and($component->get('layoutVersion'))->toBe($version);
    });
})->with(['blocks', 'shared', 'bytes']);

it('asks the page\'s rights again for each answer, copying nothing when they are gone', function (?string $mode): void {
    app(Tenancy::class)->enter(1, function () use ($mode): void {
        $member = User::factory()->create();
        grantRole($member, 'tas-own', ['entries.view', 'entries.create', 'entries.edit.own', 'media.view', 'media.upload']);
        $member = $member->fresh() ?? $member;
        $page = tasPage($member, tasOwnBlocks());
        $component = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid]);

        // the page handed to another author while the question is open
        Entry::query()->whereKey($page->id)->update(['author_id' => tasMember()->id]);
        $component->call('applyPageTemplate', tasWithPictures()['key'], $mode)->assertForbidden();
        expect(Media::query()->withTrashed()->count())->toBe(0);
    });
})->with(['append', 'replace', 'ask' => [null]]);

it('draws the question and the «Áp nhầm» line in the template dialog, still there once a template is applied', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = tasMember();
        $page = tasPage($member, []);

        $component = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->call('openBuilder')
            ->assertSeeHtml('data-tpl-undo-hint')
            ->assertSee(__('entries.tpl.undo_hint'))
            ->assertSeeHtml('data-tpl-ask')
            ->assertSeeHtml('role="alertdialog"')
            ->assertSeeHtml('data-tpl-append')
            ->assertSee(__('entries.tpl.ask_append'))
            // the question's words go to the dialog's script, filled there from the editor's numbers
            ->assertSeeHtml('ask_title')
            ->assertSeeHtml('ask_text')
            ->assertSeeHtml('ask_replace')
            ->call('applyPageTemplate', tasWithPictures()['key'])
            ->assertHasNoErrors()
            ->assertSeeHtml('data-tpl-undo-hint')
            ->assertSee(__('entries.tpl.undo_hint'));
        expect($component->get('blocks'))->not->toBe([]);
    });
});
