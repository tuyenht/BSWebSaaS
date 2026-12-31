<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Builder\PageTemplateLibrary;
use App\Modules\Admin\Support\Builder\TemplateMedia;
use App\Modules\Admin\Support\EntryProseBody;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\Entry;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Theme\Components\BlockReference;
use App\Modules\Theme\Components\ListDisplay;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Fixtures\StorefrontCards;

/*
 * «Hoàn tác» / «Làm lại» of «Trình dựng» (board 27): the browser keeps the last 50 layouts; going back
 * or forward is one call, restoreLayout(json, baseVersion), which the server takes only when nothing
 * else changed the layout since (layoutVersion, counted by the server for every change of the blocks,
 * never set by the browser) and only what a save would take. A layout loaded whole (another person's
 * pending change, the form kept after a lost session) starts the history again (layoutEpoch).
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    Storage::fake('r2');
    config(['media.storage_enforce' => false]);
    StorefrontCards::pinMediaConfig();
});

/** A member of site 1 who may edit pages (and upload pictures); call inside site 1's tenancy. */
function ebuMember(array $permissions = ['entries.view', 'entries.create', 'entries.edit.any', 'media.view', 'media.upload']): User
{
    $user = User::factory()->create();
    grantRole($user, 'ebu-'.md5(implode(',', $permissions)), $permissions);

    return $user->fresh() ?? $user;
}

/** A draft page of site 1 with $blocks. */
function ebuPage(User $by, array $blocks): Entry
{
    $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $by->id, 'meta' => []]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => 'gioi-thieu', 'status' => 'draft', 'body' => ['blocks' => $blocks]]);

    return $entry->fresh() ?? $entry;
}

function ebuCta(string $heading): array
{
    return ['type' => 'cta', 'props' => ['heading' => $heading]];
}

/** The layout being edited as the browser sends it back (JSON.stringify: slashes and Vietnamese as they are). */
function ebuSnap(Testable $c): string
{
    return (string) json_encode($c->get('blocks'), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

it('counts every change of the blocks once, whatever made it, and nothing else', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ebuMember();
        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => ebuPage($member, [ebuCta('A'), ebuCta('B')])->ulid]);
        $v = $c->get('layoutVersion');

        $c->call('addBlock', 'hero', 1);
        expect($c->get('layoutVersion'))->toBe($v + 1);
        $c->call('moveDown', 0);
        expect($c->get('layoutVersion'))->toBe($v + 2);
        $c->set('blocks.0.props.heading', 'Mới');
        expect($c->get('layoutVersion'))->toBe($v + 3);
        $c->call('duplicateBlock', 0);
        expect($c->get('layoutVersion'))->toBe($v + 4);
        $c->call('removeBlock', 0);
        expect($c->get('layoutVersion'))->toBe($v + 5);

        // nothing moved: no step
        $c->call('moveUp', 0);
        $c->set('title', 'Tiêu đề khác');
        $c->call('toggleBlock', 0);
        expect($c->get('layoutVersion'))->toBe($v + 5);
    });
});

it('never lets the browser set the layout\'s version or its history start', function (string $prop): void {
    app(Tenancy::class)->enter(1, function () use ($prop): void {
        $member = ebuMember();
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => ebuPage($member, [ebuCta('A')])->ulid])
            ->set($prop, 99);
    });
})->with(['layoutVersion', 'layoutEpoch'])->throws(Exception::class);

it('goes back to a layout the browser kept, in one call, and counts it as a change', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ebuMember();
        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => ebuPage($member, [ebuCta('A'), ebuCta('B')])->ulid]);
        $before = $c->get('blocks');
        $kept = ebuSnap($c);
        $c->call('removeBlock', 1)->call('addBlock', 'hero', 0);
        $v = $c->get('layoutVersion');

        $c->call('restoreLayout', $kept, $v)
            ->assertHasNoErrors()
            ->assertReturned($v + 1);

        expect($c->get('blocks'))->toBe($before)
            ->and($c->get('layoutVersion'))->toBe($v + 1)
            ->and($c->get('openBlock'))->toBeNull();
    });
});

it('refuses a layout from before another change, keeping the page as it is', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ebuMember();
        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => ebuPage($member, [ebuCta('A')])->ulid]);
        $kept = ebuSnap($c);
        $old = $c->get('layoutVersion');
        $c->call('addBlock', 'hero', null);
        $now = $c->get('blocks');

        // refused with nothing written into the form: the builder says why from the version it gets back
        $c->call('restoreLayout', $kept, $old)
            ->assertReturned(null)
            ->assertHasNoErrors();

        expect($c->get('blocks'))->toBe($now)
            ->and($c->get('layoutVersion'))->toBe($old + 1);
    });
});

it('refuses a step sent along with a change of its own request (a field\'s change riding with it)', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ebuMember();
        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => ebuPage($member, [ebuCta('A')])->ulid]);
        $kept = ebuSnap($c);
        $v = $c->get('layoutVersion');
        $c->call('addBlock', 'hero', null);
        $after = $c->get('layoutVersion');

        // the version it names is the one now, but the same request changes a heading first
        $c->update(
            calls: [['method' => 'restoreLayout', 'params' => [$kept, $after], 'path' => '']],
            updates: ['blocks.0.props.heading' => 'Đổi trong cùng yêu cầu'],
        )->assertReturned(null)->assertHasNoErrors();

        expect($c->get('blocks'))->toHaveCount(2)
            ->and($c->get('blocks.0.props.heading'))->toBe('Đổi trong cùng yêu cầu')
            ->and($c->get('layoutVersion'))->toBe($after + 1)
            ->and($after)->toBe($v + 1);
    });
});

it('puts back a number past its limit within it, as the editor holds a number', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ebuMember();
        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => ebuPage($member, [ebuCta('A')])->ulid]);
        $v = $c->get('layoutVersion');

        $c->call('restoreLayout', json_encode([['type' => 'entry_grid', 'props' => ['limit' => ListDisplay::LIMIT_MAX + 1]]]), $v)
            ->assertReturned($v + 1)->assertHasNoErrors();
        expect($c->get('blocks.0.type'))->toBe('entry_grid')
            ->and($c->get('blocks.0.props.limit'))->toBe(ListDisplay::LIMIT_MAX);
    });
});

it('puts back a field still being typed in another block, so a deleted block always comes back; the save checks it', function (array $unfinished, bool $saveRefuses): void {
    $foreign = app(Tenancy::class)->enter(2, function (): array {
        $block = ContentBlock::query()->create(['key' => 'khac', 'name' => 'Khối site khác', 'region' => 'inline', 'status' => 'published']);
        $media = StorefrontCards::media('anh-site-khac');

        return ['block' => $block->ulid, 'key' => $media->storage_key, 'id' => (string) $media->id];
    });
    app(Tenancy::class)->enter(1, function () use ($unfinished, $saveRefuses, $foreign): void {
        /** @var array{type: string, props: array<string, mixed>} $unfinished */
        $unfinished = json_decode(str_replace(['@block', '@key', '@id'], [$foreign['block'], $foreign['key'], $foreign['id']], (string) json_encode($unfinished)), true);
        $member = ebuMember();
        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => ebuPage($member, [ebuCta('A')])->ulid]);
        // the step the browser kept: the unfinished block, and B before it was deleted
        $kept = (string) json_encode([$unfinished, ebuCta('B')]);
        $v = $c->get('layoutVersion');

        $c->call('restoreLayout', $kept, $v)->assertReturned($v + 1)->assertHasNoErrors();
        expect(array_column($c->get('blocks'), 'type'))->toBe([$unfinished['type'], 'cta'])
            ->and($c->get('blocks.1.props.heading'))->toBe('B')
            ->and($c->get('prose'))->toBeFalse();

        $html = (string) json_encode($c->get('blocks'));
        expect($html)->not->toContain($foreign['key'])
            ->and($html)->not->toContain('data-media-id');
        $c->assertDontSee('Khối site khác');
        if ($saveRefuses) {
            $c->call('save')->assertHasErrors();
        }
    });
})->with([
    'a link not finished (javascript:)' => [['type' => 'cta', 'props' => ['heading' => 'x', 'button_url' => 'javascript:alert(document.cookie)']], true],
    'a shared block gone meanwhile (or another site’s)' => [['type' => BlockReference::TYPE, 'props' => [BlockReference::PROP => '@block']], true],
    // left out, as on any load of the page (a save could not keep it either); its text comes back
    'a pasted outside picture' => [['type' => 'richtext_html', 'props' => ['html' => '<p>Ảnh</p><img src="https://files.test/@key" alt="x">']], false],
    'another site’s picture named by its id' => [['type' => 'richtext_html', 'props' => ['html' => '<p>Ảnh</p><img data-media-id="@id" alt="x">']], false],
]);

it('keeps plain-text blocks as blocks when a step puts them back, never as written text', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ebuMember();
        $plain = [
            ['type' => EntryProseBody::PLAIN_TYPE, 'props' => ['heading' => 'Một', 'paragraphs' => ['Đoạn 1']]],
            ['type' => EntryProseBody::PLAIN_TYPE, 'props' => ['heading' => 'Hai', 'paragraphs' => ['Đoạn 2']]],
        ];
        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => ebuPage($member, array_merge([ebuCta('A')], $plain))->ulid]);
        $c->call('removeBlock', 0)->assertSet('prose', false);
        $kept = ebuSnap($c);
        $c->call('addBlock', 'cta');

        $c->call('restoreLayout', $kept, $c->get('layoutVersion'))->assertHasNoErrors()
            ->assertSet('prose', false);
        expect(array_column($c->get('blocks'), 'type'))->toBe([EntryProseBody::PLAIN_TYPE, EntryProseBody::PLAIN_TYPE])
            ->and($c->get('blocks.1.props.heading'))->toBe('Hai');
    });
});

it('refuses what is not a layout, keeping the page as it is', function (array|string $layout): void {
    $foreign = app(Tenancy::class)->enter(2, function (): array {
        $block = ContentBlock::query()->create(['key' => 'khac', 'name' => 'Khối site khác', 'region' => 'inline', 'status' => 'published']);
        $media = StorefrontCards::media('anh-site-khac');

        return ['block' => $block->ulid, 'key' => $media->storage_key];
    });
    app(Tenancy::class)->enter(1, function () use ($layout, $foreign): void {
        $json = is_string($layout) ? $layout : str_replace(['@block', '@key'], [$foreign['block'], $foreign['key']], (string) json_encode($layout));
        $member = ebuMember();
        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => ebuPage($member, [ebuCta('A')])->ulid]);
        $v = $c->get('layoutVersion');
        $now = $c->get('blocks');

        $c->call('restoreLayout', $json, $v)
            ->assertReturned(null)
            ->assertHasNoErrors();

        expect($c->get('blocks'))->toBe($now)
            ->and($c->get('layoutVersion'))->toBe($v);
    });
})->with([
    'an unknown block' => [[['type' => 'khong_co_khoi_nay', 'props' => []]]],
    '101 blocks' => [array_fill(0, 101, ['type' => 'cta', 'props' => ['heading' => 'x']])],
    'not a list' => ['{"type":"cta"}'],
    'not JSON' => ['[{"type":'],
    'a block that is not an object' => ['["cta"]'],
    'more shared blocks than a page holds' => [array_fill(0, BlockReference::LIST_MAX + 1, ['type' => BlockReference::TYPE, 'props' => [BlockReference::PROP => '01JAAAAAAAAAAAAAAAAAAAAAAA']])],
    'props that are not an object' => ['[{"type":"cta","props":"x"}]'],
    'a block only a side slot may hold' => ['[{"type":"recent_posts","props":{}}]'],
    'past the body\'s ceiling' => [[['type' => 'cta', 'props' => ['heading' => str_repeat('x', 300_000)]]]],
]);

it('takes back a layout with slashes, Vietnamese and empty lists exactly as the browser kept it', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ebuMember();
        $layout = [
            ['type' => 'cta', 'props' => ['heading' => 'Liên hệ / Báo giá “nhanh”', 'button_label' => 'Gọi ngay', 'button_url' => '/lien-he']],
            ['type' => 'features', 'props' => ['heading' => 'Dịch vụ', 'items' => []]],
        ];
        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => ebuPage($member, $layout)->ulid]);
        $before = $c->get('blocks');
        $kept = ebuSnap($c);
        expect($kept)->toContain('/lien-he')->toContain('Báo giá');
        $c->call('removeBlock', 0);

        $c->call('restoreLayout', $kept, $c->get('layoutVersion'))->assertHasNoErrors();
        expect($c->get('blocks'))->toBe($before);
    });
});

it('turns the page back from written text into blocks, and back again', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ebuMember();
        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => ebuPage($member, [ebuCta('A')])->ulid]);
        $kept = ebuSnap($c);
        $c->call('removeBlock', 0)->assertSet('prose', true);

        $c->call('restoreLayout', $kept, $c->get('layoutVersion'))->assertHasNoErrors()
            ->assertSet('prose', false);
        expect(array_column($c->get('blocks'), 'type'))->toBe(['cta']);

        // and forward again: the empty layout is the empty written body
        $c->call('restoreLayout', '[]', $c->get('layoutVersion'))->assertHasNoErrors()
            ->assertSet('prose', true)
            ->assertSet('blocks', [])
            ->assertSet('bodyHtml', '');
    });
});

it('undoes a template: the blocks as before, its pictures kept in the library', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ebuMember();
        $library = app(PageTemplateLibrary::class);
        $template = null;
        foreach ($library->templates() as $card) {
            $t = $library->template($card['key']);
            if ($t !== null && TemplateMedia::slotsIn($t['blocks']) !== []) {
                $template = $t;
                break;
            }
        }
        expect($template)->not->toBeNull();
        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => ebuPage($member, [ebuCta('A')])->ulid]);
        $before = $c->get('blocks');
        $kept = ebuSnap($c);
        $v = $c->get('layoutVersion');

        $c->call('applyPageTemplate', $template['key'], 'append', $v)->assertHasNoErrors();
        expect($c->get('layoutVersion'))->toBe($v + 1);
        $copied = Media::query()->count();
        expect($copied)->toBeGreaterThan(0);

        $c->call('restoreLayout', $kept, $v + 1)->assertHasNoErrors();
        expect($c->get('blocks'))->toBe($before)
            ->and(Media::query()->count())->toBe($copied);
    });
});

it('lets no member without the right to edit go back to a layout', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ebuMember(['entries.view', 'entries.edit.any']);
        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => ebuPage($member, [ebuCta('A')])->ulid]);
        Role::findByName('ebu-'.md5('entries.view,entries.edit.any'))->syncPermissions(['entries.view']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $c->call('restoreLayout', '[]', $c->get('layoutVersion'))->assertForbidden();
    });
});

it('starts the history again when the form kept after a lost session is put back', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ebuMember();
        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => ebuPage($member, [ebuCta('A')])->ulid]);
        $epoch = $c->get('layoutEpoch');

        $c->call('restoreKept', ['blocks' => [ebuCta('Giữ lại')]]);
        expect($c->get('layoutEpoch'))->toBe($epoch + 1);
    });
});

it('puts back written text, its pictures and its look, as the browser sends it: one formatted-text block', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ebuMember();
        $photo = StorefrontCards::media('anh-xuong');
        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => ebuPage($member, [ebuCta('A')])->ulid]);
        $c->call('removeBlock', 0)->assertSet('prose', true);
        $url = app(EntryProseBody::class)->editorUrl($photo->storage_key);
        $c->set('bodyHtml', '<p>Xưởng / máy</p><img src="'.$url.'" alt="Xưởng">');
        $written = $c->get('bodyHtml');
        $look = $c->get('proseLook');
        $prose = (string) json_encode([['type' => EntryProseBody::TYPE, 'props' => $look + ['html' => $written]]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $c->call('restoreLayout', (string) json_encode([ebuCta('A')]), $c->get('layoutVersion'))->assertHasNoErrors()->assertSet('prose', false);
        $c->call('restoreLayout', $prose, $c->get('layoutVersion'))->assertHasNoErrors()
            ->assertSet('prose', true)
            ->assertSet('blocks', []);
        expect($c->get('bodyHtml'))->toBe($written)->toContain($url)
            ->and($c->get('proseLook'))->toBe($look);
    });
});

it('deletes in the builder without asking, «Hoàn tác» and «Làm lại» on its bar; the editor\'s form still asks', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ebuMember();
        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => ebuPage($member, [ebuCta('A'), ebuCta('B')])->ulid]);
        $html = $c->call('openBuilder')->html();
        $builder = substr($html, (int) strpos($html, 'data-pb-host'));

        expect($builder)->toContain('x-on:click="remove(sel, true)"')
            ->toContain('x-on:click="remove(1)"')
            ->toContain('data-pb-undo')->toContain('data-pb-redo')
            ->toContain('aria-label="'.e(__('entries.pb.undo')).'"')
            ->toContain('aria-label="'.e(__('entries.pb.redo')).'"')
            ->toContain('data-toast-undo')
            // a field's typing goes as a step of its own: on leaving it, and as any press in the builder starts
            ->toContain('x-on:input="typed($event)" x-on:change="fieldLeft()" x-on:pointerdown.capture="flush()"')
            ->and(__('entries.pb.undo'))->toBe('Hoàn tác (Ctrl+Z)')
            ->and(__('entries.pb.redo'))->toBe('Làm lại (Ctrl+Shift+Z)');
        expect(substr_count($builder, e(__('entries.ed.del_block_text', ['lang' => 'Tiếng Việt', 'unit' => 'trang']))))->toBe(0);

        // the builder says it itself, with «Hoàn tác»; the editor's form still says «Đã xóa khối»
        $c->call('removeBlock', 0, null, true)->assertNotDispatched('bs-toast');
        $c->call('removeBlock', 0)->assertDispatched('bs-toast');
    });
});

it('hears the builder\'s keys on the whole page while it is open, can hold the focus itself, and says a step went', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = ebuMember();
        $c = Livewire::actingAs($member)->test(Editor::class, ['ulid' => ebuPage($member, [ebuCta('A'), ebuCta('B')])->ulid]);
        $html = $c->call('openBuilder')->html();
        $builder = substr($html, (int) strpos($html, 'data-pb-host'));
        preg_match('/<div class="pb-ov"[^>]*>/', $builder, $layer);

        // a key pressed with the focus dropped on the page's body still reaches it; the layer itself can
        // take the focus when what held it went away
        expect($layer[0] ?? '')->toContain('x-on:keydown.document="key($event)"')
            ->toContain('tabindex="-1"')
            ->not->toContain('x-on:keydown="key($event)"')
            // «Đã hoàn tác» / «Đã làm lại» heard, not shown
            ->and($builder)->toMatch('/<p[^>]*class="sr-only"[^>]*role="status"[^>]*aria-live="polite"[^>]*x-text="said"/');

        // the words the builder uses: a step that went, a redo refused, a call that did not come back
        // x-data="bsBuilder(@js(...))": JSON.parse('<the JSON as a string literal>')
        preg_match("/x-data=\"bsBuilder\\(JSON\\.parse\\('(.*?)'\\)\\)\"/s", $html, $data);
        $say = json_decode((string) json_decode('"'.($data[1] ?? '').'"'), true)['say'] ?? [];
        foreach (['undone', 'redone', 'redo_stale', 'undo_stale', 'undo_refused', 'call_lost', 'call_error', 'err_403', 'err_404', 'err_419'] as $key) {
            expect($say[$key] ?? null)->toBeString()->not->toBe('')->not->toBe('entries.pb.'.$key);
        }
        expect($say['undone'])->toBe('Đã hoàn tác')
            ->and($say['redone'])->toBe('Đã làm lại')
            ->and($say['redo_stale'])->toContain('làm lại')->not->toContain('hoàn tác')
            ->and($say['call_lost'])->toStartWith('Mất kết nối');
    });
});
