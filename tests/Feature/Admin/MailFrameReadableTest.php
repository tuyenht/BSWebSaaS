<?php

use App\Modules\Admin\Support\Mail\MailTemplateRenderer;
use App\Modules\Admin\Support\MailBrand;
use App\Modules\Admin\Support\MailButton;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Theme\Theming\ReadableColor;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

/*
 * Every mail's frame reads on a phone and for weaker eyes, whatever colour a website picked: the main
 * button carries white 16px bold words on a fill they read on at 4.5:1 (a pale brand is darkened, hue
 * kept), is 46px tall, has a VML twin for Outlook on Windows; no part of the frame is wider than a
 * 390px phone outside a container capped by max-width; Outlook gets Arial instead of its Times
 * fallback; and a mail sent with no website signs with the platform's brand, not the app's name.
 */

beforeEach(function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate site_settings, site_profiles restart identity cascade');
    app()->setLocale('vi');
});

function mfrBrand(string $color): void
{
    app(Tenancy::class)->enter(1, function () use ($color): void {
        SiteProfile::query()->create(['brand_name' => 'Cơ khí An Vinh', 'hotline' => '0909 123 456']);
        app(SettingsRepository::class)->put('email', 'brand', ['logo_media_id' => null, 'color' => $color]);
    });
}

function mfrBrandedMail(): string
{
    return (string) app(Tenancy::class)->enter(1, fn () => (new MailMessage)
        ->greeting('Xin chào')->line('Website của bạn đã sẵn sàng.')->action('Đặt mật khẩu', 'https://anvinh.test/dat-mat-khau?t=1&u=2')->render());
}

/**
 * The button of a rendered mail: its link's style, its cell's fill and the Outlook shape's fill.
 *
 * @return array{link: string, cell: string, vml: string, words: string}
 */
function mfrButton(string $html): array
{
    preg_match('/<td bgcolor="(#[0-9a-f]{6})"[^>]*>\s*<a [^>]*style="([^"]*)"[^>]*>([^<]*)<\/a>/u', $html, $button);
    preg_match('/<v:roundrect [^>]*fillcolor="(#[0-9a-f]{6})"/', $html, $vml);

    return ['cell' => $button[1] ?? '', 'link' => $button[2] ?? '', 'words' => $button[3] ?? '', 'vml' => $vml[1] ?? ''];
}

/** The fill a button's link paints and checks: white words at 4.5:1 or more, 16px bold, 46px tall. */
function mfrExpectReadable(array $button): string
{
    preg_match('/background-color:\s*(#[0-9a-f]{6})/', $button['link'], $fill);
    $fill = $fill[1] ?? '';

    expect($fill)->not->toBe('')
        ->and($button['cell'])->toBe($fill)
        ->and($button['vml'])->toBe($fill)
        ->and($button['link'])->toMatch('/(?:^|;)\s*color:\s*#ffffff/')
        ->toMatch('/font-size:\s*16px/')->toMatch('/font-weight:\s*bold/')
        ->toMatch('/padding:\s*12px 24px/')->toMatch('/line-height:\s*22px/')
        ->and(ReadableColor::ratio('#ffffff', $fill))->toBeGreaterThanOrEqual(4.5);

    return $fill;
}

it('gives a website\'s button white words that read on its colour, darkened only when needed', function (string $brand, bool $kept): void {
    mfrBrand($brand);

    $fill = mfrExpectReadable(mfrButton(mfrBrandedMail()));

    expect($fill === $brand)->toBe($kept);
})->with([
    'light brand (yellow)' => ['#facc15', false],
    'mid brand (blue)' => ['#3b82f6', false],
    'dark brand (plum)' => ['#9d174d', true],
]);

it('gives a «Mẫu thư» template\'s button the same readable look', function (string $brand): void {
    mfrBrand($brand);
    $html = (string) app(Tenancy::class)->enter(1, function (): string {
        $body = app(MailTemplateRenderer::class)->html('<p>Chào bạn</p><p><a href="https://anvinh.test/xac-minh">Xác minh email</a></p>', [], app(MailBrand::class)->current()['color'] ?? '');

        return (string) (new MailMessage)->markdown('notifications::email', ['templateHtml' => new HtmlString($body), 'templateText' => ''])->render();
    });

    $button = mfrButton($html);
    mfrExpectReadable($button);
    expect($button['words'])->toBe('Xác minh email');
})->with(['light brand (yellow)' => '#facc15', 'mid brand (blue)' => '#3b82f6', 'dark brand (plum)' => '#9d174d']);

it('gives a mail with no website, or an error, the same readable button in the framework\'s colours', function (?string $level, string $fill): void {
    $mail = (new MailMessage)->greeting('Xin chào')->line('Nội dung')->action('Mở', 'https://example.test');
    if ($level === 'error') {
        $mail->error();
    }

    expect(mfrExpectReadable(mfrButton((string) $mail->render())))->toBe($fill);
})->with([
    'no website' => [null, '#18181b'],
    'error' => ['error', '#dc2626'],
]);

it('fits a 390px phone: nothing wider unless a max-width caps it, even with the <style> block dropped', function (?string $brand): void {
    if ($brand !== null) {
        mfrBrand($brand);
    }
    $html = $brand !== null ? mfrBrandedMail()
        : (string) (new MailMessage)->greeting('Xin chào')->line('Nội dung')->action('Mở', 'https://example.test')->render();
    // what a program that keeps only inline styles sees: the comments (Outlook's own rules) and <style> go
    $inline = (string) preg_replace(['/<!--.*?-->/s', '/<style\b.*?<\/style>/s'], '', $html);

    preg_match_all('/<(table|td|div|img)\b[^>]*>/i', $inline, $tags);
    $wide = [];
    foreach ($tags[0] as $tag) {
        $attr = preg_match('/\swidth="(\d+)"/', $tag, $w) === 1 ? (int) $w[1] : 0;
        $style = preg_match('/\sstyle="([^"]*)"/', $tag, $s) === 1 ? $s[1] : '';
        $fixed = preg_match('/(?:^|;)\s*width:\s*(\d+)px/', $style, $f) === 1 ? (int) $f[1] : 0;
        $capped = preg_match('/max-width:\s*(\d+)px/', $style) === 1 && preg_match('/(?:^|;)\s*width:\s*100%/', $style) === 1;
        if ($fixed > 390 || ($attr > 390 && ! $capped)) {
            $wide[] = $tag;
        }
    }

    expect($wide)->toBe([])
        ->and($html)->toContain('class="inner-body"');
})->with(['a website\'s mail' => '#3b82f6', 'a mail with no website' => null]);

it('keeps Outlook on Arial, not its Times New Roman fallback, with a font stack that draws Vietnamese', function (): void {
    $html = (string) (new MailMessage)->line('Tiếng Việt có dấu: ắ ằ ẳ ẵ ặ')->render();

    expect($html)->toMatch('/<!--\[if mso\]>\s*<style[^>]*>[^<]*font-family:\s*Arial/')
        ->toContain('Tiếng Việt có dấu: ắ ằ ẳ ẵ ặ')
        ->toContain('Segoe UI')->toContain('Roboto')->toContain('Arial');
});

it('reads the page footer of a mail with no website at AA contrast', function (): void {
    $html = (string) (new MailMessage)->line('Nội dung')->render();

    preg_match('/<table class="footer".*?<p style="([^"]*)"/s', $html, $p);
    preg_match('/(?:^|;)\s*color:\s*(#[0-9a-f]{6})/', $p[1] ?? '', $color);

    expect(ReadableColor::ratio($color[1] ?? '#ffffff', '#fafafa'))->toBeGreaterThanOrEqual(4.5);
});

it('signs a mail with no website with the platform\'s brand, the app\'s name only when the brand is blank', function (string $brand, string $signer): void {
    config(['app.name' => 'TenNoiBo', 'admin.brand.name' => $brand]);
    $mail = (new MailMessage)->greeting('Xin chào')->line('Nội dung')->action('Mở', 'https://example.test');
    $html = (string) $mail->render();
    $text = (string) app(Markdown::class)->renderText('notifications::email', $mail->data());

    expect($html)->toContain('<title>'.$signer.'</title>')
        ->toContain("Trân trọng,<br>\n".$signer)
        ->toContain('© '.now(SiteTime::DEFAULT_ZONE)->year.' '.$signer.'.')
        ->and($text)->toContain($signer)->toContain('Mở: https://example.test');
    if ($signer !== 'TenNoiBo') {
        expect($html.$text)->not->toContain('TenNoiBo');
    }
})->with([
    'brand set' => ['Nền Tảng Thử', 'Nền Tảng Thử'],
    'brand blank' => ['  ', 'TenNoiBo'],
]);

it('names the website in a website\'s mail title, not the app', function (): void {
    config(['app.name' => 'TenNoiBo']);
    mfrBrand('#9d174d');

    expect(mfrBrandedMail())->toContain('<title>Cơ khí An Vinh</title>')->not->toContain('TenNoiBo');
});

it('paints a «Mẫu thư» button with the darkened fill, never the raw pale brand', function (): void {
    $raw = '#facc15';
    $html = app(Tenancy::class)->enter(1, fn (): string => (string) app(MailTemplateRenderer::class)
        ->html('<p>Chào bạn</p><p><a href="https://anvinh.test/xac-minh">Xác minh email</a></p>', [], $raw));
    $fill = MailBrand::buttonFill($raw);

    expect($fill)->not->toBe($raw)
        ->and($html)->toContain('bgcolor="'.$fill.'"')->toContain('background-color:'.$fill)
        ->not->toContain($raw);
});

it('escapes the link and the words of the Outlook button so neither breaks its attribute or the comment', function (): void {
    $vml = MailButton::vml('https://x.test/a"b&c--d', 'Mở "ngay" & --đi', '#18181b');

    expect($vml)->toContain('href="https://x.test/a&quot;b&amp;c-&#45;d"')
        ->toContain('&quot;ngay&quot; &amp; -&#45;đi')
        ->not->toContain('-->');
    preg_match('/href="([^"]*)"/', $vml, $href);
    expect($href[1])->not->toContain('"');
});

it('gives Outlook on Windows a 570px ghost table around the card and the footer', function (): void {
    $html = (string) (new MailMessage)->greeting('Xin chào')->line('Nội dung')->render();
    $ghost = '<!--[if mso]><table role="presentation" width="570" align="center" cellpadding="0" cellspacing="0"><tr><td><![endif]-->';

    expect(substr_count($html, $ghost))->toBe(2)
        ->and(substr_count($html, '<!--[if mso]></td></tr></table><![endif]-->'))->toBe(2)
        ->and(strpos($html, $ghost))->toBeLessThan((int) strpos($html, 'class="inner-body"'));
});
