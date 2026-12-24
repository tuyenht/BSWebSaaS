<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Theme\Components\SectionProps;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * Adding on the page itself in the builder (board 27): the browser draws the buttons and writes the block's
 * own fields (admin-builder-add.js, sf-builder-add.js; tests/js/builder-add.test.mjs). Here: what the
 * builder is told, that both fields of a new button reach the editor as one change under the same right as
 * typing in the panel, and that a visitor's page holds none of it.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

/**
 * The editor of a page of one banner, the builder open.
 *
 * @param  list<string>  $permissions
 */
function addOnPageEditor(array $permissions): Testable
{
    $user = User::factory()->create();
    grantRole($user, 'editor', $permissions);
    $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $user->id, 'meta' => []]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => 'gioi-thieu', 'status' => 'draft', 'body' => ['blocks' => [
        ['type' => 'hero', 'props' => ['heading' => 'Chào']],
        ['type' => 'pricing', 'props' => ['plans' => [['name' => 'A', 'features' => 'Một'], ['name' => 'B']]]],
    ]]]);

    return Livewire::actingAs($user->fresh() ?? $user)->test(Editor::class, ['ulid' => $entry->ulid])->call('openBuilder')->assertHasNoErrors();
}

/** What the builder was told about adding on the page. */
function addOnPageConfig(Testable $editor): string
{
    $html = str_replace('\u0022', '"', html_entity_decode($editor->html()));
    preg_match('/"adds":\{[^}]*\}/', $html, $match);

    return $match[0] ?? '';
}

it('offers pictures only to a member who may open the library, and says how many lines a plan shows', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $rights = ['entries.view', 'entries.create', 'entries.edit.any'];

        expect(addOnPageConfig(addOnPageEditor($rights)))->toBe('"adds":{"on":true,"pics":false,"max":'.SectionProps::MAX_ITEMS.'}');
    });
});

it('offers them to one who may', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        expect(addOnPageConfig(addOnPageEditor(['entries.view', 'entries.create', 'entries.edit.any', 'media.view'])))->toContain('"on":true,"pics":true');
    });
});

it('takes the words and the link of a new button, and a plan’s new line, in one update each', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $editor = addOnPageEditor(['entries.view', 'entries.create', 'entries.edit.any']);

        $editor->set(['blocks.0.props.cta2_label' => 'Nút phụ', 'blocks.0.props.cta2_url' => '/lien-he'])->assertHasNoErrors();
        expect($editor->get('blocks.0.props.cta2_label'))->toBe('Nút phụ');

        // the browser may send the block's fields whole when some of them are new
        $editor->set('blocks.0.props', ['heading' => 'Chào', 'cta2_label' => 'Nút phụ', 'cta2_url' => '/lien-he'])->assertHasNoErrors();
        $editor->set('blocks.1.props.plans.0.features', "Một\nHạng mục mới")->call('save')->assertHasNoErrors();
        $body = Entry::query()->firstOrFail()->translations()->firstOrFail()->body;
        expect(data_get($body, 'blocks.0.props.cta2_url'))->toBe('/lien-he')
            ->and(data_get($body, 'blocks.1.props.plans.0.features'))->toBe("Một\nHạng mục mới");
    });
});

it('leaves no trace of the builder’s buttons on a visitor’s page', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => now()->subDay(), 'meta' => []]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => 'gioi-thieu', 'status' => 'published', 'body' => ['blocks' => [
            ['type' => 'hero', 'props' => ['heading' => 'Chào']], ['type' => 'about', 'props' => ['heading' => 'Về chúng tôi']],
        ]]]);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/gioi-thieu', 'entry_id' => $entry->id]);
    });
    app(TeamContext::class)->forget();

    $this->get('http://a.test/gioi-thieu')->assertOk()->assertSee('Về chúng tôi')
        ->assertDontSee('pbx-', false)->assertDontSee('sf-builder-', false)
        ->assertDontSee(__('entries.pb.add_btn2'))->assertDontSee('about__media', false);
});
