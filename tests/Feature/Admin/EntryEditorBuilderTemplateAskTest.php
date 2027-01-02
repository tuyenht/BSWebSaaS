<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Builder\PageTemplateLibrary;
use App\Modules\Admin\Support\Builder\TemplateMedia;
use App\Modules\Admin\Support\EntryProseBody;
use App\Modules\Cms\Enums\RevisionKind;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryRevision;
use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Support\MediaStorage;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Services\SiteCounters;
use App\Modules\Theme\Components\BlockReference;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Fixtures\StorefrontCards;

/*
 * «Mẫu trang dựng sẵn» of «Trình dựng» (board 27) on a page that already has blocks: the editor asks
 * first («Áp mẫu … cho trang …?») and nothing changes, nothing is copied, until «Thêm vào cuối trang»
 * or «Thay toàn bộ N khối» is chosen on the layout the question was asked about; either is one change of
 * the layout, so «Hoàn tác» takes it back. Every limit (blocks, shared blocks, bytes) is checked before
 * any picture is copied. An empty page takes a template at once.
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

/** Two blocks the member wrote, with the block ids a saved page holds. */
function tasOwnBlocks(): array
{
    return [
        ['id' => 'khoi-dau-trang', 'type' => 'hero', 'props' => ['heading' => 'Đầu trang riêng']],
        ['id' => 'khoi-goi-ngay', 'type' => 'cta', 'props' => ['heading' => 'Gọi ngay']],
    ];
}

/**
 * A library of its own (files in a temporary folder, read as the platform's library is), holding
 * `template:big` with $blocks and, when $preset is given, the block preset `preset:big` with those blocks;
 * the pictures they name are the platform library's files. The editor reads it in place of the platform's.
 */
function tasLibrary(object $test, array $blocks, array $preset = []): string
{
    $dir = sys_get_temp_dir().'/tas-library-'.Str::lower(Str::random(10));
    File::ensureDirectoryExists($dir);
    $test->tasDir = $dir;
    $real = base_path('database/page-templates');
    File::copy($real.'/sample-registry.json', $dir.'/sample-registry.json');
    File::copy($real.'/media.json', $dir.'/media.json');
    $files = array_column(json_decode((string) File::get($real.'/media.json'), true)['slots'], 'file', 'slot');
    foreach (TemplateMedia::slotsIn([$blocks, $preset]) as $slot) {
        File::ensureDirectoryExists(dirname($dir.'/'.$files[$slot]));
        File::copy($real.'/'.$files[$slot], $dir.'/'.$files[$slot]);
    }
    File::put($dir.'/block-presets.json', json_encode(['items' => $preset === [] ? [] : [[
        'key' => 'preset:big', 'group' => 'Thử', 'label' => 'Khối lớn', 'hint' => 'Thử giới hạn', 'icon' => 'ri-file-line',
        'body' => ['vi' => $preset],
    ]]], JSON_UNESCAPED_UNICODE));
    File::put($dir.'/templates.json', json_encode(['items' => [[
        'key' => 'template:big', 'group' => 'Thử', 'label' => 'Mẫu lớn', 'desc' => 'Thử giới hạn', 'icon' => 'ri-file-line',
        'body' => ['vi' => $blocks],
    ]]], JSON_UNESCAPED_UNICODE));
    app()->instance(PageTemplateLibrary::class, new PageTemplateLibrary($dir));

    return 'template:big';
}

/** A hero block whose heading is $words times «Chữ dài » (11 bytes each), with a library picture when $picture. */
function tasBigHero(int $words, bool $picture = false): array
{
    return ['type' => 'hero', 'props' => ['heading' => str_repeat('Chữ dài ', $words)] + ($picture ? ['image_url' => ['media' => 'hero-1']] : [])];
}

/** The library's storage total of the current site, as counted. */
function tasStored(): mixed
{
    return app(SiteCounters::class)->read([MediaStorage::BYTES])['values'][MediaStorage::BYTES] ?? null;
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
            ->assertReturned(['ask' => ['n' => 2, 'm' => count($template['blocks']), 'name' => $template['label'], 'page' => 'Giới thiệu công ty', 'v' => $version]])
            ->assertNotDispatched('bs-toast');

        // «Huỷ» sends nothing more: the page is as it was
        expect($component->get('blocks'))->toBe(tasOwnBlocks())
            ->and($component->get('layoutVersion'))->toBe($version)
            ->and(Media::query()->withTrashed()->count())->toBe(0);

        // a mode that is not one of the two answers is the question again
        $component->call('applyPageTemplate', $template['key'], 'other', $version)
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
        $component->call('applyPageTemplate', $template['key'], 'append', $version)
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

it('applies an answer only on the layout it was asked about: no version, an old one or a changed page asks again', function (string $mode): void {
    app(Tenancy::class)->enter(1, function () use ($mode): void {
        $member = tasMember();
        $template = tasWithPictures();
        $page = tasPage($member, tasOwnBlocks());
        $component = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid]);
        $asked = [];
        $component->call('applyPageTemplate', $template['key'])->assertReturned(function (mixed $r) use (&$asked): bool {
            $asked = $r['ask'] ?? [];

            return ($asked['n'] ?? null) === 2 && is_int($asked['v'] ?? null);
        });

        // sent with no version, or one the layout never had, as a direct call would: the question again
        foreach ([null, $asked['v'] - 1, $asked['v'] + 1, (string) $asked['v']] as $wrong) {
            $component->call('applyPageTemplate', $template['key'], $mode, $wrong)
                ->assertHasNoErrors()
                ->assertReturned(['ask' => ['n' => 2, 'm' => count($template['blocks']), 'name' => $template['label'], 'page' => 'Giới thiệu công ty', 'v' => $asked['v']]])
                ->assertNotDispatched('bs-toast');
        }
        expect($component->get('blocks'))->toBe(tasOwnBlocks())
            ->and($component->get('layoutVersion'))->toBe($asked['v'])
            ->and(Media::query()->withTrashed()->count())->toBe(0);

        // the page changed while the question was open: asked again, with the blocks it has now
        $component->call('addBlock', 'cta');
        $component->call('applyPageTemplate', $template['key'], $mode, $asked['v'])
            ->assertHasNoErrors()
            ->assertReturned(fn (mixed $r): bool => ($r['ask']['n'] ?? null) === 3 && ($r['ask']['v'] ?? null) === $asked['v'] + 1)
            ->assertNotDispatched('bs-toast');
        expect($component->get('blocks'))->toHaveCount(3)
            ->and(Media::query()->withTrashed()->count())->toBe(0);

        // answered on the layout as it is now: applied
        $component->call('applyPageTemplate', $template['key'], $mode, $asked['v'] + 1)
            ->assertHasNoErrors()
            ->assertReturned(['at' => $mode === 'append' ? 3 : 0]);
        expect($component->get('blocks'))->toHaveCount(($mode === 'append' ? 3 : 0) + count($template['blocks']))
            ->and($component->get('layoutVersion'))->toBe($asked['v'] + 2);
    });
})->with(['append', 'replace']);

it('counts a change typed in the same request: an answer riding with it asks again, a question riding with it gives the version after it', function (string $mode): void {
    app(Tenancy::class)->enter(1, function () use ($mode): void {
        $member = tasMember();
        $template = tasWithPictures();
        $component = Livewire::actingAs($member)->test(Editor::class, ['ulid' => tasPage($member, tasOwnBlocks())->ulid]);
        $version = $component->get('layoutVersion');

        // the question sent along with a heading typed: it names the version the layout has once that change is in
        $asked = [];
        $component->update(
            calls: [['method' => 'applyPageTemplate', 'params' => [$template['key']], 'path' => '']],
            updates: ['blocks.0.props.heading' => 'Gõ trước khi hỏi'],
        )->assertReturned(function (mixed $r) use (&$asked): bool {
            $asked = $r['ask'] ?? [];

            return true;
        });
        expect($asked['v'] ?? null)->toBe($version + 1)
            ->and($component->get('layoutVersion'))->toBe($version + 1);

        // the answer sent along with another heading typed: nothing applied, asked again on the layout after it
        $component->update(
            calls: [['method' => 'applyPageTemplate', 'params' => [$template['key'], $mode, $asked['v']], 'path' => '']],
            updates: ['blocks.0.props.heading' => 'Gõ cùng lúc trả lời'],
        )->assertHasNoErrors()->assertNotDispatched('bs-toast')
            ->assertReturned(fn (mixed $r): bool => ($r['ask']['n'] ?? null) === 2 && ($r['ask']['v'] ?? null) === $version + 2);
        expect($component->get('blocks'))->toHaveCount(2)
            ->and($component->get('blocks.0.props.heading'))->toBe('Gõ cùng lúc trả lời')
            ->and(Media::query()->withTrashed()->count())->toBe(0);

        // answered on its own with the version it was last given: applied, the typed heading kept when appended
        $component->call('applyPageTemplate', $template['key'], $mode, $version + 2)
            ->assertHasNoErrors()
            ->assertReturned(['at' => $mode === 'append' ? 2 : 0]);
        expect($component->get('blocks'))->toHaveCount(($mode === 'append' ? 2 : 0) + count($template['blocks']));
    });
})->with(['append', 'replace']);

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
        $component->call('applyPageTemplate', $template['key'], 'replace', $version)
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

it('replaces a written body as well, and «Hoàn tác» brings the written text back', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = tasMember();
        $page = tasPage($member, [['type' => EntryProseBody::TYPE, 'props' => ['html' => '<p>Lời giới thiệu riêng</p>']]]);
        $template = tasWithPictures();

        $component = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])->assertSet('prose', true);
        // what the builder keeps as the step before on a written body (snapNow): its one formatted-text block
        $written = $component->get('bodyHtml');
        $look = $component->get('proseLook');
        $before = (string) json_encode([['type' => EntryProseBody::TYPE, 'props' => $look + ['html' => $written]]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $version = $component->get('layoutVersion');

        $component->call('applyPageTemplate', $template['key'], 'replace', $version)
            ->assertHasNoErrors()
            ->assertSet('prose', false)
            ->assertSet('bodyHtml', '');
        expect(array_column($component->get('blocks'), 'type'))->toBe(array_column($template['blocks'], 'type'))
            ->and($component->get('layoutVersion'))->toBe($version + 1);

        $component->call('restoreLayout', $before, $version + 1)
            ->assertHasNoErrors()
            ->assertReturned($version + 2)
            ->assertSet('prose', true)
            ->assertSet('blocks', []);
        expect($component->get('bodyHtml'))->toBe($written)->toContain('Lời giới thiệu riêng')
            ->and($component->get('proseLook'))->toBe($look);
    });
});

it('leaves no block chosen and no form open after either answer', function (string $mode): void {
    app(Tenancy::class)->enter(1, function () use ($mode): void {
        $member = tasMember();
        $component = Livewire::actingAs($member)->test(Editor::class, ['ulid' => tasPage($member, tasOwnBlocks())->ulid])
            ->call('toggleBlock', 1)
            ->assertSet('openBlock', 1);
        $component->call('applyPageTemplate', tasWithPictures()['key'], $mode, $component->get('layoutVersion'))
            ->assertHasNoErrors()
            ->assertSet('openBlock', null);
    });
})->with(['append', 'replace']);

it('still keeps the old text as a version at the next save when a template replaces a body shown converted', function (): void {
    $key = tasLibrary($this, [['type' => 'cta', 'props' => ['heading' => 'Khối của mẫu']]]);

    app(Tenancy::class)->enter(1, function () use ($key): void {
        $member = tasMember();
        $page = tasPage($member, [
            ['type' => EntryProseBody::PLAIN_TYPE, 'props' => ['paragraphs' => ['Đoạn một']]],
            ['type' => EntryProseBody::PLAIN_TYPE, 'props' => ['paragraphs' => ['Đoạn hai']]],
        ]);
        $component = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->assertSet('prose', true)
            ->assertSet('converted', true);
        $component->call('applyPageTemplate', $key, 'replace', $component->get('layoutVersion'))
            ->assertHasNoErrors()
            ->assertSet('prose', false)
            ->call('save')
            ->assertHasNoErrors();

        $kept = EntryRevision::query()->where('entry_id', $page->id)->where('kind', RevisionKind::Baseline->value)->sole();
        expect(array_column($kept->snapshot['body']['blocks'], 'type'))->toBe([EntryProseBody::PLAIN_TYPE, EntryProseBody::PLAIN_TYPE])
            ->and(array_column($page->fresh()?->translationFor('vi')?->body['blocks'] ?? [], 'type'))->toBe(['cta']);
    });
});

it('still keeps the old text as a version when the replacement was edited, undone or redone before the save', function (bool $redo): void {
    $key = tasLibrary($this, [['type' => 'cta', 'props' => ['heading' => 'Khối của mẫu']]]);

    app(Tenancy::class)->enter(1, function () use ($key, $redo): void {
        $member = tasMember();
        $page = tasPage($member, [
            ['type' => EntryProseBody::PLAIN_TYPE, 'props' => ['paragraphs' => ['Đoạn một']]],
            ['type' => EntryProseBody::PLAIN_TYPE, 'props' => ['paragraphs' => ['Đoạn hai']]],
        ]);
        $json = fn (array $layout): string => (string) json_encode($layout, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $component = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])->assertSet('converted', true);
        // the steps as the builder keeps them (snapNow): the written text, the template, the template edited
        $written = $json([['type' => EntryProseBody::TYPE, 'props' => $component->get('proseLook') + ['html' => $component->get('bodyHtml')]]]);
        $component->call('applyPageTemplate', $key, 'replace', $component->get('layoutVersion'))->assertHasNoErrors();
        $template = $json($component->get('blocks'));
        $component->set('blocks.0.props.heading', 'Đã sửa');
        $edited = $json($component->get('blocks'));

        foreach ($redo ? [$template, $written, $template, $edited] : [$template] as $step) {
            $version = $component->get('layoutVersion');
            $component->call('restoreLayout', $step, $version)->assertReturned($version + 1);
        }
        $component->assertSet('prose', false)->call('save')->assertHasNoErrors();

        $kept = EntryRevision::query()->where('entry_id', $page->id)->where('kind', RevisionKind::Baseline->value)->sole();
        expect(array_column($kept->snapshot['body']['blocks'], 'type'))->toBe([EntryProseBody::PLAIN_TYPE, EntryProseBody::PLAIN_TYPE])
            ->and($page->fresh()?->translationFor('vi')?->body['blocks'][0]['props']['heading'] ?? null)->toBe($redo ? 'Đã sửa' : 'Khối của mẫu');

        // kept once: the next save has nothing older to keep
        $component->assertSet('converted', false)->set('blocks.0.props.heading', 'Lần sau')->call('save')->assertHasNoErrors();
        expect(EntryRevision::query()->where('entry_id', $page->id)->where('kind', RevisionKind::Baseline->value)->count())->toBe(1);
    });
})->with(['undone' => [false], 'undone to the text and redone' => [true]]);

it('replaces nothing on a page «Hoàn tác» could not bring back, saying so, and does once it can', function (string $body): void {
    $key = tasLibrary($this, [['type' => 'cta', 'props' => ['heading' => 'Khối của mẫu']]]);

    app(Tenancy::class)->enter(1, function () use ($key, $body): void {
        $member = tasMember();
        $written = $body === 'written text';
        $page = tasPage($member, $written ? [['type' => EntryProseBody::TYPE, 'props' => ['html' => '<p>Cũ</p>']]] : tasOwnBlocks());
        $component = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])->assertSet('prose', $written);
        // typed since the last save, past what a page may hold
        $field = $written ? 'bodyHtml' : 'blocks.0.props.heading';
        $long = str_repeat('a', ValidPageJson::MAX_BYTES + 1000);
        $component->set($field, $written ? "<p>{$long}</p>" : $long);
        $version = $component->get('layoutVersion');
        $blocks = $component->get('blocks');
        $html = $component->get('bodyHtml');

        // what the builder would keep as the step before: refused by «Hoàn tác»
        $step = $written ? [['type' => EntryProseBody::TYPE, 'props' => ['html' => $html]]] : $blocks;
        $component->call('restoreLayout', (string) json_encode($step, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $version)->assertReturned(null);

        // the question itself already says so of both answers, and each is refused in the same words
        $why = __('entries.tpl.err_undo_big', ['max' => intdiv(ValidPageJson::MAX_BYTES, 1024)]);
        expect($why)->toContain('256 KB');
        $component->call('applyPageTemplate', $key)
            ->assertReturned(fn (mixed $r): bool => ($r['ask']['why'] ?? null) === $why && ($r['ask']['both'] ?? null) === true);

        foreach (['replace', 'append'] as $mode) {
            $component->call('applyPageTemplate', $key, $mode, $version)
                ->assertHasErrors('blocks')
                ->assertReturned(['error' => $why])
                ->assertNotDispatched('bs-toast');
        }
        expect($component->get('blocks'))->toBe($blocks)
            ->and($component->get('bodyHtml'))->toBe($html)
            ->and($component->get('prose'))->toBe($written)
            ->and($component->get('layoutVersion'))->toBe($version);

        $component->set($field, $written ? '<p>Ngắn</p>' : 'Ngắn');
        $component->call('applyPageTemplate', $key, 'replace', $component->get('layoutVersion'))
            ->assertHasNoErrors()
            ->assertReturned(['at' => 0]);
        expect(array_column($component->get('blocks'), 'type'))->toBe(['cta']);
    });
})->with(['blocks', 'written text']);

it('does not replace a page «Hoàn tác» could not bring back for its count or its kinds, and adds to it when it can', function (string $over): void {
    $key = tasLibrary($this, [['type' => 'cta', 'props' => ['heading' => 'Khối của mẫu']]]);

    app(Tenancy::class)->enter(1, function () use ($key, $over): void {
        $member = tasMember();
        $page = tasPage($member, $over === 'blocks'
            ? array_fill(0, ValidPageJson::MAX_BLOCKS + 1, ['type' => 'cta', 'props' => ['heading' => 'Gọi ngay']])
            : array_map(fn (): array => ['type' => BlockReference::TYPE, 'props' => ['block' => (string) Str::ulid()]], range(0, BlockReference::LIST_MAX)));
        $component = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid]);
        $version = $component->get('layoutVersion');
        $had = count($component->get('blocks'));
        // said before anything was tried: not the words of a failed «Hoàn tác», and with a next step
        $refused = __('entries.tpl.err_undo_parts');
        expect($refused)->not->toBe(__('entries.pb.undo_refused'));
        $full = __('entries.tpl.err_full', ['n' => 1, 'max' => ValidPageJson::MAX_BLOCKS]);

        $component->call('applyPageTemplate', $key)->assertReturned(fn (mixed $r): bool => $r['ask']['why'] === ($over === 'blocks' ? $refused.' '.$full : $refused)
            && $r['ask']['both'] === ($over === 'blocks'));
        $component->call('applyPageTemplate', $key, 'replace', $version)->assertReturned(['error' => $refused]);
        $component->call('applyPageTemplate', $key, 'append', $version)->assertReturned($over === 'blocks' ? ['error' => $full] : ['at' => $had]);
    });
})->with(['blocks', 'shared blocks']);

it('names every reason a page cannot come back for its parts, too many shared blocks among them, in every language', function (): void {
    foreach (['vi' => ['quá nhiều khối', 'khối dùng chung', 'không lưu được'], 'en' => ['too many blocks', 'shared blocks', 'cannot be saved'], 'ja' => ['ブロックまたは', '共通ブロック', '保存できない'], 'zh' => ['区块或', '共享区块', '无法保存']] as $locale => $reasons) {
        expect(__('entries.tpl.err_undo_parts', [], $locale))->toContain(...$reasons);
    }
});

it('promises «Hoàn tác» in the question only when the page can come back, in every language', function (): void {
    foreach (['vi' => ['Hoàn tác', 'Thêm vào cuối trang'], 'en' => ['Undo', 'Add to the end'], 'ja' => ['元に戻す', '最後に追加'], 'zh' => ['撤销', '添加到页面末尾']] as $locale => [$undo, $append]) {
        foreach (['', '_some'] as $end) {
            expect(__('entries.tpl.ask_text'.$end, [], $locale))->toContain($undo)
                ->and(__('entries.tpl.ask_text_big'.$end, [], $locale))->not->toContain($undo)->not->toContain($append);
        }
    }
});

it('gives each block of a template a block id of its own, and a number to an anchor the page already has, its buttons with it', function (string $mode): void {
    app(Tenancy::class)->enter(1, function () use ($mode): void {
        // this template's form is reached by «dang-ky», and its opening block's button leads there
        $template = app(PageTemplateLibrary::class)->template('template:event');
        $form = array_search('dang-ky', array_map(fn (array $b): mixed => $b['props']['anchor_id'] ?? null, $template['blocks']), true);
        expect($form)->toBeInt()
            ->and($template['blocks'][0]['props']['cta_url'] ?? null)->toBe('#dang-ky');

        $member = tasMember();
        $own = [['id' => 'khoi-dang-ky', 'type' => 'cta', 'props' => ['heading' => 'Đăng ký', 'anchor_id' => 'dang-ky']]];
        $component = Livewire::actingAs($member)->test(Editor::class, ['ulid' => tasPage($member, $own)->ulid]);
        $component->call('applyPageTemplate', $template['key'], $mode, $component->get('layoutVersion'))->assertHasNoErrors();

        $blocks = $component->get('blocks');
        $new = array_slice($blocks, $mode === 'append' ? 1 : 0);
        $anchor = $mode === 'append' ? 'dang-ky-2' : 'dang-ky';
        expect($new)->toHaveCount(count($template['blocks']))
            ->and($new[$form]['props']['anchor_id'])->toBe($anchor)
            ->and(json_encode($new[0]['props']))->toContain($anchor.'"')
            ->and(array_unique(array_column($blocks, 'id')))->toHaveCount(count($blocks));
        if ($mode === 'append') {
            expect($blocks[0])->toBe($own[0])
                ->and(json_encode($new[0]['props']))->not->toContain('dang-ky"');
        }
    });
})->with(['append', 'replace']);

it('counts the block ids a template\'s blocks get when it measures the page', function (): void {
    // 90 blocks one kilobyte under the ceiling: their ids (over 30 bytes each) take the page over it
    $blocks = array_fill(0, 90, ['type' => 'cta', 'props' => ['heading' => 'Gọi ngay']]);
    $room = ValidPageJson::MAX_BYTES - 1000 - strlen((string) json_encode($blocks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $blocks[0]['props']['heading'] .= str_repeat('a', $room);
    $key = tasLibrary($this, $blocks);

    app(Tenancy::class)->enter(1, function () use ($key): void {
        $member = tasMember();
        $component = Livewire::actingAs($member)->test(Editor::class, ['ulid' => tasPage($member, tasOwnBlocks())->ulid]);
        $component->call('applyPageTemplate', $key, 'replace', $component->get('layoutVersion'))
            ->assertReturned(['error' => __('entries.tpl.err_big_replace', ['max' => intdiv(ValidPageJson::MAX_BYTES, 1024)])]);
        expect($component->get('blocks'))->toBe(tasOwnBlocks());
    });
});

it('applies a template with no more statements on a long page than on a short one, each text with a picture of its own', function (string $mode): void {
    StorefrontCards::pinMediaConfig();
    app(Tenancy::class)->enter(1, function () use ($mode): void {
        $member = tasMember();
        $template = tasWithPictures();
        $cost = function (int $texts) use ($member, $template, $mode): int {
            // led by another block, so the texts stay blocks of a layout
            $blocks = [['type' => 'cta', 'props' => ['heading' => 'Gọi ngay']]];
            for ($i = 0; $i < $texts; $i++) {
                $picture = StorefrontCards::media('anh-trong-bai-'.Str::lower(Str::random(10)));
                $blocks[] = ['type' => EntryProseBody::TYPE, 'props' => ['html' => '<p>Đoạn</p><img data-media-id="'.$picture->id.'" alt="">']];
            }
            $component = Livewire::actingAs($member)->test(Editor::class, ['ulid' => tasPage($member, $blocks)->ulid])->assertSet('prose', false);
            expect($component->get("blocks.{$texts}.props.html"))->toContain('src="');
            $version = $component->get('layoutVersion');

            return countQueries(fn () => $component->call('applyPageTemplate', $template['key'], $mode, $version)->assertHasNoErrors());
        };
        // the first one copies the pictures into the library; from then on they are only looked up
        $cost(2);
        $short = $cost(2);
        expect($cost(40))->toBeLessThanOrEqual($short);
    });
})->with(['append', 'replace']);

it('measures a replacement on the template alone: a full page may still take one in place of its blocks', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = tasMember();
        $template = tasWithPictures();
        $full = array_fill(0, ValidPageJson::MAX_BLOCKS - 1, ['type' => 'cta', 'props' => ['heading' => 'Gọi ngay']]);
        $page = tasPage($member, $full);

        $component = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid]);
        $component->call('applyPageTemplate', $template['key'], 'append', $component->get('layoutVersion'))
            ->assertHasErrors('blocks')
            ->assertReturned(['error' => __('entries.tpl.err_full', ['n' => count($template['blocks']), 'max' => ValidPageJson::MAX_BLOCKS])]);
        expect($component->get('blocks'))->toHaveCount(ValidPageJson::MAX_BLOCKS - 1)
            ->and(Media::query()->withTrashed()->count())->toBe(0);

        $component->call('applyPageTemplate', $template['key'], 'replace', $component->get('layoutVersion'))->assertHasNoErrors();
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
    // a replacement counts the template alone: its words never ask to delete some of the page's blocks
    $why = match ($over) {
        'blocks' => __('entries.tpl.err_full_replace', ['n' => count($blocks), 'max' => ValidPageJson::MAX_BLOCKS]),
        'shared' => __('entries.err_block_refs_too_many', ['max' => BlockReference::LIST_MAX]),
        'bytes' => __('entries.tpl.err_big_replace', ['max' => intdiv(ValidPageJson::MAX_BYTES, 1024)]),
    };

    app(Tenancy::class)->enter(1, function () use ($key, $why): void {
        $member = tasMember();
        $page = tasPage($member, tasOwnBlocks());

        $component = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid]);
        $version = $component->get('layoutVersion');
        $component->call('applyPageTemplate', $key, 'replace', $version)
            ->assertHasErrors('blocks')
            ->assertReturned(['error' => $why])
            ->assertNotDispatched('bs-toast');
        expect($component->get('blocks'))->toBe(tasOwnBlocks())
            ->and($component->get('layoutVersion'))->toBe($version);
    });
})->with(['blocks', 'shared', 'bytes']);

it('says a replacement is refused for the template alone, in words other than an addition\'s', function (): void {
    foreach (['vi', 'en', 'ja', 'zh'] as $locale) {
        foreach (['err_full', 'err_big'] as $key) {
            expect(__("entries.tpl.{$key}_replace", [], $locale))->not->toBe(__("entries.tpl.{$key}", [], $locale))
                ->not->toBe("entries.tpl.{$key}_replace");
        }
    }
});

it('quotes the template\'s name the same way in every message of a language', function (): void {
    foreach (['vi' => '“Spa”', 'en' => '“Spa”', 'ja' => '「Spa」', 'zh' => '“Spa”'] as $locale => $quoted) {
        foreach (['ask_title', 'inserted', 'replaced', 'err_trash'] as $key) {
            expect(__("entries.tpl.{$key}", ['name' => 'Spa', 'page' => 'X', 'n' => 2], $locale))->toContain($quoted);
        }
    }
});

it('refuses an addition that would make the page too large, counting the page\'s blocks too', function (): void {
    // the page's block and the template's are each about 143 KB: either fits alone, both do not
    $key = tasLibrary($this, [tasBigHero(13000)]);

    app(Tenancy::class)->enter(1, function () use ($key): void {
        $member = tasMember();
        $own = [['id' => 'khoi-dai-rieng'] + tasBigHero(13000)];
        $page = tasPage($member, $own);

        $component = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid]);
        $version = $component->get('layoutVersion');
        $component->call('applyPageTemplate', $key, 'append', $version)
            ->assertHasErrors('blocks')
            ->assertReturned(['error' => __('entries.tpl.err_big', ['max' => intdiv(ValidPageJson::MAX_BYTES, 1024)])])
            ->assertNotDispatched('bs-toast');
        expect($component->get('blocks'))->toBe($own)
            ->and($component->get('layoutVersion'))->toBe($version);

        // in place of the page's block it fits
        $component->call('applyPageTemplate', $key, 'replace', $version)->assertHasNoErrors()->assertReturned(['at' => 0]);
        expect($component->get('blocks'))->toHaveCount(1);
    });
});

it('refuses a template or a ready-made block with pictures that is too large before copying any picture', function (string $how): void {
    // three blocks of about 99 KB, each with a picture of the library: too large on any page
    $blocks = [tasBigHero(9000, true), tasBigHero(9000, true), tasBigHero(9000, true)];
    $key = tasLibrary($this, $blocks, $blocks);
    $max = intdiv(ValidPageJson::MAX_BYTES, 1024);

    app(Tenancy::class)->enter(1, function () use ($how, $key, $max): void {
        $member = tasMember();
        $page = tasPage($member, tasOwnBlocks());
        $stored = tasStored();

        $component = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid]);
        $version = $component->get('layoutVersion');
        $call = $how === 'preset'
            ? $component->call('insertBlockPreset', 'preset:big', 0)
            : $component->call('applyPageTemplate', $key, $how, $version);
        $call->assertHasErrors('blocks')
            ->assertReturned(['error' => match ($how) {
                'append' => __('entries.tpl.err_big', ['max' => $max]),
                'replace' => __('entries.tpl.err_big_replace', ['max' => $max]),
                'preset' => __('entries.pb.err_big', ['max' => $max]),
            }]);

        expect($component->get('blocks'))->toBe(tasOwnBlocks())
            ->and($component->get('layoutVersion'))->toBe($version)
            ->and(Media::query()->withTrashed()->count())->toBe(0)
            ->and(Storage::disk('r2')->allFiles())->toBe([])
            ->and(tasStored())->toBe($stored);
    });
})->with(['append', 'replace', 'preset']);

it('keeps a ready-made block to the page\'s limits: shared blocks and size', function (string $over): void {
    $preset = match ($over) {
        'shared' => array_map(fn (): array => ['type' => BlockReference::TYPE, 'props' => ['block' => (string) Str::ulid()]], range(0, BlockReference::LIST_MAX)),
        'bytes' => [tasBigHero(13000)],
    };
    tasLibrary($this, [['type' => 'cta', 'props' => ['heading' => 'Gọi ngay']]], $preset);

    app(Tenancy::class)->enter(1, function () use ($over): void {
        $member = tasMember();
        // a page with about 143 KB of its own for the size; any page for the shared blocks
        $own = $over === 'bytes' ? [['id' => 'khoi-dai-rieng'] + tasBigHero(13000)] : tasOwnBlocks();
        $page = tasPage($member, $own);

        $component = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid]);
        $version = $component->get('layoutVersion');
        $component->call('insertBlockPreset', 'preset:big', 0)
            ->assertHasErrors('blocks')
            ->assertReturned(['error' => $over === 'shared'
                ? __('entries.err_block_refs_too_many', ['max' => BlockReference::LIST_MAX])
                : __('entries.pb.err_big', ['max' => intdiv(ValidPageJson::MAX_BYTES, 1024)])])
            ->assertNotDispatched('bs-toast');
        expect($component->get('blocks'))->toBe($own)
            ->and($component->get('layoutVersion'))->toBe($version);
    });
})->with(['shared', 'bytes']);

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
            // a call that did not come back is said in the builder's words, under the box's title once
            ->assertSeeHtml('call_lost')
            // a turned-off answer says so and is described by the reason, which has that id
            ->assertSeeHtml('id="tpl-ask-why"')
            ->assertSeeHtml("x-bind:aria-disabled=\"((busy !== null) || (!! ask && !! ask.why)) ? 'true' : 'false'\"")
            ->assertSeeHtml("x-bind:aria-describedby=\"(!! ask && !! ask.why) ? 'tpl-ask-why' : null\"")
            ->assertSeeHtml("x-bind:aria-disabled=\"busy !== null || (ask && ask.both) ? 'true' : 'false'\"")
            ->assertSeeHtml("x-bind:aria-describedby=\"ask && ask.both ? 'tpl-ask-why' : null\"");
        // «Đang chèn mẫu…» is read out by the shared live region, its words written into the script
        // (a Blade directive is not compiled inside a component's attribute: Alpine would get it raw)
        $html = $component->html();
        expect($html)->not->toContain('@js(')
            ->toContain('role="status" aria-live="polite" x-text="busy !== null ? '.Js::from(__('entries.tpl.going'))->toHtml().' : \'\'"');
        $component->call('applyPageTemplate', tasWithPictures()['key'])
            ->assertHasNoErrors()
            ->assertSeeHtml('data-tpl-undo-hint')
            ->assertSee(__('entries.tpl.undo_hint'));
        expect($component->get('blocks'))->not->toBe([]);
    });
});
