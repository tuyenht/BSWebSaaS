<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\Entry;
use App\Modules\Media\Models\Media;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Theme\Components\BlockReference;
use App\Modules\Theme\Components\ButtonLink;
use App\Modules\Theme\Components\ComponentRegistry;
use App\Modules\Theme\Components\SchemaImages;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * What «Sao chép khối» and the copy of a block's look keep: one block (in its stored form, with the name
 * it was copied under) and one look, each on the server's cache under the member and the website the
 * server knows (never anything the browser sends), for 24 hours, one of each per member and website.
 * Nothing is kept in the browser: a shared computer keeps no unsaved content. A cache that cannot be read
 * is the same as nothing copied.
 *
 * pastable() takes a copied block back for this website as it is now: a picture, a video, a page or a
 * file a button names that is no longer the website's is left out (and counted), a shared block that is
 * not the website's any more refuses the paste. What a save checks besides is the caller's (the editor's
 * own save rule).
 */
final readonly class BuilderClipboard
{
    public const string BLOCK = 'builder-clip';

    public const string LOOK = 'builder-style-clip';

    public const int HOURS = 24;

    /** The look a block's «Trình bày» panel sets, as the board's style copy takes it (its eleven settings and the photo). */
    public const array LOOK_KEYS = ['scheme', 'bg', 'bg_image', 'overlay', 'spacing_top', 'spacing_bottom', 'width', 'align', 'corner', 'shadow', 'hide_on', 'motion'];

    public function __construct(private CurrentSite $site, private ComponentRegistry $registry) {}

    /** The cache key of $kind for the member signed in on the current website, or null without either. */
    public function key(string $kind): ?string
    {
        $user = auth()->id();
        if (! $this->site->hasId() || $user === null) {
            return null;
        }

        return $kind.':'.Cast::int($this->site->id()).':'.Cast::int($user);
    }

    /**
     * Keep a block (as stored) under the name it was copied as.
     *
     * @param  array{type: string, props: array<string, mixed>}  $block
     */
    public function putBlock(array $block, string $name): bool
    {
        return $this->put(self::BLOCK, ['name' => $name, 'block' => $block]);
    }

    /**
     * The block copied, with its name, or null (nothing copied, past 24 hours, not readable).
     *
     * @return array{name: string, block: array{type: string, props: array<string, mixed>}}|null
     */
    public function block(): ?array
    {
        $kept = $this->get(self::BLOCK);
        $block = is_array($kept) ? ($kept['block'] ?? null) : null;
        if (! is_array($block) || ! is_string($block['type'] ?? null) || ! is_array($block['props'] ?? null) || ! is_string($kept['name'] ?? null)) {
            return null;
        }

        /** @var array<string, mixed> $props a stored block's props, keyed by name */
        $props = $block['props'];

        return ['name' => $kept['name'], 'block' => ['type' => $block['type'], 'props' => $props]];
    }

    /** @param array<string, mixed> $look */
    public function putLook(array $look): bool
    {
        return $this->put(self::LOOK, $look);
    }

    /**
     * The look copied: only the look settings in it, or null when nothing is copied.
     *
     * @return array<string, mixed>|null
     */
    public function look(): ?array
    {
        $kept = $this->get(self::LOOK);

        return is_array($kept) ? array_intersect_key($kept, array_flip(self::LOOK_KEYS)) : null;
    }

    /**
     * A copied block as it may go into this website now, and how many of the things it named were left
     * out; null with the reason when it cannot go in at all (a kind no page holds, a shared block that is
     * not the website's).
     *
     * @param  array{type: string, props: array<string, mixed>}  $block
     * @return array{block: array{type: string, props: array<string, mixed>}|null, dropped: int, why: string|null}
     */
    public function pastable(array $block): array
    {
        $type = $block['type'];
        if (! $this->registry->has($type) || $this->registry->slotOnly($type)) {
            return ['block' => null, 'dropped' => 0, 'why' => Cast::string(__('entries.err_block_unsupported', ['type' => $type]))];
        }
        if (BlockReference::is($block)) {
            $ulid = BlockReference::ulid($block);
            $here = $ulid !== null && ContentBlock::query()->where('ulid', $ulid)->exists();

            return $here
                ? ['block' => ['type' => $type, 'props' => [BlockReference::PROP => $ulid]], 'dropped' => 0, 'why' => null]
                : ['block' => null, 'dropped' => 0, 'why' => Cast::string(__('entries.pb.paste_ref_gone'))];
        }

        $schema = $this->registry->schemaFor($type);
        $props = $block['props'];
        $dropped = 0;

        // pictures and videos: the website's own, not in the Trash
        $ids = SchemaImages::ids($props, $schema);
        if ($ids !== []) {
            $live = array_values(array_map(static fn (mixed $id): int => Cast::int($id), Media::query()->whereIn('id', $ids)->pluck('id')->all()));
            $dropped += count($ids) - count($live);
            $props = SchemaImages::retain($props, $schema, $live);
            if (($props['bg'] ?? null) === 'image' && ($props['bg_image'] ?? null) === null) {
                $props['bg'] = isset($props['scheme']) ? 'scheme' : 'none';
            }
        }

        // the pages and files the buttons name: the website's own (its Trash counts, as a save keeps them)
        $refs = ButtonLink::refs($props, $schema);
        if ($refs['pages'] !== [] || $refs['files'] !== [] || $refs['media'] !== []) {
            $pages = $refs['pages'] === [] ? [] : array_map(strtoupper(...), array_map(Cast::string(...), Entry::withTrashed()->whereIn('ulid', $refs['pages'])->pluck('ulid')->all()));
            $files = [];
            $media = [];
            if ($refs['files'] !== [] || $refs['media'] !== []) {
                $found = Media::withTrashed()->whereIn('mime', ButtonLink::DOCUMENT_MIMES)
                    ->where(function (Builder $query) use ($refs): void {
                        $query->whereIn('storage_key', $refs['files'])->orWhereIn('ulid', $refs['media']);
                    })
                    ->get(['ulid', 'storage_key']);
                $files = $found->map(static fn (Media $row): string => $row->storage_key)->all();
                $media = $found->map(static fn (Media $row): string => strtoupper($row->ulid))->all();
            }
            $props = ButtonLink::walk($props, $schema, static function (array $do) use ($pages, $files, $media, &$dropped): array {
                $kind = $do['k'] ?? null;
                $page = $do['page'] ?? null;
                $file = $kind === 'file' ? ButtonLink::fileRef($do) : null;
                $gone = ($kind === 'page' && is_string($page) && $page !== '' && ! in_array(strtoupper($page), $pages, true))
                    || (isset($file['media']) && ! in_array($file['media'], $media, true))
                    || (isset($file['file']) && ! in_array($file['file'], $files, true));
                if ($gone) {
                    $dropped++;

                    return ['k' => 'page'];
                }

                return $do;
            });
        }

        /** @var array<string, mixed> $props the walks keep the props' own keys */
        return ['block' => ['type' => $type, 'props' => $props], 'dropped' => $dropped, 'why' => null];
    }

    /** @param array<array-key, mixed> $value */
    private function put(string $kind, array $value): bool
    {
        $key = $this->key($kind);
        if ($key === null) {
            return false;
        }
        try {
            return Cache::put($key, $value, now()->addHours(self::HOURS));
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    private function get(string $kind): mixed
    {
        $key = $this->key($kind);
        if ($key === null) {
            return null;
        }
        try {
            return Cache::get($key);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
