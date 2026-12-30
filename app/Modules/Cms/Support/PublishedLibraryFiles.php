<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Shared\Contracts\PublishedFiles;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * The files of the document library's posts (DocumentLibrary) that are published and not in the Trash. A
 * draft or a scheduled post holds none, nor does an official document, nor a post filed under another
 * section now. Whether the website's plan shows the section is not asked: the post is still published.
 *
 * Holds no state, so it is Octane-safe.
 */
final readonly class PublishedLibraryFiles implements PublishedFiles
{
    public function __construct(private CurrentSite $site) {}

    #[\Override]
    public function among(array $mediaIds): array
    {
        if ($mediaIds === [] || ! $this->site->hasId()) {
            return [];
        }
        $held = $this->attached()->whereIntegerInRaw('mb.media_id', $mediaIds)->distinct()->pluck('mb.media_id')->all();

        return array_values(array_map(Cast::int(...), $held));
    }

    #[\Override]
    public function exclude(EloquentBuilder $media): EloquentBuilder
    {
        return $this->site->hasId() ? $media->whereNotExists($this->ofRow($media)) : $media;
    }

    #[\Override]
    public function only(EloquentBuilder $media): EloquentBuilder
    {
        return $this->site->hasId() ? $media->whereExists($this->ofRow($media)) : $media->whereRaw('false');
    }

    /** @param  EloquentBuilder<*>  $media */
    private function ofRow(EloquentBuilder $media): Builder
    {
        return $this->attached()->whereColumn('mb.media_id', $media->qualifyColumn('id'))->selectRaw('1');
    }

    /** The attachments `mb` of the published library posts that hold a document's file. */
    private function attached(): Builder
    {
        [$held, $bindings] = LegalDocumentSection::held(DocumentLibrary::KEY);

        return DB::table('mediables as mb')
            ->join('entries as e', static fn (JoinClause $join) => $join->on('e.id', '=', 'mb.mediable_id')->on('e.site_id', '=', 'mb.site_id'))
            ->join('entry_taxonomies as et', static fn (JoinClause $join) => $join->on('et.entry_id', '=', 'e.id')->on('et.site_id', '=', 'e.site_id'))
            ->where('mb.site_id', $this->site->id())
            ->where('mb.mediable_type', 'entry')
            ->where('mb.collection', LegalDocumentFiles::COLLECTION)
            ->where('e.type', 'post')
            ->where('e.status', 'published')
            ->whereNull('e.deleted_at')
            ->where('et.position', 0)
            ->whereRaw("et.taxonomy_id = any ({$held})", $bindings);
    }
}
