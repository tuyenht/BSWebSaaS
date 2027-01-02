<?php

/*
 * Header and footer matrix renderer: a TOOL, not a test (outside the configured suites). Builds six
 * made-up websites (tests/Support/ChromeMatrixSites.php) on the test database and writes, through real
 * requests, the home page and one inner page of each with every header template and its paired footer,
 * and with every footer template under one header, so each template is seen on each website. Output goes
 * to CHROME_MATRIX_DIR (default .preview-out/chrome-matrix): the pages, their pictures, a copy of the
 * built css/js and manifest.json; scripts/storefront/chrome-matrix.mjs measures the pages in a browser.
 */

use App\Modules\Storefront\Support\DrawerProducts;
use App\Modules\Theme\Chrome\Rows\RowTemplates;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Fixtures\StorefrontCards;
use Tests\Support\ChromeMatrixSites;
use Tests\TestCase;

uses(TestCase::class);

it('renders the header and footer templates on very different websites for the browser matrix', function (): void {
    if (! is_file(public_path('build/manifest.json'))) {
        $this->markTestSkipped('build the front end first');
    }
    set_time_limit(0);
    $this->withVite();
    StorefrontCards::reset();
    deleteAllPlans();
    StorefrontCards::pinMediaConfig();
    config(['admin.brand.name' => 'Nền Tảng Thử', 'admin.brand.company_url' => 'https://platform.example', 'signup.trial_ad.enabled' => false]);

    $dir = env('CHROME_MATRIX_DIR', base_path('.preview-out/chrome-matrix'));
    foreach (['pages', 'media', 'build'] as $sub) {
        File::deleteDirectory($dir.'/'.$sub);
    }
    File::ensureDirectoryExists($dir.'/pages');
    File::ensureDirectoryExists($dir.'/media');
    File::copyDirectory(public_path('build'), $dir.'/build');

    // every header with the footer it is paired with, then every footer under one header
    $combos = [];
    foreach (RowTemplates::headers() as $header => $template) {
        $combos[$header.'+'.$template['pair']] = [$header, $template['pair']];
    }
    $under = array_key_first(RowTemplates::headers());
    foreach (array_keys(RowTemplates::footers()) as $footer) {
        $combos[$under.'+'.$footer] = [$under, $footer];
    }

    // what the next request of a running worker no longer holds
    $fresh = static function (): void {
        app()->forgetScopedInstances();
        app()->forgetInstance(DrawerProducts::class);
        foreach (app('router')->getRoutes() as $route) {
            $route->flushController();
        }
    };

    $pages = [];
    $websites = [];
    foreach (ChromeMatrixSites::KEYS as $key) {
        $site = ChromeMatrixSites::build($key, $dir);
        $websites[$key] = $site['title'];
        foreach ($combos as [$header, $footer]) {
            Cache::flush();
            ChromeMatrixSites::save($site, $header, $footer);
            foreach ($site['pages'] as $locale => $paths) {
                foreach ($paths as $kind => $path) {
                    $url = 'http://'.$site['host'].$path;
                    $fresh();
                    $this->get($url)->assertOk();
                    $fresh();
                    DB::enableQueryLog();
                    DB::flushQueryLog();
                    $html = (string) $this->get($url)->assertOk()->getContent();
                    $queries = count(DB::getQueryLog());
                    DB::disableQueryLog();
                    expect($html)->toContain('sf-rw__head')->toContain('sf-rw__foot');

                    $html = str_replace('http://'.$site['host'], '', $html);
                    $html = (string) preg_replace('~https://files\.test/[^"\'\s]*?/(cm-[a-z0-9-]+\.(?:webp|png|jpg))(\?[^"\'\s,]*)?~', '/media/$1', $html);
                    $file = strtolower($key)."-{$header}--{$footer}-{$locale}-{$kind}.html";
                    file_put_contents($dir.'/pages/'.$file, $html);
                    $pages[] = [
                        'file' => $file, 'website' => $key, 'header' => $header, 'footer' => $footer, 'kind' => $kind, 'lang' => $locale,
                        'menu' => $site['menu'][$locale], 'queries' => $queries, 'bytes' => strlen($html),
                    ];
                }
            }
        }
    }
    deleteAllPlans();
    file_put_contents($dir.'/manifest.json', json_encode(['websites' => $websites, 'headers' => array_keys(RowTemplates::headers()), 'footers' => array_keys(RowTemplates::footers()), 'pages' => $pages], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

    expect(array_unique(array_column($pages, 'website')))->toHaveCount(count(ChromeMatrixSites::KEYS))
        ->and(array_unique(array_column($pages, 'header')))->toHaveCount(count(RowTemplates::headers()))
        ->and(array_unique(array_column($pages, 'footer')))->toHaveCount(count(RowTemplates::footers()));
});
