<?php

declare(strict_types=1);

use App\Modules\Cms\Support\BlockLayoutTranslation;
use App\Modules\Cms\Support\EntryPassages;
use App\Modules\Cms\Support\EntryProseBody;
use App\Modules\Cms\Support\GridCategoryKey;
use App\Modules\Import\Support\ImportedTexts;
use App\Modules\Import\Text\TextComparer;
use App\Modules\Media\Services\MediaUrlResolver;
use App\Modules\Shared\Support\RichTextSanitizer;
use App\Modules\Shared\Support\UntranslatedTextTranslator;
use App\Modules\Theme\Components\ComponentRegistry;
use App\Modules\Theme\Components\SectionComponent;
use App\Modules\Theme\Providers\ThemeServiceProvider;

/*
 * The text a stored body is compared by: what a visitor reads of it, whether it was written or laid out in blocks.
 */

/** @param  list<array<string, mixed>>  $blocks */
function importedTextOf(array $blocks): string
{
    $registry = new ComponentRegistry;
    foreach ((new ReflectionClassConstant(ThemeServiceProvider::class, 'SECTION_SCHEMAS'))->getValue() as $type => $schema) {
        $registry->register($type, new SectionComponent('x', $schema));
    }
    $sanitizer = new RichTextSanitizer;

    return (new ImportedTexts(new EntryPassages(
        new EntryProseBody(new MediaUrlResolver, $sanitizer),
        new BlockLayoutTranslation($registry, new GridCategoryKey, new UntranslatedTextTranslator, $sanitizer),
        $registry,
    )))->html($blocks);
}

it('gives a written body as it is', function (): void {
    expect(importedTextOf([['type' => 'richtext_html', 'props' => ['html' => '<h2>Một</h2><p>Hai</p>']]]))->toBe('<h2>Một</h2><p>Hai</p>')
        ->and(importedTextOf([]))->toBe('');
});

it('gives the texts of a layout, and of a band above a written body without the title in it', function (): void {
    $html = importedTextOf([
        ['id' => 'b-1', 'type' => 'page_header', 'props' => ['title' => 'Tên trang', 'subtitle' => 'Lời <b> dẫn']],
        ['id' => 'b-2', 'type' => 'richtext_html', 'props' => ['html' => '<p>Hai ba</p>']],
    ]);

    expect($html)->toContain('Lời &lt;b&gt; dẫn')->toContain('<p>Hai ba</p>')->not->toContain('Tên trang')
        ->and(TextComparer::compare('<p>Lời &lt;b&gt; dẫn</p><p>Hai ba</p>', $html, [])->same)->toBeTrue();
});

it('leaves out a block hidden from visitors', function (): void {
    expect(importedTextOf([
        ['id' => 'b-1', 'type' => 'richtext_html', 'props' => ['html' => '<p>Một</p>']],
        ['id' => 'b-2', 'type' => 'richtext_html', 'disabled' => true, 'props' => ['html' => '<p>Kín</p>']],
    ]))->toContain('Một')->not->toContain('Kín');
});
