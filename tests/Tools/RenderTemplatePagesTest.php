<?php

/*
 * Page template preview renderer: a TOOL, not a test (outside the configured suites). Publishes every
 * template of database/page-templates on an ephemeral test-database site, applied as the builder
 * applies one, and writes each page's storefront HTML to TEMPLATE_PREVIEW_DIR (default
 * .preview-out/templates) as `<slug>.html` with the real built assets. Library pictures point at
 * `/tpl-media/<file>`: serve database/page-templates/media there and public/ at the root, then
 * scripts/storefront/template-sweep.mjs measures the pages in a browser.
 */

use App\Modules\Tenancy\Context\Tenancy;
use Tests\Fixtures\PageTemplates;
use Tests\Fixtures\StorefrontCards;
use Tests\TestCase;

uses(TestCase::class);

it('renders every page template for the browser sweep', function (): void {
    if (! is_file(public_path('build/manifest.json'))) {
        $this->markTestSkipped('build the front end first');
    }
    $this->withVite();
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
    $siteId = StorefrontCards::site('Mẫu Trang', 'mau.platform.test');
    $templates = PageTemplates::all();
    app(Tenancy::class)->enter($siteId, function () use ($templates): void {
        $media = PageTemplates::media();
        foreach ($templates as $template) {
            StorefrontCards::page(PageTemplates::path($template['key']), $template['label'], PageTemplates::applied($template['body'], $media));
        }
    });

    $dir = env('TEMPLATE_PREVIEW_DIR', base_path('.preview-out/templates'));
    @mkdir($dir, 0775, true);
    $index = [];
    foreach ($templates as $template) {
        $slug = str_replace('template:', '', $template['key']);
        $html = (string) $this->get('http://mau.platform.test'.PageTemplates::path($template['key']))->assertOk()->getContent();
        $html = str_replace('http://mau.platform.test', '', $html);
        $html = (string) preg_replace('~https://files\.test/s/library/([a-z0-9-]+\.(?:jpg|png|webp))(\?[^"\s,]*)?~', '/tpl-media/$1', $html);
        file_put_contents($dir.'/'.$slug.'.html', $html);
        $index[] = ['slug' => $slug, 'label' => $template['label'], 'blocks' => array_map(static fn (array $block): string => (string) $block['type'], $template['body'])];
    }
    file_put_contents($dir.'/index.json', json_encode($index, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

    expect($index)->not->toBeEmpty()->toHaveCount(count($templates));
});
