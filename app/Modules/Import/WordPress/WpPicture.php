<?php

declare(strict_types=1);

namespace App\Modules\Import\WordPress;

use App\Modules\Import\Support\SourceAddress;

/**
 * A picture address in a WordPress text. WordPress writes the address of a smaller copy (`name-1024x683.jpg`);
 * `candidates` are what to fetch, best first: the original, then the address as written (a real name may end
 * like a size). Each has the key of its own address (see SourceAddress), and the key to remember a picture by
 * is the one of the candidate that was fetched: `plate-600x1200.jpg` and `plate-1200x2400.jpg` may be two
 * sizes of `plate.jpg`, or two pictures of which no `plate.jpg` exists.
 */
final readonly class WpPicture
{
    private const string EXTENSION = '\.(?:jpe?g|png|gif|webp|avif)\z';

    /** Parameters that say how large or how fresh a copy of a picture file to give, never which picture. */
    private const string COPY = '/\A(?:w|h|width|height|size|resize|fit|crop|zoom|quality|strip|ssl|v|ver)\z/i';

    /** @param list<array{url: string, key: string}> $candidates */
    private function __construct(
        public array $candidates,
    ) {}

    /** Null when it is not a full or protocol-relative http or https address. */
    public static function of(string $address): ?self
    {
        $address = trim($address);
        if (str_starts_with($address, '//')) {
            $address = 'https:'.$address;
        }
        if (SourceAddress::of($address) === null) {
            return null;
        }
        $cut = strcspn($address, '?#');
        $original = preg_replace('~-\d{1,5}x\d{1,5}(?='.self::EXTENSION.')~i', '', substr($address, 0, $cut)).substr($address, $cut);
        $candidates = [];
        foreach (array_unique([$original, $address]) as $url) {
            $known = self::address($url);
            if ($known !== null) {
                $candidates[] = ['url' => $url, 'key' => $known->key];
            }
        }

        return $candidates === [] ? null : new self($candidates);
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
