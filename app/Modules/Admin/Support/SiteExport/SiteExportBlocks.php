<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\SiteExport;

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Support\BlockLayoutTranslation;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Services\MediaUrlResolver;
use App\Modules\Shared\Support\Cast;
use App\Modules\Theme\Components\BlockLists;
use App\Modules\Theme\Components\ButtonLink;
use App\Modules\Theme\Components\ComponentRegistry;
use App\Modules\Theme\Components\ItemFields;
use App\Modules\Theme\Components\SectionProps;
use App\Modules\Theme\Components\SectionText;

/**
 * The bodies of a chunk of texts as HTML for the export, block by block: every text of the block
 * (BlockLayoutTranslation::segments; formatted text as it is stored), then every address it holds: phone,
 * email, Zalo, map, video and what its buttons open. The numbers of its lists stand among them.
 *
 *  - The number of a list's item after the item's own name: a stat as the page prints it (its unit, the years
 *    since a start year), a price as it is stored, none for 0, which a plan shows as no price. A block's own
 *    numbers are looks (how dark, how many).
 *  - An address is a link only when it starts with http, https, mailto or tel; anything else, `javascript:` and
 *    `data:` included, is written as plain text. The label its schema gives it stands before it.
 *  - A button that opens a page of the website names it by its slug, as the tables do; one that gives a file,
 *    by the file's address. One lookup of each for the whole chunk, none when no button does.
 *  - A block of a type that is not registered has no schema that says which of its values are words, so
 *    none is written: `unread` says one was met. Holds no state.
 *
 * @phpstan-type Address array{label: string, value: string, page: string, file: string}
 */
final readonly class SiteExportBlocks
{
    public function __construct(
        private BlockLayoutTranslation $layouts,
        private ComponentRegistry $registry,
        private MediaUrlResolver $urls,
    ) {}

    /**
     * In the website's context.
     *
     * @param  array<int, mixed>  $bodies  as stored (JSON), by the id of their row
     * @param  array<int, string>  $locales  the language of each
     * @return array{htmls: array<int, string>, unread: bool}
     */
    public function htmls(int $siteId, array $bodies, array $locales): array
    {
        $unread = false;
        $parts = [];
        foreach ($bodies as $id => $stored) {
            $body = is_string($stored) ? json_decode($stored, true) : null;
            $parts[$id] = $this->parts(is_array($body) ? $body : [], $unread);
        }
        $addresses = array_values(array_filter(array_merge([], ...array_values($parts)), is_array(...)));
        $pages = $this->pages($siteId, array_column($addresses, 'page'));
        $files = $this->files($siteId, array_column($addresses, 'file'));

        $htmls = [];
        foreach ($parts as $id => $list) {
            $htmls[$id] = '';
            foreach ($list as $part) {
                $htmls[$id] .= is_string($part) ? $part : self::line($part['label'], match (true) {
                    $part['page'] !== '' => $pages[$part['page']][$locales[$id] ?? ''] ?? $pages[$part['page']][''] ?? '',
                    $part['file'] !== '' => $files[$part['file']] ?? '',
                    default => $part['value'],
                });
            }
        }

        return ['htmls' => $htmls, 'unread' => $unread];
    }

    /**
     * @param  array<array-key, mixed>  $body
     * @return list<string|Address>
     */
    private function parts(array $body, bool &$unread): array
    {
        $parts = [];
        foreach (BlockLists::blocks(Cast::arr($body['blocks'] ?? null)) as $block) {
            if (! is_array($block)) {
                continue;
            }
            $type = $block['type'] ?? null;
            if (! is_string($type) || ! $this->registry->has($type)) {
                $unread = true;

                continue;
            }
            foreach ($this->layouts->segments(['blocks' => [$block]]) as $segment) {
                $parts[] = ($segment['type'] === 'html' ? $segment['text'] : '<p>'.nl2br(e($segment['text'])).'</p>')."\n";
            }
            array_push($parts, ...self::addresses(SectionText::dropReplaced($type, Cast::arr($block['props'] ?? null)), $this->registry->schemaFor($type)));
        }

        return $parts;
    }

    /**
     * Every `url` prop that is filled, in schema order, those of list items included, and the numbers of the items.
     *
     * @param  array<array-key, mixed>  $props
     * @param  array<array-key, mixed>  $schema
     * @return list<Address>
     */
    private static function addresses(array $props, array $schema, bool $item = false): array
    {
        $found = [];
        foreach ($schema as $prop => $spec) {
            if (! is_array($spec)) {
                continue;
            }
            if (($spec['type'] ?? null) === 'url') {
                $labelled = ButtonLink::labelProp($spec) ?? (isset($schema[$prop.'_label']) ? $prop.'_label' : null);
                $do = ButtonLink::labelProp($spec) === null ? null : ($props[$prop.ButtonLink::SUFFIX] ?? null);
                $label = $labelled === null ? '' : trim(Cast::string($props[$labelled] ?? null));
                $found[] = ['label' => $label, ...is_array($do) && $do !== [] ? self::opened($do) : self::plain(self::text($props, $prop))];

                continue;
            }
            if ($item && ($spec['type'] ?? null) === 'int') {
                $number = $props[$prop] ?? null;
                $shown = is_numeric($number) && ($prop !== 'price' || (float) $number > 0);
                $found[] = ['label' => self::text($props, 'name'), ...self::plain($shown ? (string) $number : '')];

                continue;
            }
            $of = $spec['of'] ?? null;
            if ($of === SectionProps::STAT_ITEM) {
                foreach (SectionProps::statEntries($props, (string) $prop, PHP_INT_MAX) as $stat) {
                    $found[] = ['label' => $stat['label'], ...self::plain($stat['number'].$stat['suffix'])];
                }

                continue;
            }
            if (($spec['type'] ?? null) !== 'list' || ! is_array($of) || isset($of['type'])) {
                continue;
            }
            foreach (Cast::arr($props[$prop] ?? null) as $entry) {
                if (is_array($entry)) {
                    array_push($found, ...self::addresses($entry, ItemFields::of($spec, $entry), true));
                }
            }
        }

        return $found;
    }

    /**
     * What a button does when pressed, as an address (ButtonLink's typed value).
     *
     * @param  array<array-key, mixed>  $do
     * @return array{value: string, page: string, file: string}
     */
    private static function opened(array $do): array
    {
        $phone = self::text($do, 'phone');
        $email = self::text($do, 'email');

        return match ($do['k'] ?? null) {
            'page' => ['value' => '', 'page' => strtoupper(self::text($do, 'page')), 'file' => ''],
            'file' => ['value' => '', 'page' => '', 'file' => strtoupper(self::text($do, 'media'))],
            'url' => self::plain(self::text($do, 'url')),
            'anchor' => self::plain(self::text($do, 'anchor') === '' ? '' : '#'.ltrim(self::text($do, 'anchor'), '#')),
            'tel' => self::plain(ButtonLink::tel($phone) ?? $phone),
            'zalo' => self::plain(ButtonLink::zalo($phone) ?? $phone),
            'mail' => self::plain(ButtonLink::mail($email, self::text($do, 'subject')) ?? $email),
            default => self::plain(''),
        };
    }

    /** @return array{value: string, page: string, file: string} */
    private static function plain(string $value): array
    {
        return ['value' => $value, 'page' => '', 'file' => ''];
    }

    /** @param  array<array-key, mixed>  $values */
    private static function text(array $values, int|string $key): string
    {
        return is_string($values[$key] ?? null) ? trim($values[$key]) : '';
    }

    /** One address on a line of its own, nothing for an empty one. */
    private static function line(string $label, string $address): string
    {
        if ($address === '') {
            return '';
        }
        $text = e($address);
        $opens = preg_match('~\A(?:https?://|mailto:|tel:)[^\s\p{C}]+\z~iu', $address) === 1;

        return '<p>'.($label === '' ? '' : e($label).': ').($opens ? '<a href="'.$text.'">'.$text.'</a>' : $text).'</p>'."\n";
    }

    /**
     * The slug of each entry by language, its first one under ''.
     *
     * @param  array<array-key, string>  $ulids
     * @return array<string, array<string, string>>
     */
    private function pages(int $siteId, array $ulids): array
    {
        $ulids = array_values(array_unique(array_filter($ulids)));
        $slugs = [];
        $rows = $ulids === [] ? [] : EntryTranslation::query()->where('entry_translations.site_id', $siteId)
            ->whereIn('entry_id', Entry::query()->where('site_id', $siteId)->whereIn('ulid', $ulids)->select('id'))
            ->join('entries', 'entries.id', '=', 'entry_translations.entry_id')
            ->orderBy('entry_translations.id')->toBase()->get(['entries.ulid', 'entry_translations.locale', 'entry_translations.slug']);
        foreach ($rows as $row) {
            $ulid = strtoupper(Cast::string($row->ulid));
            $slugs[$ulid][Cast::string($row->locale)] = Cast::string($row->slug);
            $slugs[$ulid][''] ??= Cast::string($row->slug);
        }

        return $slugs;
    }

    /**
     * @param  array<array-key, string>  $ulids
     * @return array<string, string> ulid => the file's address
     */
    private function files(int $siteId, array $ulids): array
    {
        $ulids = array_values(array_unique(array_filter($ulids)));
        $files = [];
        foreach ($ulids === [] ? [] : Media::withTrashed()->where('site_id', $siteId)->whereIn('ulid', $ulids)->toBase()->get(['ulid', 'storage_key']) as $row) {
            $files[strtoupper(Cast::string($row->ulid))] = $this->urls->fileUrl(Cast::string($row->storage_key));
        }

        return $files;
    }
}
