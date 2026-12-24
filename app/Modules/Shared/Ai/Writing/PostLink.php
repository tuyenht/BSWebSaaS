<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

use App\Modules\Shared\Support\SafeLink;

/** A web address with the words shown for it: a source the customer gave, or one listed in the post. Holds values only. */
final readonly class PostLink
{
    public function __construct(public string $url, public string $title = '') {}

    /** @return array{title: string, url: string} */
    public function toStorage(): array
    {
        return ['title' => $this->title, 'url' => $this->url];
    }

    /** @throws PostStorageException */
    public static function fromStorage(mixed $value): self
    {
        $fields = StoredValue::fields($value, 'a link', ['title', 'url']);

        return new self(StoredValue::text($fields['url'], 'a link'), StoredValue::text($fields['title'], 'a link'));
    }

    /**
     * What two spellings of one address share, null when the text is no web address (http or https, a host,
     * no user name or password): the scheme and host in lower case, the scheme's own port, an empty path
     * and the part after `#` dropped, letters outside ASCII and lower-case escapes written as upper-case
     * escapes. Two schemes, paths or queries are two addresses.
     */
    public static function key(string $url): ?string
    {
        $ascii = preg_replace_callback('/[^\x00-\x7F]+/', static fn (array $m): string => rawurlencode($m[0]), self::asciiHost(trim($url)));
        if (! is_string($ascii) || SafeLink::web($ascii) === null) {
            return null;
        }
        $parts = parse_url($ascii);
        if (! is_array($parts) || isset($parts['user']) || isset($parts['pass']) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? null;
        $key = $scheme.'://'.rtrim(strtolower($parts['host']), '.')
            .($port !== null && $port !== ($scheme === 'https' ? 443 : 80) ? ':'.$port : '')
            .($parts['path'] ?? '/')
            .(isset($parts['query']) ? '?'.$parts['query'] : '');

        return (string) preg_replace_callback('/%[0-9a-f]{2}/i', static fn (array $m): string => strtoupper($m[0]), $key);
    }

    /** The address with a host of other letters («nướcsạch.vn») in its ASCII form. */
    private static function asciiHost(string $url): string
    {
        if (preg_match('~\A(https?://)([^/?#:@\s]*[^\x00-\x7F][^/?#:@\s]*)(.*)\z~isu', $url, $m) !== 1) {
            return $url;
        }
        $host = idn_to_ascii($m[2], IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);

        return is_string($host) ? $m[1].$host.$m[3] : $url;
    }
}
