<?php

declare(strict_types=1);

namespace App\Modules\Import\WordPress;

use App\Modules\Import\Support\SourceAddress;

/**
 * A picture address in a WordPress text. WordPress writes the address of a smaller copy (`name-1024x683.jpg`);
 * `candidates` are what to fetch, best first: the original, then the address as written (a real name may
 * end like a size). `key` is one for every size of one picture (see SourceAddress).
 */
final readonly class WpPicture
{
    private const string EXTENSION = '(?=\.(?:jpe?g|png|gif|webp|avif)\z)';

    /** @param list<string> $candidates */
    private function __construct(
        public array $candidates,
        public string $key,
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
        $path = substr($address, 0, $cut);
        $original = (string) preg_replace('~-\d{1,5}x\d{1,5}'.self::EXTENSION.'~i', '', $path);
        $plain = (string) preg_replace('~-scaled'.self::EXTENSION.'~i', '', $original);
        // of a picture file, the query only says which copy to draw
        $isFile = preg_match('~\.(?:jpe?g|png|gif|webp|avif)\z~i', $path) === 1;
        $key = SourceAddress::of($isFile ? $plain : $address);
        if ($key === null) {
            return null;
        }
        $full = $original.substr($address, $cut);

        return new self($full === $address ? [$address] : [$full, $address], $key->key);
    }
}
