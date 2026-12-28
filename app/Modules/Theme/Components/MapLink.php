<?php

declare(strict_types=1);

namespace App\Modules\Theme\Components;

use App\Modules\Shared\Support\Cast;

/**
 * The two addresses of a block's map: the one its frame shows (embed) and the link beside it (open).
 *
 * The «Open in Google Maps» address beside an embedded map (partials.sf-map-load). It searches the
 * place the map shows: the embed's own `q` text when it has one (a `maps?q=…&output=embed` link), else
 * the block's address, else the centre of a Google `embed?pb=…` link (its `!2d<lng>!3d<lat>` pair).
 * Null when none of these is known: the page then shows no link rather than a wrong place.
 */
final class MapLink
{
    private const string SEARCH = 'https://www.google.com/maps/search/?api=1&query=';

    /**
     * The address the page's map frame can show, from what an author pasted: the whole code of Google
     * Maps' «Embed a map» (its `src` is taken) or the bare address. Only the embed form of
     * www.google.com is drawn by a browser here (StorefrontCsp's frame-src, and Google refuses its
     * ordinary pages in a frame), so another Google host is moved there and anything else, a share
     * link (maps.app.goo.gl) included, is null.
     */
    public static function embed(string $pasted): ?string
    {
        $url = trim($pasted);
        if (preg_match('/<iframe\b[^>]*?\ssrc\s*=\s*(["\'])(.*?)\1/is', $url, $match) === 1) {
            $url = trim(html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5));
        }
        if (preg_match('#\Ahttps://(?:(?:www|maps)\.)?google\.(?:com|[a-z]{2}|com?\.[a-z]{2})(/maps[^\s"\'<>\\\\]*)\z#i', $url, $match) !== 1) {
            return null;
        }
        $isEmbed = preg_match('#\A/maps(?:/d(?:/u/\d+)?)?/embed(?:/v1/[a-z]+)?\?.#i', $match[1]) === 1
            || preg_match('#\A/maps/?\?(?:[^\#]*&)?output=embed(?:[&\#]|\z)#i', $match[1]) === 1;

        return $isEmbed ? 'https://www.google.com'.$match[1] : null;
    }

    public static function open(string $embed, ?string $address = null): ?string
    {
        $query = [];
        parse_str((string) parse_url($embed, PHP_URL_QUERY), $query);

        $text = is_string($query['q'] ?? null) ? trim($query['q']) : '';
        if ($text === '' && $address !== null) {
            $text = trim($address);
        }
        if ($text === '' && is_string($query['pb'] ?? null)
            && preg_match('/!2d(-?\d{1,3}(?:\.\d+)?)!3d(-?\d{1,2}(?:\.\d+)?)/', $query['pb'], $centre) === 1) {
            $text = $centre[2].','.$centre[1];
        }

        return $text === '' ? null : self::SEARCH.rawurlencode($text);
    }

    /**
     * A suffix that keeps a map block's heading id unique when one page holds the same block twice:
     * '' for the first, '-2', '-3'… after it. Counted on the request, so nothing outlives it.
     */
    public static function seq(): string
    {
        $taken = Cast::int(request()->attributes->get('sf_map_headings', 0)) + 1;
        request()->attributes->set('sf_map_headings', $taken);

        return $taken === 1 ? '' : '-'.$taken;
    }
}
