<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Entries\EntryTranslationContext;
use App\Modules\Admin\Support\EntryProseBody;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Ai\AnthropicTextTranslator;
use App\Modules\Shared\Ai\TextTranslationAgent;
use App\Modules\Tenancy\Context\SiteLocale as SiteLanguages;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteProfile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Ai\Prompts\AgentPrompt;

/*
 * What the AI is told when it translates a post or page (laravel/ai, faked here — never a real call):
 * what each text is (title, short description, Google title and description, body), the website's
 * brand in both languages, the kind of entry, and whether a page is a navigation page (a menu target
 * or a top-level page), whose title is then asked for as the usual website label of the target
 * language, with the platform's preferred labels («Giới thiệu» → "About Us"). Also the hard limits of
 * the Google title and description, the rule against Vietnamese diacritics, the website's tagline and
 * short description, and its fixed terms (the entry's categories named in both languages), read in a
 * fixed number of queries. The texts themselves still go as one plain list in one call; the link of
 * the new version follows its translated title.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy(); // sites 1 / 2; the cascade empties entries, menus and site_profiles
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    Cache::flush();
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key']);
});

/** Every text comes back from $answers when listed there, else as "EN: <text>" (markup kept). */
function aicFake(array $answers = []): void
{
    TextTranslationAgent::fake(fn (string $prompt): array => [
        'translations' => array_map(fn (string $text): string => $answers[$text] ?? (preg_match('/^\s*</', $text) === 1
            ? preg_replace('/>([^<>]+)</u', '>EN: $1<', $text)
            : 'EN: '.$text), json_decode($prompt, true)),
    ]);
}

function aicMember(): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'aic-editor', ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish']));

    return $user->fresh() ?? $user;
}

function aicEnglish(): void
{
    SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
    app(SiteLanguages::class)->forget();
}

/** A page of site 1 titled $title, under $parent when given, with every field filled. */
function aicPage(User $by, string $title, ?Entry $parent = null): Entry
{
    $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $by->id, 'parent_id' => $parent?->id, 'meta' => []]);
    $page->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => 'trang-'.Str::lower(Str::random(6)), 'status' => 'draft',
        'excerpt' => 'Hơn 10 năm gia công chính xác', 'seo_title' => $title.' | Cơ Khí An Vinh', 'seo_description' => 'Xưởng gia công CNC tại Hà Nội',
        'body' => ['blocks' => [['id' => 'blk-one-01', 'type' => 'cta', 'props' => ['heading' => 'Liên hệ ngay', 'text' => 'Chúng tôi trả lời trong ngày']]]]]);

    return $page->fresh() ?? $page;
}

/** Runs «Dịch bản Tiếng Anh» on $entry from the editor and returns the stored English version. */
function aicTranslate(User $member, Entry $entry): ?EntryTranslation
{
    $c = Livewire\Livewire::actingAs($member)->test(Editor::class, ['ulid' => $entry->ulid, 'locale' => 'vi']);
    $c->call('aiTranslate', 'en');
    expect($c->effects['returns'][0]['ok'] ?? null)->toBeTrue();

    return EntryTranslation::query()->where('entry_id', $entry->id)->where('locale', 'en')->first();
}

/** The instructions the agent was built with for the $nth call of the test (the fake keeps every call). */
function aicInstructions(int $nth = 1): string
{
    $seen = '';
    $call = 0;
    TextTranslationAgent::assertPrompted(function (AgentPrompt $prompt) use (&$seen, &$call, $nth): bool {
        $seen = (string) $prompt->agent->instructions();

        return ++$call === $nth;
    });

    return $seen;
}

it('tells the AI what each text is, the brand in both languages and that a page in a menu is a navigation page', function (): void {
    aicFake(['Giới thiệu' => 'About Us']);
    $member = aicMember();

    $en = app(Tenancy::class)->enter(1, function () use ($member): ?EntryTranslation {
        aicEnglish();
        $profile = SiteProfile::query()->create(['brand_name' => 'Cơ Khí An Vinh']);
        $profile->translations()->create(['site_id' => $profile->site_id, 'locale' => 'en', 'brand_name' => 'An Vinh Precision']);
        // a sub-page: a navigation page only because a menu links to it
        $parent = aicPage($member, 'Công ty');
        $page = aicPage($member, 'Giới thiệu', $parent);
        $menu = Menu::query()->create(['name' => 'Chính', 'handle' => 'primary-'.Str::lower(Str::random(4))]);
        MenuItem::query()->create(['menu_id' => $menu->id, 'position' => 0, 'link_type' => 'entry', 'routable_type' => 'entry', 'routable_id' => $page->id]);

        return aicTranslate($member, $page);
    });

    $instructions = aicInstructions();
    expect($instructions)
        ->toContain('The strings come from one page of a website whose brand is "Cơ Khí An Vinh": write the brand as "An Vinh Precision" in English.')
        ->toContain('- 1: the page title;')
        ->toContain("- 2: the page's short description")
        ->toContain('- 3: the Google title')
        ->toContain('- 4: the Google description')
        ->toContain('every string not listed is body text')
        ->toContain("This page is one of the website's navigation pages")
        ->toContain('the label English websites usually give that kind of page')
        ->toContain('- "Giới thiệu" → "About Us"')
        ->toContain('the values of'.PHP_EOL.'  the alt, title and aria-label attributes');
    // the texts still go as one plain list: the fields first, then the body, each once
    TextTranslationAgent::assertPrompted(fn (AgentPrompt $prompt): bool => json_decode($prompt->prompt, true) === [
        'Giới thiệu', 'Hơn 10 năm gia công chính xác', 'Giới thiệu | Cơ Khí An Vinh', 'Xưởng gia công CNC tại Hà Nội', 'Liên hệ ngay', 'Chúng tôi trả lời trong ngày',
    ]);
    TextTranslationAgent::assertPromptedTimes(1);
    // the link follows the translated title, as for any AI version
    expect($en?->title)->toBe('About Us')
        ->and($en?->slug)->toBe('about-us');
});

it('gives a top-level page with no menu entry the navigation rule too, and keeps a brand with no own name out of the Google texts', function (): void {
    aicFake();
    $member = aicMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aicEnglish();
        SiteProfile::query()->create(['brand_name' => 'Cơ Khí An Vinh']);
        aicTranslate($member, aicPage($member, 'Tuyển dụng'));
    });

    expect(aicInstructions())
        ->toContain('whose brand is "Cơ Khí An Vinh". The website has no English name for its brand: leave the brand out of the Google title and the Google description; everywhere else keep it exactly as it is')
        ->toContain("This page is one of the website's navigation pages")
        ->toContain('- "Tuyển dụng" → "Careers"');
});

it('takes a top-level page for a navigation page only when its title is short like a label', function (): void {
    aicFake();
    $member = aicMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aicEnglish();
        aicTranslate($member, aicPage($member, 'Gia công CNC chi tiết cho ngành ô tô'));
    });
    $long = aicInstructions();

    aicFake();
    app(Tenancy::class)->enter(1, function () use ($member): void {
        aicTranslate($member, aicPage($member, 'Giới thiệu'));
    });
    $short = aicInstructions(2);

    expect($long)->toContain('- 1: the page title;')->not->toContain('navigation pages')
        ->and($short)->toContain("This page is one of the website's navigation pages");
});

it('takes a long-titled page for a navigation page when a menu links to it', function (): void {
    aicFake();
    $member = aicMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aicEnglish();
        $page = aicPage($member, 'Gia công CNC chi tiết cho ngành ô tô');
        $menu = Menu::query()->create(['name' => 'Chính', 'handle' => 'primary-'.Str::lower(Str::random(4))]);
        MenuItem::query()->create(['menu_id' => $menu->id, 'position' => 0, 'link_type' => 'entry', 'routable_type' => 'entry', 'routable_id' => $page->id]);
        aicTranslate($member, $page);
    });

    expect(aicInstructions())->toContain("This page is one of the website's navigation pages");
});

it('asks for no website label for a sub-page outside every menu, nor for a post', function (): void {
    aicFake();
    $member = aicMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aicEnglish();
        aicTranslate($member, aicPage($member, 'Giới thiệu', aicPage($member, 'Công ty')));
    });
    $page = aicInstructions();

    aicFake();
    app(Tenancy::class)->enter(1, function () use ($member): void {
        $post = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'author_id' => $member->id, 'meta' => []]);
        $post->translations()->create(['locale' => 'vi', 'title' => 'Tin tức', 'slug' => 'tin-'.Str::lower(Str::random(6)), 'status' => 'draft',
            'body' => ['blocks' => [['type' => EntryProseBody::TYPE, 'props' => ['html' => '<p>Xin chào</p>']]]]]);
        aicTranslate($member, $post->fresh() ?? $post);
    });
    $post = aicInstructions(2);

    expect($page)->toContain('- 1: the page title;')->not->toContain('navigation pages')->not->toContain('About Us')
        ->and($post)->toContain('The strings come from one post of a website.')->toContain('- 1: the post title;')
        ->not->toContain('navigation pages')->not->toContain('Preferred');
});

it('stores a picture\'s translated alt and keeps every other attribute of the formatted text as it was', function (): void {
    $source = '<p>Xưởng <a href="/lien-he">liên hệ</a> <img data-media-id="5" data-size="md" alt="Máy phay CNC"></p>';
    // the body is sent as the editor stored it (sanitized: `<img … />`); the answer changes every attribute
    TextTranslationAgent::fake(fn (string $prompt): array => [
        'translations' => array_map(fn (string $text): string => str_contains($text, '<img')
            ? '<p>Workshop <a href="https://evil.test/">contact</a> <img data-media-id="9" data-size="sm" alt="CNC milling machine" /></p>'
            : 'EN: '.$text, json_decode($prompt, true)),
    ]);
    $member = aicMember();

    $en = app(Tenancy::class)->enter(1, function () use ($member, $source): ?EntryTranslation {
        aicEnglish();
        $post = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'author_id' => $member->id, 'meta' => []]);
        $post->translations()->create(['locale' => 'vi', 'title' => 'Xưởng mới', 'slug' => 'xuong-'.Str::lower(Str::random(6)), 'status' => 'draft',
            'body' => ['blocks' => [['type' => EntryProseBody::TYPE, 'props' => ['html' => $source]]]]]);

        return aicTranslate($member, $post->fresh() ?? $post);
    });

    $html = (string) ($en?->body['blocks'][0]['props']['html'] ?? '');
    expect($html)->toContain('alt="CNC milling machine"')->toContain('href="/lien-he"')->toContain('data-media-id="5"')->toContain('data-size="md"')
        ->not->toContain('evil.test')->not->toContain('Máy phay');
});

it('sends a formatted text\'s alt for translation and takes nothing else of its markup from the answer', function (): void {
    TextTranslationAgent::fake([['translations' => ['<p><img data-media-id="7" alt="Welding fixture" class="x"> <a href="/x">More</a></p>']]]);

    expect((new AnthropicTextTranslator)->translate(['<p><img data-media-id="5" alt="Đồ gá hàn"> <a href="/lien-he">Xem thêm</a></p>'], 'vi', 'en'))
        ->toBe(['<p><img data-media-id="5" alt="Welding fixture"> <a href="/lien-he">More</a></p>']);
    TextTranslationAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains((string) $prompt->agent->instructions(), 'translate only the text between tags and the values of'));
});

it('stores the repaired text when the first answer leaves a Vietnamese sentence in the body, with exactly two agent calls', function (): void {
    config(['bs-ai.translate.repair' => true, 'bs-ai.translate.timeout' => 20, 'bs-ai.translate.budget' => 25]);
    TextTranslationAgent::fake(function (string $prompt): array {
        $texts = json_decode($prompt, true);
        if (count($texts) === 1) {
            return ['translations' => ['We reply within the day']];
        }

        return ['translations' => array_map(fn (string $text): string => $text === 'Chúng tôi trả lời trong ngày' ? 'Chúng tôi trả lời được trong ngày của' : 'Translated '.Str::ascii($text), $texts)];
    });
    $member = aicMember();

    $en = app(Tenancy::class)->enter(1, function () use ($member): ?EntryTranslation {
        aicEnglish();

        return aicTranslate($member, aicPage($member, 'Giới thiệu'));
    });

    TextTranslationAgent::assertPromptedTimes(2);
    $stored = json_encode($en?->body, JSON_UNESCAPED_UNICODE);
    expect($stored)->toContain('We reply within the day')->not->toContain('được trong ngày');
});

it('states the Google limits as hard limits and the rule against Vietnamese diacritics, and keeps a brand with no Vietnamese letter', function (): void {
    aicFake();
    $member = aicMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aicEnglish();
        SiteProfile::query()->create(['brand_name' => 'BS Tech']);
        aicTranslate($member, aicPage($member, 'Đào tạo', aicPage($member, 'Công ty')));
    });

    expect(aicInstructions())
        ->toContain('- 3: the Google title (the title in search results: at most 60 characters, counting everything: letters, spaces and punctuation);')
        ->toContain('- 4: the Google description (the text in search results: at most 160 characters, counting everything: letters, spaces and punctuation);')
        ->not->toContain('about 60')->not->toContain('about 160')
        ->toContain('Leave no Vietnamese word and no Vietnamese diacritics')
        ->toContain('whose brand is "BS Tech": keep the brand as it is.');
});

/** A category of site 1 in $vocabulary named $vi in Vietnamese and, when given, $en in English. */
function aicCategory(string $vi, ?string $en, string $vocabulary = 'post_cat'): Taxonomy
{
    $category = Taxonomy::query()->create(['vocabulary' => $vocabulary, 'position' => 0]);
    $category->translations()->create(['locale' => 'vi', 'name' => $vi, 'slug' => Str::slug($vi).'-'.Str::lower(Str::random(4))]);
    if ($en !== null) {
        $category->translations()->create(['locale' => 'en', 'name' => $en, 'slug' => Str::slug($en).'-'.Str::lower(Str::random(4))]);
    }

    return $category;
}

it('sends the website\'s tagline and short description and the entry\'s categories named in English as fixed terms, nothing personal', function (): void {
    aicFake();
    $member = aicMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        aicEnglish();
        $profile = SiteProfile::query()->create(['brand_name' => 'Cơ Khí An Vinh', 'email' => 'lienhe@example.test', 'phone' => '0912345678',
            'address_line' => '12 Lê Lợi', 'representative' => 'Nguyễn Văn An']);
        $profile->translations()->create(['site_id' => $profile->site_id, 'locale' => 'vi', 'tagline' => 'Gia công chính xác từ 2010', 'short_description' => 'Xưởng cơ khí chính xác cho ngành ô tô']);
        $profile->translations()->create(['site_id' => $profile->site_id, 'locale' => 'en', 'tagline' => 'Precision machining since 2010']);
        $post = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'author_id' => $member->id, 'meta' => []]);
        $post->translations()->create(['locale' => 'vi', 'title' => 'Huấn luyện an toàn định kỳ', 'slug' => 'hl-'.Str::lower(Str::random(6)), 'status' => 'draft',
            'body' => ['blocks' => [['type' => EntryProseBody::TYPE, 'props' => ['html' => '<p>Đào tạo an toàn</p>']]]]]);
        $post->assignCategories([aicCategory('Đào tạo', 'Training')->id, aicCategory('Tin nội bộ', null)->id, aicCategory('Sự kiện', 'Events')->id]);
        // a tag is a facet term, not a category
        $tag = aicCategory('An toàn', 'Safety', Taxonomy::TAG);
        $post->taxonomies()->attach($tag->id, ['position' => Entry::FACET_POSITION_BASE, 'site_id' => 1]);
        aicTranslate($member, $post->fresh() ?? $post);
    });

    $instructions = aicInstructions();
    expect($instructions)
        ->toContain('About the website, as background only')
        // the tagline in English, the short description in Vietnamese where English has none
        ->toContain('- tagline: "Precision machining since 2010"')
        ->toContain('- what it does: "Xưởng cơ khí chính xác cho ngành ô tô"')
        ->toContain('Fixed terms, names the website already shows in English')
        ->toContain('- "Đào tạo" → "Training"')
        ->toContain('- "Sự kiện" → "Events"')
        ->not->toContain('Tin nội bộ')->not->toContain('Safety')
        ->not->toContain('lienhe@')->not->toContain('0912345678')->not->toContain('Lê Lợi')->not->toContain('Nguyễn Văn An');
    expect(strpos($instructions, '"Đào tạo" → "Training"'))->toBeLessThan(strpos($instructions, '"Sự kiện" → "Events"'));
});

it('reads the website and the fixed terms in the same number of queries whatever the number of categories', function (): void {
    $member = aicMember();

    [$one, $many] = app(Tenancy::class)->enter(1, function () use ($member): array {
        aicEnglish();
        SiteProfile::query()->create(['brand_name' => 'Cơ Khí An Vinh']);
        $count = function (int $categories) use ($member): int {
            $post = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'author_id' => $member->id, 'meta' => []]);
            $post->translations()->create(['locale' => 'vi', 'title' => 'Tin', 'slug' => 'tin-'.Str::lower(Str::random(6)), 'status' => 'draft']);
            $ids = [];
            for ($i = 1; $i <= $categories; $i++) {
                $ids[] = aicCategory("Mục {$i}", "Section {$i}")->id;
            }
            $post->assignCategories($ids);
            $post = $post->fresh() ?? $post;
            $context = app(EntryTranslationContext::class);
            $context->for($post, 'vi', 'en', ['title' => 'Tin'], ['Tin']);   // the site's languages, read once per request

            return countQueries(fn () => $context->for($post, 'vi', 'en', ['title' => 'Tin'], ['Tin']));
        };

        return [$count(1), $count(8)];
    });

    // a post: two queries for the website (one per language) and one for the fixed terms
    expect($one)->toBe(3)->and($many)->toBe($one);
});
