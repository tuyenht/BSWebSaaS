<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Context;

use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\OwnHostLinks;
use Illuminate\Container\Container;

/**
 * The current website's own verified hostnames as the public pages see them: stored content that
 * names one of them (a link pasted with an old address) is printed as a site-relative path. Scoped
 * to the request (like CurrentSite). The list is read lazily, only when a value holds a web address
 * on a host that could be the site's (not the media host, not a well-known outside service such as a
 * video player), so text whose only addresses are pictures from the media library or videos never
 * reads it. When it is read it costs one cache read per site per request (SiteResolver keeps it for a
 * minute), remembered per site id, so a request, command or job that moves from one website to another
 * never prints one site's links with the other's hosts. With no site set nothing is rewritten, and that
 * empty answer is not remembered.
 */
final class OwnHosts
{
    /** Outside services no website can verify as its own: an address on one never needs the site's list. */
    private const array FOREIGN = [
        'www.w3.org',
        'www.youtube-nocookie.com', 'www.youtube.com', 'youtube.com', 'youtu.be',
        'player.vimeo.com', 'vimeo.com',
    ];

    /** @var array<int, list<string>> site id → its verified hosts */
    private array $hosts = [];

    public function __construct(private readonly SiteResolver $sites, private readonly CurrentSite $current) {}

    /**
     * The current request's holder applied to one link, for static callers: a value that is not an absolute
     * web address, or a process with no holder bound (a plain unit test), comes back unchanged.
     */
    public static function path(string $url): string
    {
        if (preg_match('~\A\s*https?://~i', $url) !== 1) {
            return $url;
        }
        $container = Container::getInstance();

        return $container->bound(self::class) ? $container->make(self::class)->relative($url) : $url;
    }

    /** One stored link: its path form when it is on this site's own host, else unchanged. */
    public function relative(string $url): string
    {
        if (preg_match('~\A\s*https?://~i', $url) !== 1 || ! $this->mayNameOwnHost($url)) {
            return $url;
        }

        return OwnHostLinks::relative($url, $this->hosts());
    }

    /** A finished piece of HTML with its own-host `a[href]` and `img[src|srcset]` made relative. */
    public function html(string $html): string
    {
        if (! $this->mayNameOwnHost($html)) {
            return $html;
        }

        return OwnHostLinks::rewrite($html, $this->hosts());
    }

    /**
     * The cheap check before the list is read: does $text hold an http(s) address whose host could be
     * the site's? The media host and FOREIGN never are, nor a host with a port or credentials (OwnHostLinks
     * leaves those alone).
     */
    private function mayNameOwnHost(string $text): bool
    {
        if (stripos($text, 'http') === false || preg_match_all('~https?://([^/?#\s"\'<>\\\\]+)~i', $text, $found) < 1) {
            return false;
        }
        $foreign = [...self::FOREIGN, ...self::mediaHosts()];
        foreach ($found[1] as $host) {
            $host = rtrim(strtolower($host), '.');
            if (! str_contains($host, ':') && ! str_contains($host, '@') && ! in_array($host, $foreign, true)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> the hosts the media libraries' files are served from, every website's alike */
    public static function mediaHosts(): array
    {
        $hosts = [];
        foreach (['media.cloudflare.base', 'media.imgproxy.base'] as $key) {
            $host = parse_url(Cast::string(config($key)), PHP_URL_HOST);
            if (is_string($host) && $host !== '') {
                $hosts[] = rtrim(strtolower($host), '.');
            }
        }

        return $hosts;
    }

    /** @return list<string> */
    private function hosts(): array
    {
        if (! $this->current->hasId()) {
            return [];
        }
        $siteId = $this->current->id();

        return $this->hosts[$siteId] ??= $this->sites->verifiedHostsFor($siteId);
    }
}
