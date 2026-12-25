<?php

declare(strict_types=1);

namespace App\Modules\Import\WordPress;

use App\Modules\Import\Support\SourceAddress;

/**
 * A picture address in a WordPress text. It is mostly that of a smaller copy, said in the name
 * (`name-1024x683.jpg`) or, by a service that resizes, in a parameter (`name.jpg?w=300`). `candidates` are what
 * to fetch, best first: the original; the name as written without such parameters (a real name may end like a
 * size); the address as written. Each has the key of its own address without the parameters, and the key to
 * remember a picture by is the one of the candidate that was fetched: `plate-600x1200.jpg` and
 * `plate-1200x2400.jpg` may be two sizes of `plate.jpg`, or two pictures of which no `plate.jpg` exists. `cut`
 * says that the address as written, then the last candidate, has parameters the others were asked without.
 */
final readonly class WpPicture
{
    private const string EXTENSION = '\.(?:jpe?g|png|gif|webp|avif)\z';

    /** Parameters that say how large or how fresh a copy of a picture file to give, never which picture. */
    private const string COPY = '/\A(?:w|h|width|height|size|resize|fit|crop|zoom|quality|strip|ssl|v|ver)\z/i';

    /** @param list<array{url: string, key: string}> $candidates */
    private function __construct(
        public array $candidates,
        public bool $cut,
    ) {}

    /**
     * The address of a picture as an old text or cover names it, with the scheme and host it leaves out: those of
     * the item it stands in ($link), or https and the host asked for when that link is not one of $host. Whoever
     * looks for a picture by such an address has to make it whole the same way. Only `/path` and `//host/path` are
     * made whole. Every other address comes back as it is, for of() to judge: one from the folder of its page
     * (`a.jpg`, `../a.jpg`), and one that begins with «/\», in which a browser reads another host.
     */
    public static function whole(string $written, string $link, SourceHost $host): string
    {
        $written = trim($written);
        if (! str_starts_with($written, '/') || str_starts_with($written, '/\\')) {
            return $written;
        }
        $of = [];
        if (SourceAddress::pathOn($link, [$host->name]) !== null) {
            // a host in letters outside ASCII is the one asked for: its name is given as SourceHost has it
            preg_match('~\A(https?)://((?:[a-z0-9._-]++(?=[:/?#]|\z))?)~i', $link, $of);
        }
        $scheme = strtolower($of[1] ?? 'https');
        $on = strtolower($of[2] ?? '') ?: $host->name;

        return $scheme.':'.(str_starts_with($written, '//') ? '' : '//'.$on).$written;
    }

    /** Null when it is not a full or protocol-relative http or https address. */
    public static function of(string $address): ?self
    {
        $address = trim(explode('#', $address)[0]);
        if (str_starts_with($address, '//')) {
            $address = 'https:'.$address;
        }
        if (SourceAddress::of($address) === null) {
            return null;
        }
        $cut = strcspn($address, '?');
        $original = preg_replace('~-\d{1,5}x\d{1,5}(?='.self::EXTENSION.')~i', '', substr($address, 0, $cut)).substr($address, $cut);
        $candidates = [];
        foreach ([self::address($original)?->url, self::address($address)?->url, $address] as $url) {
            $known = $url === null ? null : self::address($url);
            if ($known !== null) {
                $candidates[$url] = ['url' => $url, 'key' => $known->key];
            }
        }

        return $candidates === [] ? null : new self(array_values($candidates), self::address($address)?->url !== $address);
    }

    /** What a picture is remembered by: its address without the parameters that only choose a copy. */
    public static function address(string $url): ?SourceAddress
    {
        [$path, $query] = [...explode('?', explode('#', $url)[0], 2), ''];
        if ($query !== '' && preg_match('~'.self::EXTENSION.'~i', $path) === 1) {
            $query = implode('&', array_filter(
                explode('&', $query),
                static fn (string $pair): bool => preg_match(self::COPY, rawurldecode(explode('=', $pair)[0])) !== 1,
            ));
        }

        return SourceAddress::of($path.($query === '' ? '' : '?'.$query));
    }
}
