<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

/**
 * A link a person pasted with the website's own address in it (`https://old-name.example/tin-tuc/a?x#y`)
 * is printed as the site-relative path (`/tin-tuc/a?x#y`), so a change of domain needs no edit of the
 * content and the visitor never takes a redirect hop. Pure and applied to the finished page only: what
 * is stored is never touched. Only `<a href>` and `<img src|srcset>` are read, so canonical, hreflang,
 * Open Graph and structured data keep their absolute addresses.
 *
 * A host counts as the site's own when it equals one of the site's verified hostnames, compared
 * lower-case and without a trailing dot, over http or https and with no port or credentials. Anything
 * else (another site, the media host, `mailto:`, `tel:`, a fragment, a relative path) is left as it is.
 */
final class OwnHostLinks
{
    /** One tag at a time: the quoted attribute values are matched with their quotes, so `>` inside one is safe. */
    private const string TAG = '~<(a|img)\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>~i';

    /**
     * The path form of $url when it is an absolute http(s) address on one of $hosts, else $url unchanged.
     *
     * @param  list<string>  $hosts  lower-case, no trailing dot
     */
    public static function relative(string $url, array $hosts): string
    {
        if ($hosts === [] || preg_match('~\A\s*https?://([^/?#\\\\@\s]+)([/?#].*)?\z~is', $url, $m) !== 1) {
            return $url;
        }
        $host = rtrim(strtolower($m[1]), '.');
        if (! in_array($host, $hosts, true)) {
            return $url;
        }

        $rest = $m[2] ?? '';
        if ($rest === '' || $rest[0] === '?' || $rest[0] === '#') {
            $rest = '/'.$rest;
        }

        // `//x` or `/\x` would read as another host in a browser
        return preg_match('~\A/[/\\\\]~', $rest) === 1 ? $url : $rest;
    }

    /**
     * $html with every own-host `a[href]`, `img[src]` and `img[srcset]` made relative.
     *
     * @param  list<string>  $hosts
     */
    public static function rewrite(string $html, array $hosts): string
    {
        if ($hosts === [] || ! self::mentionsAny($html, $hosts)) {
            return $html;
        }

        return preg_replace_callback(self::TAG, static function (array $tag) use ($hosts): string {
            $attributes = (string) preg_replace_callback(
                '~(\s)(href|src|srcset)=("([^"]*)"|\'([^\']*)\')~i',
                static function (array $a) use ($tag, $hosts): string {
                    $name = strtolower($a[2]);
                    $isLink = strtolower($tag[1]) === 'a';
                    if (($isLink && $name !== 'href') || (! $isLink && $name === 'href')) {
                        return $a[0];
                    }
                    $quote = $a[3][0];
                    $value = html_entity_decode(($a[5] ?? '') !== '' ? $a[5] : ($a[4] ?? ''), ENT_QUOTES | ENT_HTML5);
                    $new = $name === 'srcset' ? self::srcset($value, $hosts) : self::relative($value, $hosts);
                    if ($new === $value) {
                        return $a[0];
                    }

                    return $a[1].$a[2].'='.$quote.htmlspecialchars($new, ENT_QUOTES | ENT_HTML5, 'UTF-8', false).$quote;
                },
                $tag[2],
            );

            return '<'.$tag[1].$attributes.'>';
        }, $html) ?? $html;
    }

    /**
     * @param  list<string>  $hosts
     */
    private static function srcset(string $value, array $hosts): string
    {
        return implode(', ', array_map(static function (string $candidate) use ($hosts): string {
            $parts = preg_split('~\s+~', trim($candidate), 2) ?: [''];

            return trim(self::relative($parts[0], $hosts).' '.($parts[1] ?? ''));
        }, explode(',', $value)));
    }

    /**
     * Cheap pre-check so a page that never names the site's own host costs one scan, no regex pass.
     *
     * @param  list<string>  $hosts
     */
    private static function mentionsAny(string $html, array $hosts): bool
    {
        foreach ($hosts as $host) {
            if (stripos($html, $host) !== false) {
                return true;
            }
        }

        return false;
    }
}
