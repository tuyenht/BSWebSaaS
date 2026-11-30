<?php

use App\Modules\Shared\Support\RichTextSanitizer;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Theme\Rendering\PageRenderer;

/*
 * A product page draws the size and alignment the writing frame's image sheet gave a picture in its
 * description (board 06 «Thuộc tính ảnh»), as a page or post body does: the same prose classes, so the
 * same widths, alignment and text running round a captioned picture.
 */

beforeEach(function (): void {
    seedTenancy();
    app()->setLocale('vi');
});

function productSheetPage(string $description): string
{
    return app(Tenancy::class)->enter(1, fn (): string => app(PageRenderer::class)->renderProduct('Máy phay ạ', (new RichTextSanitizer)->full($description), []));
}

it('draws a sized, aligned picture with its caption as a page draws one', function (): void {
    $html = productSheetPage('<figure><a href="/lien-he"><img src="https://files.test/a.png" alt="Máy phay" data-size="md" data-align="left"></a><figcaption>Xưởng</figcaption></figure><p>Chữ chạy quanh ảnh.</p>'
        .'<figure><img src="https://files.test/b.png" alt="Bàn máy" data-size="sm" data-align="right"><figcaption>Bàn</figcaption></figure>');

    expect($html)->toContain('<a href="/lien-he"><img class="sf-prose__img sf-prose__img--md sf-prose__img--left" src="https://files.test/a.png" alt="Máy phay"></a><figcaption>Xưởng</figcaption>')
        ->toContain('<figure><img class="sf-prose__img sf-prose__img--sm sf-prose__img--right" src="https://files.test/b.png" alt="Bàn máy"><figcaption>Bàn</figcaption></figure>')
        ->not->toContain('data-size')
        ->not->toContain('data-align');
});

it('leaves a picture the sheet never touched as it is stored', function (): void {
    $html = productSheetPage('<p><img src="https://files.test/c.png" alt="c" width="320" height="200"></p>');

    expect($html)->toContain('<img src="https://files.test/c.png" alt="c" width="320" height="200" />')
        ->not->toContain('sf-prose__img');
});
