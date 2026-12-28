<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

use App\Modules\Mcp\Exceptions\ToolRefused;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\StringEncrypter;

/**
 * Where the next page of a list begins, as an application carries it: the row's number, encrypted together with
 * the list and the website it was made for. One changed on the way, or of another list or website, is refused.
 */
final readonly class PageCursor
{
    /** The longest one taken; ours are about 250 characters. */
    public const int MAX_LENGTH = 1000;

    public function __construct(private StringEncrypter $encrypter) {}

    public function write(string $list, int $siteId, int $after): string
    {
        return $this->encrypter->encryptString("mcp-cursor|{$list}|{$siteId}|{$after}");
    }

    /** @throws ToolRefused */
    public function read(string $cursor, string $list, int $siteId): int
    {
        try {
            $held = explode('|', $this->encrypter->decryptString($cursor));
        } catch (DecryptException) {
            throw ToolRefused::fields(['cursor']);
        }

        return count($held) === 4 && array_slice($held, 0, 3) === ['mcp-cursor', $list, (string) $siteId]
            ? (int) $held[3]
            : throw ToolRefused::fields(['cursor']);
    }
}
