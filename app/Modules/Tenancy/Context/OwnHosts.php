<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Context;

use App\Modules\Shared\Support\OwnHostLinks;
use Illuminate\Container\Container;

/**
 * The current website's own verified hostnames as the public pages see them: stored content that
 * names one of them (a link pasted with an old address) is printed as a site-relative path. Scoped
 * to the request (like CurrentSite), and the list is read lazily — only when a value really holds
 * an absolute web address — so a page without such a link costs no query, and one with many costs
 * one (SiteResolver caches the list). Outside a tenant context nothing is rewritten.
 */
final class OwnHosts
{
    /** @var list<string>|null */
    private ?array $hosts = null;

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
        if (! str_contains($url, '//') || preg_match('~\A\s*https?://~i', $url) !== 1) {
            return $url;
        }

        return OwnHostLinks::relative($url, $this->hosts());
    }

    /** A finished piece of HTML with its own-host `a[href]` and `img[src|srcset]` made relative. */
    public function html(string $html): string
    {
        if (stripos($html, 'http') === false) {
            return $html;
        }

        return OwnHostLinks::rewrite($html, $this->hosts());
    }

    /** @return list<string> */
    private function hosts(): array
    {
        if ($this->hosts === null) {
            $this->hosts = $this->current->hasId() ? $this->sites->verifiedHostsFor($this->current->id()) : [];
        }

        return $this->hosts;
    }
}
