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
     * One whole attribute, read in order from where the last one ended (`\G`): a quoted value is taken
     * as one piece, so `alt="see src='…'"` is never read as a `src`, and an unexpected character ends
     * the reading, leaving the rest of the tag as it is. An unquoted value runs, as in a browser, to the
     * next white space or `>`, so the rest of the tag is still read in the right place.
     */
    private const string ATTRIBUTE = '~\G(\s+)([^\s"\'>/=]+)(?:(\s*=\s*)("[^"]*"|\'[^\']*\'|[^\s>]+))?~';

    /** What a browser counts as white space between `srcset` candidates. */
    private const string SPACE = " \t\n\r\f";

    /**
     * The path form of $url when it is an absolute http(s) address on one of $hosts, else $url unchanged.
     *
     * @param  list<string>  $hosts  lower-case, no trailing dot
     */
    public static function relative(string $url, array $hosts): string
    {
        // A browser deletes tab, CR and LF anywhere in an address, so a path `/<LF>/x` would open host x:
        // an address holding one is never touched.
        if ($hosts === [] || strpbrk($url, "\t\n\r") !== false
            || preg_match('~\A\s*https?://([^/?#\\\\@\s]+)([/?#].*)?\z~is', $url, $m) !== 1) {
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
            $names = strtolower($tag[1]) === 'a' ? ['href'] : ['src', 'srcset'];
            $attributes = preg_replace_callback(self::ATTRIBUTE, static function (array $a) use ($names, $hosts): string {
                $raw = $a[4] ?? '';
                $name = strtolower($a[2]);
                if ($raw === '' || ! in_array($name, $names, true)) {
                    return $a[0];
                }
                // Sanitised content always quotes its values. An unquoted one is left exactly as written:
                // adding quotes to it could close an outer attribute this "tag" was only text inside.
                if ($raw[0] !== '"' && $raw[0] !== "'") {
                    return $a[0];
                }
                $quote = $raw[0];
                $inner = substr($raw, 1, -1);
                // A real address never holds a raw quote or angle bracket, nor bytes that are not UTF-8.
                // Such a value may run across what a browser reads as the end of an outer attribute, so
                // it is left exactly as written.
                if (strpbrk($inner, '"\'<>') !== false || ! mb_check_encoding($inner, 'UTF-8')) {
                    return $a[0];
                }
                $value = html_entity_decode($inner, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $new = $name === 'srcset' ? self::srcset($value, $hosts) : self::relative($value, $hosts);
                if ($new === $value) {
                    return $a[0];
                }

                return $a[1].$a[2].($a[3] ?? '=').$quote.htmlspecialchars($new, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8').$quote;
            }, $tag[2]) ?? $tag[2];

            return '<'.$tag[1].$attributes.'>';
        }, $html) ?? $html;
    }

    /**
     * A `srcset` read as browsers read it: a candidate's address runs to the next white space (a comma
     * inside it, as in `?w=400,q=80`, belongs to it; commas at its end close the candidate), then its
     * descriptor runs to the next comma. The value comes back unchanged when no address moved.
     *
     * @param  list<string>  $hosts
     */
    private static function srcset(string $value, array $hosts): string
    {
        $length = strlen($value);
        $at = 0;
        $changed = false;
        $out = [];
        while (true) {
            $at += strspn($value, self::SPACE.',', $at);
            if ($at >= $length) {
                break;
            }
            $url = substr($value, $at, strcspn($value, self::SPACE, $at));
            $at += strlen($url);
            $descriptor = '';
            if (str_ends_with($url, ',')) {
                $url = rtrim($url, ',');
            } else {
                $end = strpos($value, ',', $at);
                $end = $end === false ? $length : $end;
                $descriptor = trim(substr($value, $at, $end - $at));
                $at = $end;
            }
            $new = self::relative($url, $hosts);
            $changed = $changed || $new !== $url;
            $out[] = trim($new.' '.$descriptor);
        }

        return $changed ? implode(', ', $out) : $value;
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
