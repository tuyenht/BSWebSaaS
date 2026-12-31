<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Theme\Components\ButtonLink;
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
 * The editor of a page of one banner and two plans, the builder open.
 *
 * @param  list<string>  $permissions
 */
function addOnPageEditor(array $permissions): Testable
{
    return addOnPageForm($permissions)->call('openBuilder')->assertHasNoErrors();
}

/**
 * The same page's editor, not in the builder yet; `$state`: the entry's own status and time.
 *
 * @param  list<string>  $permissions
 * @param  array<string, mixed>  $state
 */
function addOnPageForm(array $permissions, array $state = []): Testable
{
    $user = User::factory()->create();
    grantRole($user, 'editor', $permissions);
    $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $user->id, 'meta' => [], ...$state]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => 'gioi-thieu', 'status' => 'draft', 'body' => ['blocks' => [
        ['type' => 'hero', 'props' => ['heading' => 'Chào']],
        ['type' => 'pricing', 'props' => ['plans' => [['name' => 'A', 'features' => 'Một'], ['name' => 'B']]]],
    ]]]);

    return Livewire::actingAs($user->fresh() ?? $user)->test(Editor::class, ['ulid' => $entry->ulid]);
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

it('gives the page the words of an empty column’s place, its number left to the page', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $html = str_replace('\u0022', '"', html_entity_decode(addOnPageEditor(['entries.view', 'entries.create', 'entries.edit.any'])->html()));

        expect($html)->toMatch('/"add_col":"[^"]*:n /')
            // whose empty picture it is, for a screen reader
            ->toMatch('/"add_part":"[^":]*:n [^":]*"/');
    });
});

it('offers them to one who may', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        expect(addOnPageConfig(addOnPageEditor(['entries.view', 'entries.create', 'entries.edit.any', 'media.view'])))->toContain('"on":true,"pics":true');
    });
});

it('offers nothing on a page its schedule locks for the member', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $rights = ['entries.view', 'entries.create', 'entries.edit.any', 'media.view'];

        expect(addOnPageConfig(addOnPageForm($rights)))->toContain('"on":true')
            ->and(addOnPageConfig(addOnPageForm($rights, ['status' => 'scheduled', 'published_at' => now()->addDay()])))->toContain('"on":false');
    });
});

it('gives a new button its link in place of one chosen in the panel that names nothing yet', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $editor = addOnPageEditor(['entries.view', 'entries.create', 'entries.edit.any'])->call('setButtonKind', '0.props.cta2_url', 'tel');
        $chosen = (array) $editor->get('blocks.0.props');
        expect($chosen['cta2_url_do'])->toBe(['k' => 'tel'])
            // beside it a plain address opens nothing, so the button would not be drawn
            ->and(ButtonLink::of(['cta2_url' => '/lien-he'] + $chosen, 'cta2_url'))->toBeNull();

        // what a press on the page writes (writesOf in admin-builder-add.js)
        $editor->set(['blocks.0.props.cta2_label' => 'Nút phụ', 'blocks.0.props.cta2_url' => '/lien-he', 'blocks.0.props.cta2_url_do' => null])
            ->call('save')->assertHasNoErrors();
        $body = Entry::query()->firstOrFail()->translations()->firstOrFail()->body;
        expect(ButtonLink::of((array) data_get($body, 'blocks.0.props'), 'cta2_url')['href'] ?? null)->toBe('/lien-he');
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
            ['type' => 'columns', 'props' => ['cols' => '2', 'items' => [['kind' => 'text', 'col' => '1', 'text' => 'Cột đầu']]]],
        ]]]);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/gioi-thieu', 'entry_id' => $entry->id]);
    });
    app(TeamContext::class)->forget();

    $this->get('http://a.test/gioi-thieu')->assertOk()->assertSee('Về chúng tôi')
        ->assertDontSee('pbx-', false)->assertDontSee('sf-builder-', false)
        ->assertDontSee(__('entries.pb.add_btn2'))->assertDontSee('about__media', false)
        ->assertSee('Cột đầu')->assertDontSee(__('entries.pb.add_col', ['n' => 2]));
});
