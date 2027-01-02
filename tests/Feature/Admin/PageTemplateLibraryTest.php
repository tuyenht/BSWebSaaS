<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Builder\PageTemplateLibrary;
use App\Modules\Admin\Support\Builder\TemplateMedia;
use App\Modules\Admin\Support\EntryProseBody;
use App\Modules\Admin\Support\Locales;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Forms\Actions\EnsureContactForm;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Jobs\DropFreedObjects;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Support\MediaStorage;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Services\SiteCounters;
use App\Modules\Theme\Rendering\PageFrame;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * «Mẫu trang dựng sẵn» of «Trình dựng» (board 27, PR #1154 task 1): the platform's template library
 * in database/page-templates — every template and block preset is a valid page once its pictures are
 * this website's library pictures; on a page that has blocks, «Thêm vào cuối trang» puts a template at
 * the end (the question itself: EntryEditorBuilderTemplateAskTest); its
 * pictures are copied into the library once; `:brand` is the platform's brand; the search ignores
 * Vietnamese marks and puts the best name first.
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

/** A member of the current site with the page editor's rights, and media.upload when $upload (call inside the site's tenancy: roles are per site). */
function ptlMember(bool $upload = true): User
{
    $user = User::factory()->create();
    grantRole($user, $upload ? 'tpl-editor' : 'tpl-writer', ['entries.view', 'entries.create', 'entries.edit.any', ...($upload ? ['media.view', 'media.upload'] : [])]);

    return $user->fresh() ?? $user;
}

/** A draft page of the current site with $blocks. */
function ptlPage(User $by, array $blocks): Entry
{
    $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $by->id, 'meta' => []]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Trang mẫu', 'slug' => 'trang-mau', 'status' => 'draft', 'body' => ['blocks' => $blocks]]);

    return $entry->fresh() ?? $entry;
}

/** The key of the first template whose name is $label. */
function ptlKey(string $label): string
{
    $found = array_values(array_filter(app(PageTemplateLibrary::class)->templates(), fn (array $t): bool => $t['label'] === $label));
    expect($found)->not->toBe([], "no template named {$label}");

    return $found[0]['key'];
}

/** The first template that has pictures, with its blocks. */
function ptlWithPictures(): array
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

it('keeps the library files white-label: the brand only as :brand, every picture with its file', function (): void {
    $dir = base_path('database/page-templates');
    $raw = (string) file_get_contents($dir.'/templates.json').file_get_contents($dir.'/block-presets.json').file_get_contents($dir.'/sample-registry.json');
    $platform = PageTemplateLibrary::brand();

    expect($raw)->toContain(PageTemplateLibrary::BRAND)
        ->and($platform === '' || ! str_contains($raw, $platform))->toBeTrue('the platform brand is written out instead of :brand')
        ->and(file_exists($dir.'/pack.json'))->toBeFalse('the library is not a content pack');
    foreach (app(PageTemplateLibrary::class)->slots() as $slot => $file) {
        expect(is_file($file['path']))->toBeTrue("slot {$slot} has no file");
    }
});

it('reads every template and block preset of the library, each with blocks', function (): void {
    $library = app(PageTemplateLibrary::class);

    expect($library->templates())->toHaveCount(64)
        ->and($library->presets())->toHaveCount(42);
    foreach ($library->templates() as $card) {
        expect($card['key'])->toStartWith('template:')
            ->and($library->template($card['key'])['blocks'] ?? [])->not->toBe([]);
    }
    foreach ($library->presets() as $card) {
        expect($card['key'])->toStartWith('preset:')
            ->and($library->preset($card['key'])['blocks'] ?? [])->not->toBe([]);
    }
    expect($library->template('template:not-there'))->toBeNull();
});

it('names the items picked most often once each, in order, and a frame every part of which a page may have', function (): void {
    config()->set('storefront.page_frame', ['head' => PageFrame::HEADS, 'foot' => PageFrame::FOOTS]);
    $library = app(PageTemplateLibrary::class);
    foreach ([$library->templates(), $library->presets()] as $cards) {
        $hot = array_values(array_filter(array_column($cards, 'hot')));
        sort($hot);
        expect($hot)->toBe(range(1, count($hot)))->and(count($hot))->toBeGreaterThan(8);
    }

    $raw = json_decode((string) file_get_contents(base_path('database/page-templates/templates.json')), true)['items'];
    $framed = array_column(array_filter($raw, fn (array $item): bool => isset($item['frame'])), 'frame', 'key');
    $cards = array_column($library->templates(), 'frame', 'key');
    expect(count($framed))->toBeGreaterThan(5);
    foreach ($framed as $key => $frame) {
        // what the file says and nothing else: a part read as something other would be a value a page cannot have
        expect(PageFrame::stored($cards[$key]))->toBe($frame, $key)
            ->and(PageFrame::presetOf($cards[$key]))->not->toBe(PageFrame::CUSTOM, $key);
    }
    expect(array_filter(array_diff_key($cards, $framed)))->toBe([])
        ->and(array_filter(array_column($library->presets(), 'frame')))->toBe([]);
});

it('has the section every button of a template goes to on its own page', function (): void {
    $missing = [];
    foreach (json_decode((string) file_get_contents(database_path('page-templates/templates.json')), true)['items'] as $item) {
        foreach ($item['body'] as $blocks) {
            $anchors = array_filter(array_map(static fn (array $block): ?string => $block['props']['anchor_id'] ?? null, $blocks));
            array_walk_recursive($blocks, function (mixed $value) use ($item, $anchors, &$missing): void {
                if (is_string($value) && preg_match('/^#([\w-]+)$/', $value, $to) === 1 && ! in_array($to[1], $anchors, true)) {
                    $missing[] = $item['key'].' '.$value;
                }
            });
        }
    }

    expect($missing)->toBe([]);
});

it('draws every item with an icon the admin has', function (): void {
    $library = app(PageTemplateLibrary::class);
    $none = Blade::render('<x-bs-admin::icon name="no-such-icon" />');
    foreach ([...$library->templates(), ...$library->presets()] as $card) {
        expect(Blade::render('<x-bs-admin::icon :name="$name" />', ['name' => Str::beforeLast($card['icon'], '-line')]))->not->toBe($none, $card['key'].': '.$card['icon']);
    }
});

it('asks only for forms a new website has, so no form block is left empty', function (): void {
    $library = app(PageTemplateLibrary::class);
    $keys = [];
    foreach ([...$library->templates(), ...$library->presets()] as $card) {
        $blocks = ($library->template($card['key']) ?? $library->preset($card['key']))['blocks'] ?? [];
        array_walk_recursive($blocks, function (mixed $value, int|string $name) use (&$keys, $card): void {
            if ($name === 'form_key') {
                $keys[$value][] = $card['key'];
            }
        });
    }
    // what ProvisionSite gives every new website
    $has = app(Tenancy::class)->enter(1, fn (): string => app(EnsureContactForm::class)->handle(['a@example.com'])->key);

    expect($keys)->toHaveKey($has)
        ->and(array_diff_key($keys, [$has => true]))->toBe([]);
});

it('brings no map address of its own, so a new website shows the map of its own places', function (): void {
    $library = app(PageTemplateLibrary::class);
    $with = [];
    foreach ([...$library->templates(), ...$library->presets()] as $card) {
        $blocks = ($library->template($card['key']) ?? $library->preset($card['key']))['blocks'] ?? [];
        array_walk_recursive($blocks, function (mixed $value, int|string $name) use (&$with, $card): void {
            if ($name === 'map_embed') {
                $with[] = $card['key'];
            }
        });
    }

    expect($with)->toBe([])
        // the contact page's form takes the places of the website that uses it
        ->and(collect($library->template('template:av-lien-he')['blocks'] ?? [])->firstWhere('type', 'form')['props']['map_source'] ?? null)->toBe('branches');
});

it('passes ValidPageJson for every template and block preset once their pictures are library pictures', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ptlMember();
        $library = app(PageTemplateLibrary::class);
        $ids = app(TemplateMedia::class)->place(array_keys($library->slots()), $member->id, true);
        expect($ids)->toHaveCount(count($library->slots()));

        $failures = [];
        $cards = [...$library->templates(), ...$library->presets()];
        foreach ($cards as $card) {
            $item = str_starts_with($card['key'], 'template:') ? $library->template($card['key']) : $library->preset($card['key']);
            $blocks = TemplateMedia::resolve($item['blocks'] ?? [], $ids);
            expect(json_encode($blocks))->not->toContain('"media":"')->not->toContain(PageTemplateLibrary::BRAND);
            $validator = Validator::make(['blocks' => $blocks], ['blocks' => [app(ValidPageJson::class)]]);
            if ($validator->fails()) {
                $failures[] = $card['key'].': '.implode(' | ', $validator->errors()->all());
            }
        }

        expect($failures)->toBe([])
            ->and(count($cards))->toBe(106);
    });
});

it('puts the best name first in the search, without Vietnamese marks', function (): void {
    $library = app(PageTemplateLibrary::class);

    expect($library->search('nha hang')[0]['keys'][0])->toBe(ptlKey('Nhà hàng / quán cà phê'))
        ->and($library->search('Nhà hàng')[0]['keys'][0])->toBe(ptlKey('Nhà hàng / quán cà phê'))
        ->and($library->search('nha khoa')[0]['keys'][0])->toBe(ptlKey('Nha khoa'))
        ->and($library->search('khong co nganh nay xyz'))->toBe([])
        ->and(array_sum(array_map(fn (array $g): int => count($g['keys']), $library->search(''))))->toBe(64);
});

it('ranks by the whole search in the name, then words starting a word, then words inside, then the order', function (): void {
    $dir = sys_get_temp_dir().'/ptl-'.bin2hex(random_bytes(6));
    mkdir($dir);
    $item = fn (string $key, string $group, string $label, string $desc = ''): array => ['key' => $key, 'group' => $group, 'label' => $label, 'desc' => $desc, 'icon' => 'ri-file-line', 'body' => ['vi' => []]];
    file_put_contents($dir.'/templates.json', json_encode(['items' => [
        $item('e', 'G3', 'Nhàhàng'),
        $item('a', 'G1', 'Bảo hành nhà'),
        $item('b', 'G1', 'Hàng nhà'),
        $item('c', 'G2', 'Nhà hàng'),
        $item('d', 'G3', 'Khác', 'nhà hàng'),
        $item('f', 'G3', 'Nhàhàng mới'),
    ]], JSON_UNESCAPED_UNICODE));

    $found = (new PageTemplateLibrary($dir))->search('nha hang');
    array_map(unlink(...), glob($dir.'/*') ?: []);
    rmdir($dir);

    expect($found)->toBe([
        ['group' => 'G2', 'keys' => ['c']],
        ['group' => 'G1', 'keys' => ['b']],
        ['group' => 'G3', 'keys' => ['e', 'f', 'd']],
    ]);
});

it('names the platform brand in place of :brand, and the library itself names no company on a page (white-label)', function (): void {
    config(['admin.brand.name' => 'Thương Hiệu Thử']);
    $library = app(PageTemplateLibrary::class);
    $all = json_encode([
        array_map(fn (array $card): mixed => $library->template($card['key']), $library->templates()),
        array_map(fn (array $card): mixed => $library->preset($card['key']), $library->presets()),
    ], JSON_UNESCAPED_UNICODE);
    // a member's page speaks of «chúng tôi» or has a slot to fill in, never of the platform
    expect($all)->not->toContain(':brand')->not->toContain('Thương Hiệu Thử');

    $dir = sys_get_temp_dir().'/ptl-'.bin2hex(random_bytes(6));
    mkdir($dir);
    file_put_contents($dir.'/templates.json', json_encode(['items' => [['key' => 'template:t', 'group' => 'G', 'label' => 'T', 'icon' => 'ri-file-line',
        'body' => ['vi' => [['type' => 'cta', 'props' => ['heading' => 'Hợp tác cùng :brand', 'items' => [['text' => ':brand']]]]]]]]], JSON_UNESCAPED_UNICODE));
    $blocks = (new PageTemplateLibrary($dir))->template('template:t')['blocks'] ?? [];
    array_map(unlink(...), glob($dir.'/*') ?: []);
    rmdir($dir);

    expect($blocks[0]['props'] ?? null)->toBe(['heading' => 'Hợp tác cùng Thương Hiệu Thử', 'items' => [['text' => 'Thương Hiệu Thử']]]);
});

it('inserts a template at the end of the page with «Thêm vào cuối trang», its pictures from the library', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ptlMember();
        $template = ptlWithPictures();
        $page = ptlPage($member, [['type' => 'hero', 'props' => ['heading' => 'Đầu trang']]]);
        $n = count($template['blocks']);

        $component = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid]);
        $component->call('applyPageTemplate', $template['key'], 'append', $component->get('layoutVersion'))
            ->assertHasNoErrors()
            ->assertDispatched('bs-toast');

        $blocks = $component->get('blocks');
        expect($blocks)->toHaveCount(1 + $n)
            ->and($blocks[0]['type'])->toBe('hero')
            ->and($blocks[0]['props']['heading'] ?? null)->toBe('Đầu trang')
            ->and(array_column(array_slice($blocks, 1), 'type'))->toBe(array_column($template['blocks'], 'type'))
            ->and(json_encode($blocks))->not->toContain('"media":"');

        $slots = TemplateMedia::slotsIn($template['blocks']);
        $copied = Media::query()->count();
        expect($copied)->toBeGreaterThan(0)->toBeLessThanOrEqual(count($slots));

        // a second time: the same pictures again, none copied twice
        $component->call('applyPageTemplate', $template['key'], 'append', $component->get('layoutVersion'))->assertHasNoErrors();
        expect($component->get('blocks'))->toHaveCount(1 + 2 * $n)
            ->and(Media::query()->count())->toBe($copied);
    });
});

it('says what to replace and the legal note when a template is applied', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ptlMember();
        $library = app(PageTemplateLibrary::class);
        $noted = array_values(array_filter($library->templates(), fn (array $t): bool => $t['note'] !== null))[0];
        $page = ptlPage($member, []);

        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->call('applyPageTemplate', $noted['key'])
            ->assertHasNoErrors()
            ->assertDispatched('bs-toast', fn (string $name, array $params): bool => str_contains($params['text'], __('entries.tpl.applied', ['name' => $noted['label']]))
                && str_contains($params['text'], (string) $noted['note']));
    });
});

it('inserts the Vietnamese template in another language too, saying it is to be translated', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ptlMember();
        SiteLocale::query()->create(['locale' => 'en', 'enabled' => true, 'is_public' => false, 'is_default' => false]);
        $page = ptlPage($member, [['type' => 'hero', 'props' => ['heading' => 'Đầu trang']]]);
        $page->translations()->create(['locale' => 'en', 'title' => 'Sample page', 'slug' => 'sample-page', 'status' => 'draft', 'body' => ['blocks' => [['type' => 'hero', 'props' => ['heading' => 'Top']]]]]);
        $template = ptlWithPictures();

        $component = Livewire::withQueryParams(['locale' => 'en'])->actingAs($member)->test(Editor::class, ['ulid' => $page->ulid]);
        $component->call('applyPageTemplate', $template['key'], 'append', $component->get('layoutVersion'))
            ->assertHasNoErrors()
            ->assertDispatched('bs-toast', fn (string $name, array $params): bool => str_contains($params['text'], __('entries.tpl.translate', ['lang' => Locales::label('en')])));

        expect($component->get('locale'))->toBe('en')
            ->and($component->get('blocks'))->toHaveCount(1 + count($template['blocks']))
            ->and($component->get('blocks')[0]['props']['heading'] ?? null)->toBe('Top');
    });
});

it('keeps a written body as the first block and gives copied photos their alt text', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ptlMember();
        $page = ptlPage($member, [['type' => EntryProseBody::TYPE, 'props' => ['html' => '<p>Lời giới thiệu riêng</p>']]]);
        $template = ptlWithPictures();

        $component = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid]);
        $component
            ->assertSet('prose', true)
            ->call('applyPageTemplate', $template['key'], 'append', $component->get('layoutVersion'))
            ->assertHasNoErrors()
            ->assertSet('prose', false);

        $blocks = $component->get('blocks');
        expect($blocks)->toHaveCount(1 + count($template['blocks']))
            ->and($blocks[0]['type'])->toBe(EntryProseBody::TYPE)
            ->and((string) ($blocks[0]['props']['html'] ?? ''))->toContain('Lời giới thiệu riêng');

        $library = app(PageTemplateLibrary::class);
        $withAlt = array_filter($library->slots(), fn (array $slot): bool => $slot['alt'] !== '');
        $ids = app(TemplateMedia::class)->place(array_keys($withAlt), $member->id, true);
        foreach ($ids as $slot => $id) {
            expect(Media::query()->findOrFail($id)->alt['vi'] ?? null)->toBe($withAlt[$slot]['alt']);
        }
        expect($ids)->not->toBe([]);
    });
});

it('refuses a member who may not upload pictures when the template needs new ones, and changes nothing', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $writer = ptlMember(upload: false);
        $template = ptlWithPictures();
        $page = ptlPage($writer, [['type' => 'hero', 'props' => ['heading' => 'Đầu trang']]]);

        $component = Livewire::actingAs($writer)->test(Editor::class, ['ulid' => $page->ulid]);
        $component->call('applyPageTemplate', $template['key'], 'append', $component->get('layoutVersion'))
            ->assertHasErrors('blocks');
        expect($component->get('blocks'))->toHaveCount(1)
            ->and($component->get('blocks')[0]['props']['heading'] ?? null)->toBe('Đầu trang');

        expect(Media::query()->count())->toBe(0);
    });
});

it('lets that member apply it once the pictures are in the library', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $editor = ptlMember();
        $writer = ptlMember(upload: false);
        $template = ptlWithPictures();
        app(TemplateMedia::class)->place(TemplateMedia::slotsIn($template['blocks']), $editor->id, true);
        $copied = Media::query()->count();
        $page = ptlPage($writer, []);

        Livewire::actingAs($writer)->test(Editor::class, ['ulid' => $page->ulid])
            ->call('applyPageTemplate', $template['key'])
            ->assertHasNoErrors();

        expect(Media::query()->count())->toBe($copied);
    });
});

it('refuses a template whose picture is in the library Trash', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ptlMember();
        $template = ptlWithPictures();
        $ids = app(TemplateMedia::class)->place(TemplateMedia::slotsIn($template['blocks']), $member->id, true);
        Media::query()->whereKey(array_values($ids)[0])->firstOrFail()->delete();
        $page = ptlPage($member, []);

        $component = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->call('applyPageTemplate', $template['key'])
            ->assertHasErrors('blocks');
        expect($component->get('blocks'))->toBe([]);
    });
});

it('counts a template\'s pictures against the website\'s storage: a website that is full gets nothing copied, saying why', function (): void {
    config(['media.storage_enforce' => true]);
    $template = ptlWithPictures();

    app(Tenancy::class)->enter(1, function () use ($template): void {
        SiteFeature::query()->create(['feature_key' => MediaStorage::FEATURE, 'value' => 0]);
        $member = ptlMember();
        $page = ptlPage($member, []);

        $component = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->call('applyPageTemplate', $template['key'])
            ->assertHasErrors('blocks');
        expect($component->get('blocks'))->toBe([])
            ->and($component->errors()->first('blocks'))->toBe(__('media.err_storage_full'))
            ->and(Media::query()->withTrashed()->count())->toBe(0);
    });
});

it('copies all of a template\'s pictures or none: one that does not fit takes back those copied before it', function (): void {
    config(['media.storage_enforce' => true]);
    Queue::fake([DropFreedObjects::class]);
    $library = app(PageTemplateLibrary::class);
    $files = $library->slots();
    $template = null;
    foreach ($library->templates() as $card) {
        $candidate = $library->template($card['key']);
        $slots = $candidate === null ? [] : TemplateMedia::slotsIn($candidate['blocks']);
        if (count(array_unique(array_map(fn (string $slot): string => (string) hash_file('sha256', $files[$slot]['path']), $slots))) >= 2) {
            $template = $candidate;
            break;
        }
    }
    expect($template)->not->toBeNull('no template with two different pictures');
    $first = (int) filesize($files[TemplateMedia::slotsIn($template['blocks'])[0]]['path']);

    app(Tenancy::class)->enter(1, function () use ($template, $first): void {
        // room for the first picture only
        SiteFeature::query()->create(['feature_key' => MediaStorage::FEATURE, 'value' => 1]);
        app(SiteCounters::class)->add(MediaStorage::BYTES, 1048576 - $first);
        // the first picture fits, the next does not: the refusal comes part way
        expect(app(MediaStorage::class)->fits($first))->toBeTrue()
            ->and(app(MediaStorage::class)->fits($first + 1))->toBeFalse();
        $member = ptlMember();
        $page = ptlPage($member, []);

        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->call('applyPageTemplate', $template['key'])
            ->assertHasErrors('blocks')
            ->assertSet('blocks', []);
        // the copies made before the refusal wait for the delayed look every freed object gets
        $jobs = Queue::pushed(DropFreedObjects::class);
        $queued = $jobs->flatMap(fn (DropFreedObjects $job): array => $job->keys)->sort()->values()->all();
        expect(Media::query()->withTrashed()->count())->toBe(0)
            ->and(Storage::disk('r2')->allFiles())->toBe($queued)
            ->and($jobs->every(fn (DropFreedObjects $job): bool => $job->siteId === 1 && $job->disk === 'r2'))->toBeTrue()
            ->and(app(SiteCounters::class)->read([MediaStorage::BYTES])['values'][MediaStorage::BYTES])->toBe(1048576 - $first);
    });

    // that look deletes them, since nothing names them
    $this->travel(DropFreedObjects::DELAYS[0] + 1)->minutes();
    Queue::pushed(DropFreedObjects::class)->each(fn (DropFreedObjects $job) => app()->call([$job, 'handle']));
    expect(Storage::disk('r2')->allFiles())->toBe([]);
});

it('refuses a key that is not a template', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ptlMember();
        $page = ptlPage($member, [['type' => 'hero', 'props' => ['heading' => 'Đầu trang']]]);

        $component = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->call('applyPageTemplate', 'template:khong-co')
            ->assertHasErrors('blocks')
            ->call('applyPageTemplate', ['template:x'])
            ->assertHasErrors('blocks');
        expect($component->get('blocks'))->toHaveCount(1)
            ->and($component->get('blocks')[0]['props']['heading'] ?? null)->toBe('Đầu trang');
    });
});

it('refuses a member who may only view the page', function (): void {
    $viewer = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($viewer): void {
        $member = ptlMember();
        grantRole($viewer, 'viewer', ['entries.view']);
        $page = ptlPage($member, []);

        Livewire::actingAs($viewer->fresh())->test(Editor::class, ['ulid' => $page->ulid])->assertForbidden();
    });
});

it('refuses applying a template to a page the member may no longer edit, copying nothing', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = User::factory()->create();
        grantRole($member, 'tpl-own', ['entries.view', 'entries.create', 'entries.edit.own', 'media.view', 'media.upload']);
        $member = $member->fresh() ?? $member;
        $page = ptlPage($member, []);
        $component = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid]);

        // the page handed to another author while the editor is still open: the endpoint asks again
        Entry::query()->whereKey($page->id)->update(['author_id' => ptlMember()->id]);
        $before = Media::query()->withTrashed()->count();

        // a refused request keeps no component state, so what it would have inserted cannot be read
        // back; the copies are what would outlive it
        $component->call('applyPageTemplate', ptlWithPictures()['key'])->assertForbidden();
        expect(Media::query()->withTrashed()->count())->toBe($before);
    });
});

it('copies a template\'s pictures into each website\'s own library, never taking another website\'s', function (): void {
    $slots = TemplateMedia::slotsIn(ptlWithPictures()['blocks']);
    // website B copied them first, then put one in its Trash
    $theirs = app(Tenancy::class)->enter(2, function () use ($slots): array {
        $ids = array_values(app(TemplateMedia::class)->place($slots, ptlMember()->id, true));
        Media::query()->whereKey($ids[0])->firstOrFail()->delete();

        return $ids;
    });
    app(TeamContext::class)->forget();

    app(Tenancy::class)->enter(1, function () use ($slots, $theirs): void {
        $ours = array_values(app(TemplateMedia::class)->place($slots, ptlMember()->id, true));

        expect($ours)->toHaveCount(count($theirs))
            ->and(array_intersect($ours, $theirs))->toBe([])
            ->and(Media::query()->whereKey($ours)->pluck('site_id')->unique()->values()->all())->toBe([1]);
    });
});

it('draws the card in the builder rail and the dialog with every template while the builder is open', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ptlMember();
        $page = ptlPage($member, [['type' => 'hero', 'props' => ['heading' => 'Đầu trang']]]);

        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->assertSeeHtml('data-tpl-open')
            ->assertSeeHtml('data-tpl-empty')
            ->assertSee(__('entries.pb.empty_tpl'))
            ->assertSee(__('entries.pb.tpl_card'))
            ->assertDontSeeHtml('data-tpl-picker')
            ->call('openBuilder')
            ->assertSeeHtml('data-tpl-picker')
            ->assertSeeHtml('data-bs-lazy="bsTplPick"')
            ->assertSeeHtml('data-tpl="'.ptlKey('Nha khoa').'"')
            ->assertSee(__('entries.tpl.sub_append'))
            // the cards are moved into the order shown by the browser: Livewire leaves the list alone
            ->assertSeeHtml('wire:ignore x-effect="place($el, v.sections)"');
    });
});
