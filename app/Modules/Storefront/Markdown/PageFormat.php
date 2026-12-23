<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Markdown;

use App\Modules\Shared\Support\Cast;
use Illuminate\Http\Request;

/**
 * The two readings of a public page besides its HTML, asked for at the page's own address with
 * `?format=`: `markdown` (the page's content) and `llms` (its title, summary and links). Only these
 * exact values count; any other value is an unknown query key's business (the HTML page, never shared).
 */
final class PageFormat
{
    /** The query key that names the reading. */
    public const string KEY = 'format';

    public const string MARKDOWN = 'markdown';

    public const string LLMS = 'llms';

    /** The short spelling, answered with a redirect to MARKDOWN: one address per reading. */
    public const string SHORT = 'md';

    /** The website's index for AI tools, unprefixed (PathBuilder adds a language's prefix). */
    public const string INDEX_PATH = '/llms.txt';

    /**
     * The reading a request asks for, or null (the HTML page). The address itself has to spell it, not
     * only the value the framework cleaned up, and every key stands in it once (PHP keeps the last of
     * `format=x&format=markdown`): a shared cache keeps a copy per spelling.
     */
    public static function of(Request $request): ?string
    {
        $format = $request->query->all()[self::KEY] ?? null;
        if ($format !== self::MARKDOWN && $format !== self::LLMS) {
            return null;
        }

        $pairs = explode('&', Cast::string($request->server('QUERY_STRING')));

        return in_array(self::KEY.'='.$format, $pairs, true) && count($pairs) === count($request->query->all()) ? $format : null;
    }

    /** $address (absolute, it may carry a query) with the reading added to its query. */
    public static function url(string $address, string $format): string
    {
        [$base, $query] = [...explode('?', explode('#', $address, 2)[0], 2), ''];
        if (preg_match('~^https?://[^/]+$~i', $base) === 1) {
            $base .= '/';
        }

        return $base.'?'.($query === '' ? '' : $query.'&').self::KEY.'='.$format;
    }

    /** The scheme, host and port of an absolute address ('' when it has none). */
    public static function origin(string $address): string
    {
        return preg_match('~^https?://[^/?#]+~i', $address, $match) === 1 ? $match[0] : '';
    }
}
