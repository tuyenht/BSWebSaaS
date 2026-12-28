<?php

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\MenuAssignment;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Theming\StorefrontSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\StorefrontCards;

/*
 * The website's empty states, as board 40 draws them: a news category with no post yet (a soft glyph, an h2,
 * a line of help and «Xem tin mới nhất» to its parent list when there is one), a card or a «hero» post with no
 * photo (the frame keeps its ratio, tinted, with a picture glyph), and a site with no menu assigned (the bar
 * shows the site's phone, its number written out, where the menu would stand).
 */

const EMPTY_STATES_HOST = 'http://mau.platform.test';

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
});

function emptyStatesPage(string $path): string
{
    return (string) test()->get(EMPTY_STATES_HOST.$path)->assertOk()->getContent();
}

it('says a news category has no post yet and points to the newest news of its parent list', function (): void {
    $site = StorefrontCards::site();
    app(Tenancy::class)->enter($site, function (): void {
        $news = StorefrontCards::news();
        $news->update(['list_template' => 'grid-news']);
        StorefrontCards::category('Tin nội bộ', 'tin-noi-bo', $news, 'grid-news', 1);
        StorefrontCards::category('Tin ngành', 'tin-nganh', $news, 'grid-news', 2);
        StorefrontCards::post($news, 'Tin gốc', 'tin-goc', CarbonImmutable::parse('2026-10-01 08:00', 'UTC'));
    });

    $html = emptyStatesPage('/tin-noi-bo');

    expect($html)->toContain('<div class="sf-empty-state">')
        ->toContain('<h2 class="sf-empty-state__title">Chuyên mục này chưa có bài viết</h2>')
        ->toContain('<p class="sf-empty-state__text">Bài mới sẽ hiện ở đây ngay khi đăng. Trong lúc chờ, bạn có thể xem các tin mới nhất.</p>')
        ->toMatch('#<a class="sf-empty-state__button" href="/tin-tuc">Xem tin mới nhất<svg class="sf-icon"[^>]*aria-hidden="true"#')
        ->toMatch('#<span class="sf-empty-state__icon" aria-hidden="true"><svg #')
        // the old plain line is gone, and its stylesheet is linked by the new root
        ->not->toContain('Chưa có bài viết nào.')
        ->and(substr_count($html, '<h1'))->toBe(1);
});

it('says so without a button on the top news category, which has nowhere newer to point', function (): void {
    $site = StorefrontCards::site();
    app(Tenancy::class)->enter($site, fn () => StorefrontCards::news()->update(['list_template' => 'grid-news']));

    $html = emptyStatesPage('/tin-tuc');

    expect($html)->toContain('<h2 class="sf-empty-state__title">Chuyên mục này chưa có bài viết</h2>')
        ->toContain('<p class="sf-empty-state__text">Bài mới sẽ hiện ở đây ngay khi đăng.</p>')
        ->not->toContain('sf-empty-state__button')
        ->not->toContain('Trong lúc chờ');
});

it('shows the same message on a category with the titles layout', function (): void {
    StorefrontCards::site();

    $html = emptyStatesPage('/tin-tuc');

    expect($html)->toContain('<main class="category"')
        ->toContain('<h2 class="sf-empty-state__title">Chuyên mục này chưa có bài viết</h2>')
        ->not->toContain('category__empty')
        ->not->toContain('sf-empty-state__button');
});

it('keeps a card’s frame when the post has no photo: tinted, a hidden picture glyph, no image', function (): void {
    $site = StorefrontCards::site();
    app(Tenancy::class)->enter($site, function (): void {
        $news = StorefrontCards::news();
        $news->update(['list_template' => 'grid-news']);
        StorefrontCards::post($news, 'Có ảnh', 'co-anh', CarbonImmutable::parse('2026-10-02 08:00', 'UTC'), cover: StorefrontCards::media('anh-bai'));
        StorefrontCards::post($news, 'Không ảnh', 'khong-anh', CarbonImmutable::parse('2026-10-01 08:00', 'UTC'));
    });

    $html = emptyStatesPage('/tin-tuc');

    expect(substr_count($html, 'sf-card__frame--empty'))->toBe(1)
        ->and(substr_count($html, 'class="sf-card__img"'))->toBe(1)
        ->and($html)->toMatch('#<div class="sf-card__frame sf-card__frame--8x5 sf-card__frame--empty">\s*<span class="sf-card__nophoto" aria-hidden="true"><svg #');
});

it('keeps the full-width frame of a «hero» post with no cover, named as having no cover photo yet', function (): void {
    $site = StorefrontCards::site();
    app(Tenancy::class)->enter($site, function (): void {
        $post = StorefrontCards::post(StorefrontCards::news(), 'Bài không ảnh', 'bai-khong-anh', CarbonImmutable::parse('2026-10-01 08:00', 'UTC'));
        EntryTranslation::query()->where('entry_id', $post->id)->update(['body' => json_encode(['blocks' => [
            ['type' => 'richtext_html', 'props' => ['html' => '<p>Nội dung.</p>']],
        ]])]);
        $post->update(['template_override' => 'hero']);
    });

    $hero = emptyStatesPage('/tin-tuc/bai-khong-anh');

    expect($hero)->toContain('<div class="post-cover post-cover--hero">')
        ->toContain('<div class="post-cover__empty" role="img" aria-label="Chưa có ảnh đầu bài">')
        ->not->toContain('class="post-cover__img')
        ->and(strpos($hero, 'post-cover__empty'))->toBeLessThan(strpos($hero, 'class="post-band'));
});

it('draws no empty cover frame on a post without a cover in the usual look', function (): void {
    $site = StorefrontCards::site();
    app(Tenancy::class)->enter($site, fn () => StorefrontCards::post(StorefrontCards::news(), 'Bài thường', 'bai-thuong'));

    expect(emptyStatesPage('/tin-tuc/bai-thuong'))->not->toContain('post-cover');
});

it('shows the site’s phone in the bar when no menu is assigned, and none when one is', function (): void {
    $site = StorefrontCards::site();
    app(Tenancy::class)->enter($site, function (): void {
        SiteSetting::query()->updateOrCreate(['group_name' => 'general', 'key' => 'brand'], ['value' => ['name' => 'Xưởng Mẫu', 'phone' => '0901 234 567']]);
        SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'header'], ['value' => ['top_bar' => ['items' => []], 'text_size' => false, 'sticky' => false]]);
    });

    $withMenu = emptyStatesPage('/');
    expect($withMenu)->not->toContain('sf-bar__phone')->not->toContain('sf-bar__inner--nomenu');

    app(Tenancy::class)->enter($site, fn () => MenuAssignment::query()->delete());
    $bare = emptyStatesPage('/');

    expect($bare)->toContain('sf-bar__inner--nomenu')
        ->toMatch('#<a class="sf-bar__phone" href="tel:[^"]+" aria-label="Gọi 0901 234 567"><svg class="sf-icon"[^>]*aria-hidden="true"[^>]*>.*?</svg>\s*<span dir="ltr">0901 234 567</span></a>#s')
        ->not->toContain('class="sf-burger"')
        ->not->toContain('class="sf-nav sf-nav--desk"');
});

it('shows the quote button beside the phone while no menu is assigned: the contact page, else a call, else nothing', function (): void {
    $site = StorefrontCards::site();
    $brand = static fn (array $value) => SiteSetting::query()->updateOrCreate(['group_name' => 'general', 'key' => 'brand'], ['value' => $value]);
    $ulid = '';
    app(Tenancy::class)->enter($site, function () use ($brand, &$ulid): void {
        $brand(['name' => 'Xưởng Mẫu', 'phone' => '0901 234 567']);
        SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'header'], ['value' => ['top_bar' => ['items' => []], 'text_size' => false, 'sticky' => false]]);
        $entry = StorefrontCards::post(StorefrontCards::news(), 'Liên hệ', 'lien-he');
        $ulid = $entry->ulid;
        SiteSetting::query()->updateOrCreate(['group_name' => 'catalog', 'key' => 'contact_page'], ['value' => ['entry' => $entry->ulid]]);
    });
    // a website with a menu shows no such button and looks no contact page up
    $lookups = 0;
    DB::listen(function (QueryExecuted $query) use (&$lookups, &$ulid): void {
        $lookups += in_array($ulid, $query->bindings, true) ? 1 : 0;
    });
    expect(emptyStatesPage('/'))->not->toContain('sf-bar__quote')
        ->and($lookups)->toBe(0);

    app(Tenancy::class)->enter($site, fn () => MenuAssignment::query()->delete());
    expect(emptyStatesPage('/'))
        ->toMatch('#<div class="sf-bar__contact">\s*<a class="sf-bar__phone".*?</a>\s*<a class="sf-bar__quote" href="/[^"]*lien-he">Liên hệ báo giá</a>\s*</div>#s');

    // looked up once a page, also where the page itself links to it
    $lookups = 0;
    test()->get(EMPTY_STATES_HOST.'/khong-co-trang-nay')->assertNotFound()->assertSee('/tin-tuc/lien-he', false);
    expect($lookups)->toBe(1);

    // the phone bottom bar carries the call: the phone steps aside there, the way to the contact page stays
    app(Tenancy::class)->enter($site, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'floating_contact'], ['value' => [
        'enabled' => true, 'theme' => 'horizontal', 'position' => 'right', 'offset_x' => 20, 'offset_y' => 24,
        'channels' => [['key' => 'phone', 'on' => true, 'value' => '0901 234 567']],
    ]]));
    app(StorefrontSettings::class)->forget(); // a new request of a worker reads the settings afresh
    expect(emptyStatesPage('/'))->toContain('class="sf-bar__phone sf-bar__phone--hasbar"')->toContain('class="sf-bar__quote" href="/tin-tuc/lien-he"');

    // the contact page is no longer published: the button calls the site's number, and steps aside with the phone
    app(Tenancy::class)->enter($site, fn () => Entry::query()->where('ulid', $ulid)->update(['status' => 'draft']));
    expect(emptyStatesPage('/'))->toMatch('#<a class="sf-bar__quote sf-bar__quote--hasbar" href="tel:[^"]+">Liên hệ báo giá</a>#');
    $lookups = 0;
    test()->get(EMPTY_STATES_HOST.'/khong-co-trang-nay')->assertNotFound();
    expect($lookups)->toBe(1);

    // no contact page set, no bottom bar
    app(Tenancy::class)->enter($site, fn () => SiteSetting::query()->whereIn('key', ['contact_page', 'floating_contact'])->delete());
    app(StorefrontSettings::class)->forget();
    expect(emptyStatesPage('/'))->toMatch('#<a class="sf-bar__quote" href="tel:[^"]+">Liên hệ báo giá</a>#');

    // neither a contact page nor a number: no button that leads nowhere
    app(Tenancy::class)->enter($site, fn () => $brand(['name' => 'Xưởng Mẫu']));
    app(StorefrontSettings::class)->forget();
    expect(emptyStatesPage('/'))->not->toContain('sf-bar__quote')->not->toContain('sf-bar__contact')->not->toContain('sf-bar__inner--nomenu');
});
