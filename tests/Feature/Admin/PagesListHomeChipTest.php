<?php

use App\Modules\Admin\Livewire\Entries\Index;
use App\Modules\Cms\Actions\Taxonomies\CreateTaxonomy;
use App\Modules\Cms\Data\TaxonomyData;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use Livewire\Livewire;

/*
 * The pages list marks the website's Home page with board 05's «Trang chủ» chip: an icon and its
 * text after the name, its copy leading the phone card's detail line. Pages only (the Home page cannot
 * be moved to the trash, so the trash never shows it).
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

function hcPage(User $author, string $title, string $slug): Entry
{
    $entry = Entry::query()->create(['type' => 'page', 'status' => 'published', 'author_id' => $author->id]);
    $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => $slug, 'status' => 'published', 'body' => ['blocks' => []]]);

    return $entry;
}

/** @return list<string> the HTML of each row of the list, in order */
function hcRows(string $html): array
{
    preg_match_all('/<div[^>]*role="row"[^>]*>.*?(?=<div[^>]*role="row"|$)/s', $html, $m);

    return $m[0];
}

it('puts the «Trang chủ» chip on the Home row only, in the title row and on the card line', function (): void {
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        grantRole($user, 'editor', ['entries.view']);
        hcPage($user, 'Trang chủ An Vinh', PathBuilder::HOME_SLUG);
        hcPage($user, 'Giới thiệu', 'gioi-thieu');

        $html = Livewire::actingAs($user->fresh())->test(Index::class)->html();
        $rows = collect(hcRows($html));
        $home = $rows->first(fn (string $r): bool => str_contains($r, 'Trang chủ An Vinh'));
        $other = $rows->first(fn (string $r): bool => str_contains($r, 'Giới thiệu'));

        expect($home)->not->toBeNull()
            ->and($other)->not->toBeNull();

        $chip = '/<span class="list-home"[^>]*>\s*(<!--.*?-->\s*)*<svg[^>]*class="[^"]*\blist-home-i\b[^"]*"[^>]*>.*?<\/svg>\s*(<!--.*?-->\s*)*'.preg_quote(__('entries.kind_home'), '/').'<\/span>/s';
        // once after the name (before the ✎), once as the card line's first piece
        expect(preg_match_all($chip, (string) $home))->toBe(2)
            ->and((string) $home)->toMatch('/class="list-name"[^>]*>.*?Trang chủ An Vinh.*?<\/a>\s*(<!--.*?-->\s*)*<span class="list-home">/s')
            ->and((string) $home)->toMatch('/<div class="list-meta">\s*(<!--.*?-->\s*)*<span class="list-m" data-for="home"><span class="list-home">/s')
            ->and((string) $other)->not->toContain('list-home')
            ->and((string) $other)->not->toContain('data-for="home"');
    });
});

it('shows no «Trang chủ» chip in the posts list, even for a post whose slug is the Home one', function (): void {
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        grantRole($user, 'editor', ['entries.view']);
        $root = app(CreateTaxonomy::class)->handle('post_cat', null, new TaxonomyData(names: ['vi' => 'Tin tức']));
        ContentSection::query()->create(['key' => 'posts', 'label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $root->id, 'permission_prefix' => 'entries', 'sort_order' => 1]);
        $post = Entry::query()->create(['type' => 'post', 'status' => 'published', 'author_id' => $user->id, 'published_at' => now()->subDay()]);
        $post->translations()->create(['locale' => 'vi', 'title' => 'Bài trùng tên trang chủ', 'slug' => PathBuilder::HOME_SLUG, 'status' => 'published', 'body' => ['blocks' => []]]);
        $post->assignCategories([$root->id]);

        $html = (string) Livewire::actingAs($user->fresh())->test(Index::class, ['section' => 'posts'])->html();

        expect($html)->toContain('Bài trùng tên trang chủ')
            ->and($html)->not->toContain('list-home')
            ->and($html)->not->toContain('data-for="home"');
    });
});
