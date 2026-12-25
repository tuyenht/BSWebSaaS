<?php

declare(strict_types=1);

namespace App\Modules\Import\WordPress;

use App\Modules\Import\Support\OldHtml;
use App\Modules\Import\Support\OldHtmlLimit;
use App\Modules\Import\Support\TextKeys;
use App\Modules\Shared\Support\Cast;

/**
 * The pictures of some items of a WordPress website, each address once in the order of the items: those of the
 * texts as WpHtml leaves them, and the covers. An address stands here as the old website wrote it, never to be
 * shown, and made whole (WpPicture::whole) to be fetched. MAX addresses are looked at, whatever they are; `more`
 * says how many others there are.
 *
 * @phpstan-type Found array{id: int, address: string, whole: string, picture: WpPicture, bare: bool}
 */
final readonly class WpPictures
{
    /** The most different addresses looked at: 20 for each of the most items of one reading. */
    public const int MAX = 500;

    /**
     * @param  list<Found>  $found  id: the first item it stands in; bare: it stands in a text without a description
     * @param  list<array{id: int, address: string}>  $unreadable  no address of a file: from the folder of its page, or written into the text (data:)
     * @param  list<int>  $textNotRead  ids of the items whose text passes a limit of OldHtml
     */
    private function __construct(public array $found, public array $unreadable, public array $textNotRead, public int $more) {}

    /** @param  list<WpItem>  $items */
    public static function of(array $items, SourceHost $host): self
    {
        $keys = new TextKeys;
        $found = $bares = $unreadable = $textNotRead = $more = [];
        $note = static function (WpItem $item, string $address, bool $bare) use ($host, $keys, &$found, &$bares, &$unreadable, &$more): void {
            $address = trim($address);
            if ($address === '') {
                return;
            }
            $whole = WpPicture::whole($address, $item->link, $host);
            $key = $keys->of($whole);
            if (isset($bares[$key])) {
                $bares[$key] = $bares[$key] || $bare;

                return;
            }
            if (count($bares) >= self::MAX) {
                $more[$key] = true;

                return;
            }
            $picture = WpPicture::of($whole);
            if ($picture === null) {
                $unreadable[] = ['id' => $item->id, 'address' => $address];
            } else {
                $found[$key] = ['id' => $item->id, 'address' => $address, 'whole' => $whole, 'picture' => $picture];
            }
            $bares[$key] = $bare;
        };

        foreach ($items as $item) {
            // the cover first: an item has one, and a text with too many pictures must not push it out
            $note($item, (string) $item->coverUrl, false);
            $html = WpHtml::of($item->html, [$host->name]);
            $body = $html->notRead ?? OldHtml::body($html->html);
            if ($body instanceof OldHtmlLimit) {
                $textNotRead[] = $item->id;

                continue;
            }
            foreach ($body->querySelectorAll('img[src]') as $image) {
                $note($item, Cast::string($image->getAttribute('src')), trim(Cast::string($image->getAttribute('alt'))) === '');
            }
        }

        $all = [];
        foreach ($found as $key => $one) {
            $all[] = [...$one, 'bare' => $bares[$key]];
        }

        return new self($all, $unreadable, $textNotRead, count($more));
    }
}
