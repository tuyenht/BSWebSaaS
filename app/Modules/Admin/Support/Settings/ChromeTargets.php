<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\Entry;
use App\Modules\Forms\Models\Form;
use App\Modules\Media\Models\Media;
use App\Modules\Shared\Support\Cast;
use App\Modules\Theme\Chrome\Rows\ItemType;
use App\Modules\Theme\Chrome\Rows\RowOptions;
use App\Modules\Theme\Chrome\Rows\RowsFault;
use App\Modules\Theme\Chrome\Rows\RowsProblem;
use App\Modules\Theme\Components\ButtonLink;

/**
 * Whether what the rows point at is there on the current website: its shared blocks, forms, pages and posts,
 * pictures and documents, places and groups of links. RowsCheck has passed the rows already and leaves this
 * to the save. One query for each kind named, whatever the number of items, each under the website's scope:
 * what another website owns is as gone as what nobody does. An item the setting already holds to the letter
 * is not judged again, so a block deleted elsewhere never holds up a save about something else.
 *
 * @phpstan-type Ref array{kind: 'block'|'form'|'page'|'picture'|'document'|'branch'|'menu', code: string, at: string}
 */
final class ChromeTargets
{
    /** The pictures a strip draws. */
    private const string PICTURE = 'image/';

    /**
     * The items of a header or footer as RowsCheck gives it back, by their place in it (rows.0.cells.2.1).
     *
     * @param  array<array-key, mixed>  $value
     * @return array<string, array<array-key, mixed>>
     */
    public static function items(array $value): array
    {
        $cells = ['drawer.items' => Cast::arr($value['drawer'] ?? null)['items'] ?? null];
        foreach ([...self::rows($value), 'phone_row' => $value['phone_row'] ?? null] as $at => $row) {
            foreach (Cast::arr(Cast::arr($row)['cells'] ?? null) as $c => $cell) {
                $cells["{$at}.cells.{$c}"] = $cell;
            }
        }
        $items = [];
        foreach ($cells as $at => $cell) {
            foreach (Cast::arr($cell) as $i => $item) {
                $items["{$at}.{$i}"] = Cast::arr($item);
            }
        }

        return $items;
    }

    /**
     * What the items point at that is gone.
     *
     * @param  array<string, array<array-key, mixed>>  $items  as items() gives them
     * @param  array<array-key, array<array-key, mixed>>  $stored  the items the setting holds now
     * @param  list<string>  $groups  the codes of the groups of links there are
     * @param  list<string>  $places  the keys of the website's places
     * @return list<RowsProblem>
     */
    public function gone(array $items, array $stored, array $groups = [], array $places = []): array
    {
        $held = array_map(SetSiteChrome::fingerprint(...), $stored);
        $refs = [];
        foreach ($items as $at => $item) {
            if (! in_array(SetSiteChrome::fingerprint($item), $held, true)) {
                array_push($refs, ...self::refs($item, $at));
            }
        }
        $codes = static fn (string ...$kinds): array => array_values(array_unique(array_column(
            array_filter($refs, static fn (array $ref): bool => in_array($ref['kind'], $kinds, true)), 'code',
        )));

        $there = [
            'block' => self::there($codes('block'), static fn (array $ulids): array => ContentBlock::query()->whereIn('ulid', $ulids)->pluck('ulid')->all()),
            'form' => self::there($codes('form'), static fn (array $ulids): array => Form::query()->whereIn('ulid', $ulids)->pluck('ulid')->all()),
            'page' => self::there($codes('page'), static fn (array $ulids): array => Entry::query()->whereIn('type', ['page', 'post'])->whereIn('ulid', $ulids)->pluck('ulid')->all()),
            'branch' => [...RowOptions::BRANCH_PICKS, ...$places],
            'menu' => $groups,
            'picture' => [],
            'document' => [],
        ];
        $files = $codes('picture', 'document');
        foreach ($files === [] ? [] : Media::query()->whereIn('ulid', $files)->get(['ulid', 'mime']) as $file) {
            $mime = Cast::string($file->getAttribute('mime'));
            $ulid = strtoupper(Cast::string($file->getAttribute('ulid')));
            if (str_starts_with($mime, self::PICTURE)) {
                $there['picture'][] = $ulid;
            } elseif (in_array($mime, ButtonLink::DOCUMENT_MIMES, true)) {
                $there['document'][] = $ulid;
            }
        }

        $gone = [];
        foreach ($refs as $ref) {
            if (! in_array($ref['code'], $there[$ref['kind']], true)) {
                $gone[] = new RowsProblem(RowsFault::Gone, ltrim($ref['at'], '.'));
            }
        }

        return $gone;
    }

    /**
     * @param  list<string>  $ulids
     * @param  callable(list<string>): array<array-key, mixed>  $read
     * @return list<string>
     */
    private static function there(array $ulids, callable $read): array
    {
        return $ulids === [] ? [] : array_values(array_map(static fn (mixed $ulid): string => strtoupper(Cast::string($ulid)), $read($ulids)));
    }

    /**
     * @param  array<array-key, mixed>  $item
     * @return list<Ref>
     */
    private static function refs(array $item, string $at): array
    {
        $pick = Cast::string($item['pick'] ?? null);
        $type = ItemType::tryFrom(Cast::string($item['t'] ?? null));
        $refs = match ($pick === '' ? null : $type) {
            ItemType::Block => [['kind' => 'block', 'code' => strtoupper($pick), 'at' => "{$at}.pick"]],
            ItemType::Form => [['kind' => 'form', 'code' => strtoupper($pick), 'at' => "{$at}.pick"]],
            ItemType::Branch, ItemType::Map => [['kind' => 'branch', 'code' => $pick, 'at' => "{$at}.pick"]],
            ItemType::Menu => [['kind' => 'menu', 'code' => $pick, 'at' => "{$at}.pick"]],
            default => [],
        };
        foreach ($type === ItemType::Image ? Cast::strings($item['pics'] ?? null) : [] as $i => $picture) {
            $refs[] = ['kind' => 'picture', 'code' => strtoupper($picture), 'at' => "{$at}.pics.{$i}"];
        }
        $do = Cast::arr($item['do'] ?? null);
        if (($do['k'] ?? null) === 'page') {
            $refs[] = ['kind' => 'page', 'code' => strtoupper(Cast::string($do['page'] ?? null)), 'at' => "{$at}.do.page"];
        } elseif (($do['k'] ?? null) === 'file') {
            $refs[] = ['kind' => 'document', 'code' => strtoupper(Cast::string($do['media'] ?? null)), 'at' => "{$at}.do.media"];
        }

        return $refs;
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<string, mixed>
     */
    private static function rows(array $value): array
    {
        $rows = [];
        foreach (Cast::arr($value['rows'] ?? null) as $r => $row) {
            $rows["rows.{$r}"] = $row;
        }

        return $rows;
    }
}
