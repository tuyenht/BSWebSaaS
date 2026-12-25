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
