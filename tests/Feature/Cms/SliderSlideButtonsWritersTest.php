<?php

use App\Modules\Admin\Support\Settings\SetLayoutBlocks;
use App\Modules\Admin\Support\Settings\SettingsChangeRejected;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Actions\RecordEntryRevision;
use App\Modules\Cms\Actions\RestoreEntryRevision;
use App\Modules\Cms\Actions\Taxonomies\SetCategoryLayoutBlocks;
use App\Modules\Cms\Enums\RevisionKind;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\EntryRevision;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Components\SlideButtons;
use Illuminate\Support\Facades\Validator;

/*
 * The roads that write a «Băng chuyển ảnh» (hero_slider) block without the page editor store it with
 * each slide holding its own buttons, as the editor does (SlideButtons::move): the site's and a
 * category's block slots (LayoutSlotInput, the one check both stores run), and a saved version put
 * back, straight on the website or into the pending change. A version saved before sliders held
 * their buttons per slide therefore never brings the band's buttons back.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

/** @return array{type: string, props: array<string, mixed>} a slider holding one pair of buttons for the whole band */
function sswBandSlider(): array
{
    return ['type' => 'hero_slider', 'props' => [
        'slides' => [['heading' => 'Một'], ['heading' => 'Hai', 'cta_label' => 'Riêng', 'cta_url' => '/rieng']],
        'cta_label' => 'Báo giá', 'cta_url' => '/lien-he',
        'autoplay' => 6,
    ]];
}

/** @return array<string, mixed> the same slider's props with each slide holding its own buttons */
function sswSlideProps(): array
{
    return [
        'slides' => [
            ['heading' => 'Một', 'cta_label' => 'Báo giá', 'cta_url' => '/lien-he'],
            ['heading' => 'Hai', 'cta_label' => 'Riêng', 'cta_url' => '/rieng'],
        ],
        'autoplay' => 6,
    ];
}

/** A new member of site 1 holding a role of $name with exactly $permissions. Call outside any site context. */
function sswUser(string $name, array $permissions): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, $name, $permissions));
    app(TeamContext::class)->forget();

    return $user->fresh() ?? $user;
}

it('stores a slider placed in the site\'s slots with each slide holding its own buttons', function (): void {
    $this->actingAs(sswUser('ssw-settings', ['settings.manage']));

    app(Tenancy::class)->enter(1, function (): void {
        app(SetLayoutBlocks::class)->handle(['after_list' => ['vi' => ['blocks' => [sswBandSlider()]]]]);

        $stored = SiteSetting::query()->where('group_name', 'storefront')->where('key', 'layout_blocks')->value('value');
        expect($stored['after_list']['vi']['blocks'][0])->toEqual(['type' => 'hero_slider', 'props' => sswSlideProps()]);
    });
});

it('stores a slider placed in a category\'s slots with each slide holding its own buttons', function (): void {
    $this->actingAs(sswUser('ssw-categories', ['taxonomies.manage']));

    app(Tenancy::class)->enter(1, function (): void {
        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        app(SetCategoryLayoutBlocks::class)->handle($category, ['after_list' => ['vi' => ['blocks' => [sswBandSlider()]]]]);

        expect(Taxonomy::query()->whereKey($category->id)->value('meta')['layout_blocks']['after_list']['vi']['blocks'][0])
            ->toEqual(['type' => 'hero_slider', 'props' => sswSlideProps()]);
    });
});

/** A live page whose first version (v1) holds a band slider, then edited to another body; returns [page, v1]. */
function sswPageWithOldVersion(User $publisher): array
{
    $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => []]);
    $page->translations()->create(['locale' => 'vi', 'title' => 'Trang chủ', 'slug' => 'trang-chu', 'status' => 'draft', 'body' => ['blocks' => [sswBandSlider()]]]);
    app(PublishEntry::class)->handle($page->fresh(), 'vi', $publisher);
    $v1 = EntryRevision::query()->where('entry_id', $page->id)->where('locale', 'vi')->sole();
    expect($v1->snapshot['body']['blocks'][0])->toEqual(sswBandSlider());

    $translation = $page->fresh()->translationFor('vi');
    $translation->update(['body' => ['blocks' => [['type' => 'cta', 'props' => ['heading' => 'Mới']]]]]);
    app(RecordEntryRevision::class)->forLocale($page->fresh(), $translation->fresh(), RevisionKind::Edit, $publisher);

    return [$page->fresh(), $v1];
}

it('puts back a version saved with the band\'s buttons with each slide holding its own', function (): void {
    $publisher = sswUser('ssw-publisher', ['entries.edit.any', 'entries.publish']);

    app(Tenancy::class)->enter(1, function () use ($publisher): void {
        [$page, $v1] = sswPageWithOldVersion($publisher);

        app(RestoreEntryRevision::class)->handle($v1, $publisher);

        expect($page->fresh()->translationFor('vi')->body['blocks'][0])->toEqual(['type' => 'hero_slider', 'props' => sswSlideProps()])
            ->and(EntryRevision::query()->where('entry_id', $page->id)->orderByDesc('id')->first()->snapshot['body']['blocks'][0]['props'])->toEqual(sswSlideProps());
    });
});

it('puts a version saved with the band\'s buttons into the pending change with each slide holding its own', function (): void {
    $publisher = sswUser('ssw-publisher', ['entries.edit.any', 'entries.publish']);
    $editor = sswUser('ssw-editor', ['entries.edit.any']);

    app(Tenancy::class)->enter(1, function () use ($publisher, $editor): void {
        [$page, $v1] = sswPageWithOldVersion($publisher);

        app(RestoreEntryRevision::class)->handle($v1, $editor);

        // the live page keeps what visitors see; the change holds the version in the new shape
        expect($page->fresh()->translationFor('vi')->body['blocks'][0]['type'])->toBe('cta')
            ->and(EntryDraft::query()->where('entry_id', $page->id)->sole()->content['locales']['vi']['body']['blocks'][0])
            ->toEqual(['type' => 'hero_slider', 'props' => sswSlideProps()]);
    });
});

it('refuses an unsafe band address in the slots, checked as the slide button it becomes', function (): void {
    $this->actingAs(sswUser('ssw-settings', ['settings.manage']));

    app(Tenancy::class)->enter(1, function (): void {
        $slider = sswBandSlider();
        $slider['props']['cta_url'] = 'javascript:alert(1)';

        expect(fn () => app(SetLayoutBlocks::class)->handle(['after_list' => ['vi' => ['blocks' => [$slider]]]]))
            ->toThrow(SettingsChangeRejected::class);
        expect(SiteSetting::query()->where('group_name', 'storefront')->where('key', 'layout_blocks')->exists())->toBeFalse();
    });
});

it('copies band buttons up to the size limit, and leaves a larger slider as sent for the check to refuse', function (): void {
    $overhead = strlen(serialize(['cta_label' => str_repeat('a', 10_000)])) - 10_000;
    $props = static fn (int $length): array => ['slides' => [[], [], [], []], 'cta_label' => str_repeat('a', $length)];
    $atLimit = intdiv(SlideButtons::MAX_COPIED_BYTES, 4) - $overhead;

    $moved = SlideButtons::move($props($atLimit));
    expect($moved)->not->toHaveKey('cta_label')
        ->and(strlen($moved['slides'][3]['cta_label']))->toBe($atLimit);

    $over = [['type' => 'hero_slider', 'props' => $props($atLimit + 1)]];
    expect(SlideButtons::moveAll($over))->toBe(['blocks' => $over, 'moved' => 0]);

    // many slides and a short value: the body as sent is far under the body limit, its copy would not be
    $many = ['slides' => array_fill(0, 3_000, []), 'cta_label' => str_repeat('a', 200)];
    expect(SlideButtons::move($many))->toBe($many);
    app(Tenancy::class)->enter(1, function () use ($many): void {
        $check = Validator::make(['blocks' => [['type' => 'hero_slider', 'props' => $many]]], ['blocks' => [app(ValidPageJson::class)]]);

        expect($check->errors()->first('blocks'))->toBe(__('entries.err_body_too_large'));
    });
});
