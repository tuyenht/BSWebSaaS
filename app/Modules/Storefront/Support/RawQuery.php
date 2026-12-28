<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support;

use App\Modules\Shared\Support\Cast;
use Illuminate\Http\Request;

/**
 * An address's query string as the visitor sent it. A shared cache keeps one copy per spelling, while the
 * framework's own readings tidy the string first (`?=1` and `?&&` come out empty), so whatever decides on
 * sharing looks here.
 */
final class RawQuery
{
    public static function of(Request $request): string
    {
        return Cast::string($request->server('QUERY_STRING'));
    }

    /** @return list<string> the pairs in their order, empty ones too */
    public static function pairs(Request $request): array
    {
        $query = self::of($request);

        return $query === '' ? [] : explode('&', $query);
    }

    /**
     * $target, an address of this website, with what the visitor's own address asked behind it, letter for letter:
     * a link in an advert or a newsletter still says where the visitor came from after a redirect. What $target asks
     * itself stands, and so does its anchor; the keys of $except are left behind.
     *
     * @param  list<string>  $except
     */
    public static function carriedTo(Request $request, string $target, array $except = []): string
    {
        [$address, $anchor] = [...explode('#', $target, 2), ''];
        $own = explode('?', $address, 2)[1] ?? '';
        $taken = [...$except, ...array_map(self::key(...), $own === '' ? [] : explode('&', $own))];
        $kept = array_filter(self::pairs($request), static fn (string $pair): bool => $pair !== '' && ! in_array(self::key($pair), $taken, true));
        if ($kept === []) {
            return $target;
        }

        return rtrim($address, '?&').($own === '' ? '?' : '&').implode('&', $kept).($anchor === '' ? '' : '#'.$anchor);
    }

    /** The name a pair is read under: `a%5B%5D=1` and `a[0]=2` are both `a`. */
    private static function key(string $pair): string
    {
        return explode('[', urldecode(explode('=', $pair, 2)[0]), 2)[0];
    }

    /**
     * Whether the address names keys of $known only, each spelled plainly and at most once.
     *
     * @param  list<string>  $known
     */
    public static function holdsOnly(Request $request, array $known): bool
    {
        $keys = array_map(static fn (string $pair): string => explode('=', $pair, 2)[0], self::pairs($request));

        return array_diff($keys, $known) === []
            && count(array_unique($keys)) === count($keys)
            // keys the string does not show (none was handed over): no telling which address this is
            && array_diff(array_map(strval(...), array_keys($request->query->all())), $keys) === [];
    }
}
