<?php

declare(strict_types=1);

namespace App\Modules\Theme\Components;

use App\Modules\Shared\Support\Cast;

/**
 * The «Open in Google Maps» address beside an embedded map (partials.sf-map-load). It searches the
 * place the map shows: the embed's own `q` text when it has one (a `maps?q=…&output=embed` link), else
 * the block's address, else the centre of a Google `embed?pb=…` link (its `!2d<lng>!3d<lat>` pair).
 * Null when none of these is known: the page then shows no link rather than a wrong place.
 */
final class MapLink
{
    private const string SEARCH = 'https://www.google.com/maps/search/?api=1&query=';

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
