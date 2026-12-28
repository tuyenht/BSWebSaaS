<?php

use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Theming\AiCrawlerCheck;
use App\Modules\Theme\Theming\RobotsTxt;
use Illuminate\Support\Facades\Cache;

/*
 * «Cho công cụ AI đọc website» on /robots.txt (group seo, key config, `ai_bots`): off adds one group
 * per AI crawler the AI check knows, each disallowing everything, while Google's search crawler
 * keeps its access; on (and any older setting without the key) leaves robots.txt as it was.
 */

beforeEach(function (): void {
    seedTenancy();
    Cache::flush();
});

/** @param array<string, mixed> $value */
function aiRobotsSet(array $value, int $site = 1): void
{
    app(Tenancy::class)->enter($site, fn () => SiteSetting::query()->updateOrCreate(
        ['group_name' => 'seo', 'key' => 'config'], ['value' => $value],
    ));
    Cache::flush();
}

it('leaves robots.txt as it was while AI tools may read the website, and for a setting without the key', function (): void {
    aiRobotsSet(['indexable' => true]);
    $this->get('http://a.test/robots.txt')->assertOk()->assertContent("User-agent: *\nDisallow:\nSitemap: http://a.test/sitemap.xml");

    aiRobotsSet(['indexable' => true, 'ai_bots' => true]);
    $this->get('http://a.test/robots.txt')->assertOk()->assertContent("User-agent: *\nDisallow:\nSitemap: http://a.test/sitemap.xml");
});

it('shuts every AI crawler the check knows out, one group each, and keeps Google in', function (): void {
    aiRobotsSet(['ai_bots' => false]);

    $body = $this->get('http://a.test/robots.txt')->assertOk()->getContent();
    $groups = implode("\n\n", array_map(fn (string $bot): string => "User-agent: {$bot}\nDisallow: /", AiCrawlerCheck::bots()));
    expect($body)->toBe("User-agent: *\nDisallow:\n\n{$groups}\nSitemap: http://a.test/sitemap.xml")
        ->and(AiCrawlerCheck::bots())->toContain('GPTBot', 'ClaudeBot', 'PerplexityBot', 'Google-Extended');

    $parsed = RobotsTxt::parse($body);
    expect($parsed->verdict('Googlebot'))->toBe('allowed')
        ->and($parsed->verdict('Bingbot'))->toBe('allowed')
        ->and(array_unique(array_values($parsed->verdicts(AiCrawlerCheck::bots()) ?? [])))->toBe(['blocked']);

    // the other website keeps its own robots.txt
    $this->get('http://b.test/robots.txt')->assertOk()->assertContent("User-agent: *\nDisallow:\nSitemap: http://b.test/sitemap.xml");
});

it('says nothing of AI tools while the website is hidden from Google: everything is closed already', function (): void {
    aiRobotsSet(['indexable' => false, 'ai_bots' => false]);

    $this->get('http://a.test/robots.txt')->assertOk()->assertContent("User-agent: *\nDisallow: /");
});

it('adds the AI groups after a custom robots.txt, as the Sitemap line is added, and drops no line of it', function (): void {
    aiRobotsSet(['ai_bots' => false, 'robots' => "User-agent: *\nDisallow: /gio-hang"]);

    $body = $this->get('http://a.test/robots.txt')->assertOk()->getContent();
    expect($body)->toStartWith("User-agent: *\nDisallow: /gio-hang\n\nUser-agent: GPTBot\nDisallow: /")
        ->and($body)->toEndWith("\nSitemap: http://a.test/sitemap.xml");
    $parsed = RobotsTxt::parse($body);
    expect($parsed->allows('Googlebot', '/san-pham'))->toBeTrue()
        ->and($parsed->allows('Googlebot', '/gio-hang'))->toBeFalse()
        ->and($parsed->verdict('ClaudeBot'))->toBe('blocked');

    // with the sitemap off the AI groups stay and no Sitemap line is left
    aiRobotsSet(['ai_bots' => false, 'sitemap' => false, 'robots' => "User-agent: *\nDisallow: /gio-hang\nSitemap: http://a.test/sitemap.xml"]);
    $body = $this->get('http://a.test/robots.txt')->assertOk()->getContent();
    expect($body)->not->toContain('Sitemap:')
        ->and(RobotsTxt::parse($body)->verdict('GPTBot'))->toBe('blocked');
});
