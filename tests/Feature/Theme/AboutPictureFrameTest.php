<?php

use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Theme\Rendering\BlockRenderer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\View;
use Tests\Fixtures\StorefrontCards;

/*
 * The about block's picture: the shape of its frame, its corners, and its description from the library.
 */

/** @param  array<string, mixed>  $props */
function frameHtml(array $props, int $width = 1600, int $height = 900): string
{
    app()->setLocale('vi');

    return View::make('theme::sections.about', [
        'props' => $props + ['image_url' => 'https://f/a.webp', 'heading' => 'Xưởng'],
        'dims' => ['https://f/a.webp' => [$width, $height]],
        'srcsets' => ['https://f/a.webp' => 'https://f/a.webp?w=640 640w'],
    ])->render();
}

it('draws a block left at the defaults exactly as one saved before the settings', function (int $width, int $height): void {
    $old = frameHtml([], $width, $height);

    expect(frameHtml(['image_ratio' => 'auto', 'image_corner' => 'soft'], $width, $height))->toBe($old)
        ->and(frameHtml(['image_ratio' => '21:9"', 'image_corner' => 'x" onload="alert(1)'], $width, $height))->toBe($old)
        ->and($old)->not->toContain('about__media--fit')->not->toContain('about__media--square')->not->toContain('about__media--round')
        ->toContain($height > $width ? '<div class="about__media about__media--whole">' : '<div class="about__media">');
})->with(['landscape' => [1600, 900], 'portrait' => [600, 848]]);

it('holds a chosen shape with a fixed class and keeps the focus', function (string $ratio, string $class, string $sizes): void {
    $html = frameHtml(['image_ratio' => $ratio, 'image_focus' => 'top']);

    expect($html)->toContain('<div class="about__media about__media--fit '.$class.'">')
        ->toContain('class="about__image about__image--top"')
        ->toContain('sizes="'.$sizes.'"')
        ->toContain('loading="lazy"');
})->with([
    '4:3' => ['4:3', 'about__media--4x3', '(min-width:1280px) 48.7rem, (min-width:768px) calc((100vw - 6rem) * 0.67), calc((100vw - 3rem) * 1.33)'],
    '16:9' => ['16:9', 'about__media--16x9', '(min-width:1280px) 36.5rem, (min-width:768px) calc((100vw - 6rem) * 0.5), calc((100vw - 3rem) * 1)'],
    '1:1' => ['1:1', 'about__media--1x1', '(min-width:1280px) 64.9rem, (min-width:768px) calc((100vw - 6rem) * 0.89), calc((100vw - 3rem) * 1.78)'],
]);

it('asks for a file as wide as a 16:9 picture needs while the size is not stored', function (string $ratio, string $phone): void {
    $html = View::make('theme::sections.about', [
        'props' => ['image_url' => 'https://f/a.webp', 'heading' => 'Xưởng', 'image_ratio' => $ratio],
        'srcsets' => ['https://f/a.webp' => 'https://f/a.webp?w=640 640w'],
    ])->render();

    expect($html)->toContain('calc((100vw - 3rem) * '.$phone.')"');
})->with([['4:3', '1.33'], ['16:9', '1'], ['1:1', '1.78']]);

it('cuts a portrait picture to the chosen shape and still opens it larger', function (): void {
    $html = frameHtml(['image_ratio' => '16:9', 'image_focus' => 'bottom'], 600, 848);

    expect($html)->toContain('<section class="about">')
        ->toContain('<div class="about__media about__media--fit about__media--16x9">')
        ->toContain('class="about__image about__image--bottom"')
        ->toContain('data-sf-zoom="single"')->toContain('about__zoom-hint');
});

it('takes the corners from fixed classes, on a whole portrait frame too', function (string $corner, string $class): void {
    expect(frameHtml(['image_corner' => $corner]))->toContain('<div class="about__media '.$class.'">')
        ->and(frameHtml(['image_corner' => $corner], 600, 848))->toContain('<div class="about__media about__media--whole '.$class.'">');
})->with([['none', 'about__media--square'], ['round', 'about__media--round']]);

it('refuses an unlisted shape or corner on save', function (): void {
    $errors = fn (array $props): array => Validator::make(['blocks' => [['type' => 'about', 'props' => $props]]], ['blocks' => [app(ValidPageJson::class)]])->errors()->get('blocks');

    expect($errors(['image_ratio' => '16:9', 'image_corner' => 'round']))->toBe([])
        ->and($errors(['image_ratio' => '3:2']))->not->toBe([])
        ->and($errors(['image_corner' => 'oval']))->not->toBe([]);
});

it('describes the picture with the library\'s words in the page language, else the heading, in one read', function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
    $siteId = StorefrontCards::site();

    app(Tenancy::class)->enter($siteId, function (): void {
        $described = StorefrontCards::media('co-mo-ta');
        $described->forceFill(['alt' => ['vi' => 'Xưởng may "A"', 'en' => 'The sewing floor']])->save();
        $bare = StorefrontCards::media('khong-mo-ta');
        $body = fn (int $id): array => ['blocks' => [['type' => 'about', 'props' => ['heading' => 'Về chúng tôi', 'image_url' => $id]]]];
        $draw = function (string $locale, int $id) use ($body): string {
            app()->setLocale($locale);

            return app(BlockRenderer::class)->render($body($id));
        };

        DB::flushQueryLog();
        DB::enableQueryLog();
        $vi = $draw('vi', $described->id);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        expect($vi)->toContain('alt="Xưởng may &quot;A&quot;"')
            ->and(collect($queries)->filter(fn (array $q): bool => str_contains($q['query'], '"media"'))->count())->toBe(1)
            ->and($draw('en', $described->id))->toContain('alt="The sewing floor"')
            ->and($draw('ja', $described->id))->toContain('alt="Xưởng may &quot;A&quot;"')
            ->and($draw('vi', $bare->id))->toContain('alt="Về chúng tôi"');

        // a shared block or a category band is drawn outside the page's own body
        app()->setLocale('en');
        expect(app(BlockRenderer::class)->renderBodies([$body($described->id)], [], false)[0]['html'])->toContain('alt="The sewing floor"');
    });
});
