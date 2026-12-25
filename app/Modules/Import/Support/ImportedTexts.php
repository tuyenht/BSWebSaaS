<?php

declare(strict_types=1);

namespace App\Modules\Import\Support;

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Support\EntryPassages;
use App\Modules\Cms\Support\EntryProseBody;
use App\Modules\Identity\Models\User;
use App\Modules\Import\Models\ImportItem;
use App\Modules\Shared\Support\Cast;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * The texts that stand here now for items imported from an old website, for a person who may see them. The same
 * number of reads whatever the number of items. Read only, inside the website's context. Holds no state.
 *
 * @phpstan-type Blocks list<array{type: string, props: array<string, mixed>}>
 * @phpstan-type Standing array{entry: string, blocks: Blocks, hash: string|null}|array{trash: true}
 */
final readonly class ImportedTexts
{
    public function __construct(private EntryPassages $passages) {}

    /**
     * An item is left out when it was not imported in that language, when its page, post or language is gone, and
     * when $person may not see it: the answer does not say which. One in the Trash is told as such to who may see it.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, array{locale: string, key: string}>  $wanted  key: that of a SourceAddress
     * @return array<TKey, Standing>
     */
    public function standing(User $person, string $kind, array $wanted): array
    {
        if ($wanted === []) {
            return [];
        }
        $items = [];
        $found = ImportItem::query()->where('item_kind', $kind)->where('status', 'created')->whereNotNull('entry_id')
            ->whereIn('locale', array_values(array_unique(array_column($wanted, 'locale'))))
            ->whereIn('source_key', array_map(ImportLedger::bytes(...), array_values(array_unique(array_column($wanted, 'key')))))
            ->select(['entry_id', 'locale'])->selectRaw("encode(source_key, 'hex') as key_hex, encode(source_text_hash, 'hex') as text_hex")->get();
        foreach ($found as $item) {
            $items[$item->locale.' '.Cast::string($item->getAttribute('key_hex'))] = $item;
        }
        $items = array_filter(array_map(static fn (array $one): ?ImportItem => $items[$one['locale'].' '.$one['key']] ?? null, $wanted));
        if ($items === []) {
            return [];
        }

        $ids = array_values(array_unique(array_map(static fn (ImportItem $item): int => (int) $item->entry_id, $items)));
        $entries = Entry::withTrashed()->whereIn('id', $ids)->get(['id', 'site_id', 'ulid', 'type', 'status', 'author_id', 'deleted_at'])
            ->filter(static fn (Entry $entry): bool => Gate::forUser($person)->allows('view', $entry))->keyBy('id');
        $texts = [];
        $rows = EntryTranslation::query()->where(static function (Builder $any) use ($items): void {
            foreach ($items as $item) {
                $any->orWhere(static fn (Builder $one): Builder => $one->where('entry_id', $item->entry_id)->where('locale', $item->locale));
            }
        })->get(['id', 'site_id', 'entry_id', 'locale', 'body']);
        foreach ($rows as $row) {
            $texts[$row->entry_id.' '.$row->locale] = $row;
        }

        $standing = [];
        foreach ($items as $place => $item) {
            $entry = $entries->get((int) $item->entry_id);
            $text = $texts[$item->entry_id.' '.$item->locale] ?? null;
            if ($entry === null) {
                continue;
            }
            if ($entry->deleted_at !== null) {
                $standing[$place] = ['trash' => true];
            } elseif ($text !== null) {
                /** @var Blocks $blocks a stored body is checked when it is saved */
                $blocks = is_array($text->body['blocks'] ?? null) ? array_values($text->body['blocks']) : [];
                $standing[$place] = [
                    'entry' => (string) $entry->ulid,
                    'blocks' => $blocks,
                    'hash' => Cast::stringOrNull($item->getAttribute('text_hex')),
                ];
            }
        }

        return $standing;
    }

    /**
     * What a visitor reads of a stored body, as one HTML text: a written body as it is; of a page layout, and
     * of a written body under a page band, the text of each block. The title in the band is left out: it
     * stands for the page's own, which is no part of the text. No query.
     *
     * @param  Blocks  $blocks
     */
    public function html(array $blocks): string
    {
        $written = EntryProseBody::held($blocks);
        if ($written !== null && $written['head'] === null) {
            return $written['html'];
        }
        if (($blocks[0]['type'] ?? null) === EntryProseBody::HEAD_TYPE) {
            unset($blocks[0]['props']['title']);
        }
        $html = '';
        foreach ($this->passages->layout($blocks) as $passage) {
            $tag = $passage->level > 0 ? 'h'.min($passage->level, 6) : 'p';
            $html .= $passage->markup !== '' ? '<div>'.$passage->markup.'</div>' : "<{$tag}>".nl2br(e($passage->text), false)."</{$tag}>";
        }

        return $html;
    }
}
