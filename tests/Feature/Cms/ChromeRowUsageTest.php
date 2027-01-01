<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\Blocks\Library;
use App\Modules\Admin\Support\MediaUsageLocator;
use App\Modules\Cms\Actions\ContentBlocks\DeleteContentBlock;
use App\Modules\Cms\Models\BlockUsage;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Queries\ContentBlockUsages;
use App\Modules\Cms\Routing\FormPagePaths;
use App\Modules\Cms\Support\ChromeRowUsage;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSettingPlacement;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Models\Mediable;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * A shared block, a form or a picture the rows of the header or footer show counts as used, from the save
 * that places it to the one that takes it out, and only within its own website.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
});

/**
 * One published block, one form and one picture of a website.
 *
 * @return array{block: ContentBlock, form: Form, media: Media}
 */
function chromeThings(int $site, string $key = 'khoi'): array
{
    return app(Tenancy::class)->enter($site, fn (): array => [
        'block' => ContentBlock::query()->create(['key' => $key, 'name' => $key, 'status' => 'published'])->refresh(),
        'form' => Form::query()->create(['key' => $key, 'name' => ['vi' => $key], 'status' => 'active'])->refresh(),
        'media' => Media::query()->create([
            'collection' => 'library', 'slug' => $key, 'hash' => hash('sha256', $site.$key), 'storage_key' => ($site === 1 ? 'aaaaaa' : 'bbbbbb')."/{$key}.png", 'disk' => 'r2',
            'original_filename' => "{$key}.png", 'mime' => 'image/png', 'size' => 10, 'width' => 800, 'height' => 600,
        ])->refresh(),
    ]);
}

/**
 * A footer of one row that shows them.
 *
 * @param  array{block: ContentBlock, form: Form, media: Media}  $things
 * @return array<string, mixed>
 */
function chromeFooterOf(array $things): array
{
    return ['rows_version' => 1, 'rows' => [['id' => 'r1', 'cells' => [
        [['id' => 'a', 't' => 'block', 'pick' => $things['block']->ulid], ['id' => 'b', 't' => 'block', 'pick' => $things['block']->ulid]],
        [['id' => 'c', 't' => 'form', 'pick' => $things['form']->ulid], ['id' => 'd', 't' => 'img', 'text' => ['vi' => 'Ảnh'], 'pics' => [$things['media']->ulid]]],
    ]]]];
}

/** @param  array<string, mixed>  $value */
function saveChrome(int $site, string $key, array $value, bool $mark = true): SiteSetting
{
    return app(Tenancy::class)->enter($site, function () use ($key, $value, $mark): SiteSetting {
        $row = SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => $key], ['value' => $value]);
        if ($mark) {
            app(ChromeRowUsage::class)->sync($row);
        }

        return $row;
    });
}

/** @return array{blocks: int, forms: int, files: int} the marks of a website's header and footer */
function chromeMarks(int $site): array
{
    return app(Tenancy::class)->enter($site, fn (): array => [
        'blocks' => BlockUsage::query()->count(),
        'forms' => FormSettingPlacement::query()->count(),
        'files' => Mediable::query()->where('mediable_type', 'site_setting')->count(),
    ]);
}

it('marks what the footer shows as used, and lets go of it when the footer does', function (): void {
    $things = chromeThings(1);
    $footer = saveChrome(1, 'footer', chromeFooterOf($things));
    saveChrome(1, 'header', ['rows_version' => 1, 'rows' => [['id' => 'r1', 'cells' => [[['id' => 'a', 't' => 'img', 'pics' => [$things['media']->ulid]]], [], []]]]]);

    // the block named twice in one footer is one place
    expect(chromeMarks(1))->toBe(['blocks' => 1, 'forms' => 1, 'files' => 2]);
    app(Tenancy::class)->enter(1, function () use ($things, $footer): void {
        $usage = BlockUsage::query()->sole();
        expect($usage->slot)->toBe('footer')->and($usage->locale)->toBeNull()->and($usage->site_setting_id)->toBe($footer->id)
            ->and(app(ContentBlockUsages::class)->countsFor([$things['block']->id]))->toBe([$things['block']->id => 1])
            ->and(app(ContentBlockUsages::class)->placesOf($things['block']))->toBe([
                ['kind' => 'site', 'ulid' => null, 'name' => null, 'menu' => null, 'slot' => 'footer', 'locales' => []],
            ])
            ->and(app(FormPagePaths::class)->of([$things['form']->id], 'vi'))->toBe([$things['form']->id => '/'])
            ->and(app(MediaUsageLocator::class)->countsFor([$things['media']])[$things['media']->id])->toBeGreaterThan(0);
        $unused = Media::query();
        app(MediaUsageLocator::class)->constrain($unused, false);
        expect($unused->count())->toBe(0);
    });

    // saved again as it is: the same marks
    saveChrome(1, 'footer', chromeFooterOf($things));
    expect(chromeMarks(1))->toBe(['blocks' => 1, 'forms' => 1, 'files' => 2]);

    // the footer without them; the header keeps its picture
    saveChrome(1, 'footer', ['rows_version' => 1, 'rows' => []]);
    expect(chromeMarks(1))->toBe(['blocks' => 0, 'forms' => 0, 'files' => 1]);
    app(Tenancy::class)->enter(1, fn () => expect(app(FormPagePaths::class)->of([$things['form']->id], 'vi'))->toBe([]));
});

it('lets go of the marks of a header or footer whose row is deleted, and of no other\'s', function (): void {
    $things = chromeThings(1);
    $footer = saveChrome(1, 'footer', chromeFooterOf($things));
    $header = saveChrome(1, 'header', ['rows_version' => 1, 'rows' => [['id' => 'r1', 'cells' => [[['id' => 'a', 't' => 'img', 'pics' => [$things['media']->ulid]]], [], []]]]]);
    $other = saveChrome(1, 'khac', [], mark: false);
    expect(chromeMarks(1))->toBe(['blocks' => 1, 'forms' => 1, 'files' => 2]);

    app(Tenancy::class)->enter(1, fn () => $other->delete());
    expect(chromeMarks(1))->toBe(['blocks' => 1, 'forms' => 1, 'files' => 2]);

    app(Tenancy::class)->enter(1, fn () => $header->delete());
    expect(chromeMarks(1))->toBe(['blocks' => 1, 'forms' => 1, 'files' => 1])
        ->and(app(Tenancy::class)->enter(1, fn (): int => Mediable::query()->where('mediable_id', $footer->id)->count()))->toBe(1);

    app(Tenancy::class)->enter(1, fn () => $footer->delete());
    expect(chromeMarks(1))->toBe(['blocks' => 0, 'forms' => 0, 'files' => 0]);
    app(Tenancy::class)->enter(1, function (): void {
        $unused = Media::query();
        app(MediaUsageLocator::class)->constrain($unused, false);
        expect($unused->count())->toBe(1);
    });
});

it('marks nothing of another website, and shows a website no mark of another\'s', function (): void {
    $theirs = chromeThings(2, 'cua-b');
    saveChrome(1, 'footer', chromeFooterOf($theirs));
    expect(chromeMarks(1))->toBe(['blocks' => 0, 'forms' => 0, 'files' => 0]);

    $row = saveChrome(2, 'footer', chromeFooterOf($theirs));
    expect(chromeMarks(2))->toBe(['blocks' => 1, 'forms' => 1, 'files' => 1])
        ->and(chromeMarks(1))->toBe(['blocks' => 0, 'forms' => 0, 'files' => 0])
        // the policy alone: no website, no row; another website, none either
        ->and(DB::table('form_setting_placements')->count())->toBe(0)
        ->and(app(Tenancy::class)->enter(1, fn (): int => DB::table('form_setting_placements')->count()))->toBe(0)
        ->and(fn () => app(Tenancy::class)->enter(1, fn () => app(ChromeRowUsage::class)->sync($row)))->toThrow(LogicException::class);
});

it('refuses a setting that holds no rows of a header or footer', function (): void {
    saveChrome(1, 'layout_blocks', []);
})->throws(LogicException::class);

it('leaves out a form being deleted', function (): void {
    $things = chromeThings(1);
    DB::connection('pgsql_admin')->table('forms')->where('id', $things['form']->id)->update(['status' => Form::DELETING]);
    saveChrome(1, 'footer', chromeFooterOf($things));

    expect(chromeMarks(1)['forms'])->toBe(0);
});

it('names no page for a switched-off form of the footer', function (): void {
    $things = chromeThings(1);
    saveChrome(1, 'footer', chromeFooterOf($things));
    app(Tenancy::class)->enter(1, function () use ($things): void {
        $things['form']->update(['status' => 'disabled']);
        expect(app(FormPagePaths::class)->of([$things['form']->id], 'vi'))->toBe([]);
    });
});

it('names the footer among a block\'s places, says how many a deleted block leaves, and its marks go with it, as a form\'s do', function (): void {
    $things = chromeThings(1);
    saveChrome(1, 'footer', chromeFooterOf($things));
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    DB::connection('pgsql_admin')->table('site_modules')->insert(['site_id' => 1, 'module_key' => 'blocks', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, function () use ($things, $owner): void {
        Livewire::actingAs($owner)->test(Library::class)->call('showUsage', $things['block']->ulid)
            ->assertSet('usage.total', 1)
            ->assertSet('usage.places', [['label' => __('blocks.place_site', ['slot' => __('blocks.region.footer')]), 'href' => null]]);
        expect(app(DeleteContentBlock::class)->handle($owner, $things['block']))->toBe(1);
        $things['form']->delete();
    });
    expect(chromeMarks(1))->toBe(['blocks' => 0, 'forms' => 0, 'files' => 1]);
});

it('makes the marks again from the stored rows, drops the stale ones, and changes nothing the second time', function (): void {
    $things = chromeThings(1);
    $other = chromeThings(1, 'cu');
    $row = saveChrome(1, 'footer', chromeFooterOf($other));
    saveChrome(1, 'footer', chromeFooterOf($things), mark: false);
    // a mark of a setting that holds no rows
    app(Tenancy::class)->enter(1, function () use ($things): void {
        $setting = SiteSetting::query()->create(['group_name' => 'general', 'key' => 'x', 'value' => []]);
        FormSettingPlacement::query()->create(['form_id' => $things['form']->id, 'site_setting_id' => $setting->id]);
        BlockUsage::query()->create(['content_block_id' => $things['block']->id, 'site_setting_id' => $setting->id, 'slot' => 'footer']);
    });

    foreach ([1, 2] as $run) {
        expect(Artisan::call('blocks:reconcile-usage'))->toBe(0);
        app(Tenancy::class)->enter(1, function () use ($things, $row): void {
            expect(BlockUsage::query()->get()->map(fn (BlockUsage $u): array => [$u->content_block_id, $u->site_setting_id, $u->slot])->all())
                ->toBe([[$things['block']->id, $row->id, 'footer']])
                ->and(FormSettingPlacement::query()->get()->map(fn (FormSettingPlacement $p): array => [$p->form_id, $p->site_setting_id])->all())
                ->toBe([[$things['form']->id, $row->id]])
                ->and(Mediable::query()->where('mediable_type', 'site_setting')->pluck('media_id')->all())->toBe([$things['media']->id]);
        });
    }
});

it('keeps and makes again the picture marks of the header and footer in the media reconcile', function (): void {
    $things = chromeThings(1);
    saveChrome(1, 'footer', chromeFooterOf($things));
    expect(Artisan::call('media:reconcile-content-usage'))->toBe(0)
        ->and(chromeMarks(1))->toBe(['blocks' => 1, 'forms' => 1, 'files' => 1]);

    app(Tenancy::class)->enter(1, fn () => Mediable::query()->delete());
    expect(Artisan::call('media:reconcile-content-usage'))->toBe(0)
        ->and(chromeMarks(1)['files'])->toBe(1);
});

it('keeps the form marks in the nightly check of the pages', function (): void {
    saveChrome(1, 'footer', chromeFooterOf(chromeThings(1)));
    expect(Artisan::call('forms:placements'))->toBe(0)->and(chromeMarks(1)['forms'])->toBe(1);
});

it('refuses a block place that is not whole', function (Closure $row, string $constraint): void {
    $things = chromeThings(1);
    $setting = saveChrome(1, 'footer', [], mark: false);
    $category = DB::connection('pgsql_admin')->table('taxonomies')->insertGetId(['ulid' => str_repeat('0', 26), 'site_id' => 1, 'vocabulary' => 'post_cat', 'position' => 0, 'created_at' => now(), 'updated_at' => now()]);

    expect(fn () => app(Tenancy::class)->enter(1, fn () => BlockUsage::query()->create(['content_block_id' => $things['block']->id, ...$row($setting->id, $category)])))
        ->toThrow(QueryException::class, $constraint);
})->with([
    'a footer with a language' => [fn (int $setting): array => ['site_setting_id' => $setting, 'slot' => 'footer', 'locale' => 'vi'], 'block_usages_locale_check'],
    'a category as the footer' => [fn (int $setting, int $category): array => ['taxonomy_id' => $category, 'slot' => 'footer'], 'block_usages_chrome_owner_check'],
    'the website\'s slot without a language' => [fn (int $setting): array => ['site_setting_id' => $setting, 'slot' => 'after_post'], 'block_usages_locale_check'],
    'a slot nobody knows' => [fn (int $setting): array => ['site_setting_id' => $setting, 'slot' => 'middle', 'locale' => 'vi'], 'block_usages_slot_check'],
    'a page without a language' => [fn (): array => ['entry_id' => DB::connection('pgsql_admin')->table('entries')->insertGetId(['ulid' => str_repeat('0', 26), 'site_id' => 1, 'type' => 'page', 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()])], 'block_usages_locale_check'],
]);

it('refuses a form mark that pairs a website with another\'s form, or comes twice', function (): void {
    $theirs = chromeThings(2);
    $ours = chromeThings(1);
    $setting = saveChrome(1, 'footer', [], mark: false);
    $mark = fn (int $form): Closure => fn () => app(Tenancy::class)->enter(1, fn () => FormSettingPlacement::query()->create(['form_id' => $form, 'site_setting_id' => $setting->id]));

    expect($mark($theirs['form']->id))->toThrow(QueryException::class, 'form_setting_placements_form_fk');
    $mark($ours['form']->id)();
    expect($mark($ours['form']->id))->toThrow(QueryException::class, 'form_setting_placements_place_unique')
        ->and(fn () => app(Tenancy::class)->enter(1, fn () => DB::table('form_setting_placements')->insert(['site_id' => 2, 'form_id' => $theirs['form']->id, 'site_setting_id' => $setting->id])))
        ->toThrow(QueryException::class, 'row-level security');
});

it('takes the header and footer out of the block places on the way down, and lets them in again on the way up', function (): void {
    $things = chromeThings(1);
    saveChrome(1, 'footer', chromeFooterOf($things));
    app(Tenancy::class)->enter(1, fn () => BlockUsage::query()->create(['content_block_id' => $things['block']->id, 'slot' => 'after_post', 'locale' => 'vi',
        'site_setting_id' => SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'layout_blocks', 'value' => []])->id]));
    $widen = require database_path('migrations/2205_01_01_000000_let_a_header_or_footer_place_a_shared_block.php');
    $validate = require database_path('migrations/2206_01_01_000000_validate_the_places_of_shared_blocks.php');
    $admin = DB::connection('pgsql_admin');
    $checks = fn (): array => array_column($admin->select("select conname, convalidated from pg_constraint where conrelid = 'block_usages'::regclass and contype = 'c' order by conname"), 'convalidated', 'conname');

    $original = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    try {
        $admin->transaction(function () use ($admin, $widen, $validate, $checks, &$down): void {
            $widen->down();
            $down = [$admin->table('block_usages')->pluck('slot')->all(), array_keys($checks())];
            $widen->up();
            $widen->up();   // a second run changes nothing
            $validate->up();
        });
    } finally {
        DB::setDefaultConnection($original);
    }

    expect($down)->toBe([['after_post'], ['block_usages_locale_check', 'block_usages_one_owner_check', 'block_usages_slot_check', 'block_usages_slot_owner_check']])
        ->and($checks())->toHaveKey('block_usages_chrome_owner_check')->each->toBeTrue();
});
