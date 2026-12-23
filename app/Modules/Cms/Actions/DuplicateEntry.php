<?php

namespace App\Modules\Cms\Actions;

use App\Modules\Cms\Enums\PageKind;
use App\Modules\Cms\Exceptions\EntryCapReachedException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\EntryCap;
use App\Modules\Cms\Support\EntryCategoryWriter;
use App\Modules\Cms\Support\EntryCover;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Support\MediaRefs;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\Slugger;
use App\Modules\Theme\Rendering\TemplateCatalog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Duplicates an entry as a fresh DRAFT (design §3a "Nhân bản"). The copy is a single node —
 * parent_id is cleared so it never lands under the original's parent — with every translation
 * copied (title suffixed " (bản sao)", slug suffixed to stay unique per locale) and the same
 * categories. No route is created: a draft has no public URL until PublishEntry runs. Requires
 * the `create` ability, the original's category inside the actor's category limits (a limited
 * member copies no page), and a source that is not in the Trash (trashed content stays there until
 * it is restored — a copy would bring it back as a live draft) and room under the plan's cap on pages
 * and posts (EntryCap: the free trial's); the whole copy runs in one
 * transaction so a half-copied entry can never surface. Block image usage (mediables) is the caller's concern — reconcile the returned copy
 * exactly as the editor does on save (EntryBlockMediaReconciler). Returns the new draft for a
 * redirect-to-edit.
 */
final class DuplicateEntry
{
    public function handle(Entry $entry, User $actor): Entry
    {
        if (! Gate::forUser($actor)->allows('create', Entry::class)) {
            throw new AuthorizationException(__('entries.err_create_forbidden'));
        }

        if ($entry->trashed()) {
            throw new AuthorizationException(__('entries.err_duplicate_trashed'));
        }

        // The copy is filed where the original is: a member limited to some categories copies only
        // what they could have written there themselves.
        $response = Gate::forUser($actor)->inspect('fileUnder', [Entry::class, $entry->type, $entry->type === 'post' ? $entry->primaryCategory()?->id : null]);
        if ($response->denied()) {
            throw new AuthorizationException($response->message());
        }

        /** @var Entry $copy */
        $copy = DB::transaction(function () use ($entry, $actor): Entry {
            // the plan's cap on pages and posts (the free trial's), under its lock: a copy is a new entry
            $full = app(EntryCap::class)->refusal($entry->type, $entry->page_kind);
            if ($full !== null) {
                throw new EntryCapReachedException($full);
            }
            // the same picture, named by its row (a glyph or an outside address stays in the meta)
            [$coverId, $meta] = EntryCover::stored($entry->cover_media_id, Cast::arr($entry->meta), true);
            $copy = Entry::query()->create([
                'type' => $entry->type,
                'status' => 'draft',
                'author_id' => $actor->id,
                'parent_id' => null,
                // A layout the theme no longer lists for this kind of page is not carried over.
                'template_override' => $this->ownLayout($entry),
                // a copy of a page is the same kind of page (and so draws the same layout); never the home page
                'page_kind' => $entry->page_kind === PageKind::Home ? null : $entry->page_kind,
                'cover_media_id' => $coverId,
                'meta' => $meta,
            ]);

            // the share pictures kept are files of this website, read FOR KEY SHARE: a purge meanwhile
            // waits for the copy and then clears it too, instead of the copy failing on the same-site key
            $translations = $entry->translations()->get();
            $shareIds = array_values(array_unique(array_filter($translations->map(fn (EntryTranslation $t): ?int => MediaRefs::id($t->og_image_id))->all())));
            $kept = $shareIds === [] ? [] : array_map(MediaRefs::id(...), Media::withTrashed()->whereIn('id', $shareIds)->lock('for key share')->pluck('id')->all());

            foreach ($translations as $translation) {
                $copy->translations()->create([
                    'locale' => $translation->locale,
                    // The copy is marked in the copied translation's own language.
                    'title' => __('entries.copy_title', ['title' => $translation->title], $translation->locale),
                    'slug' => $this->uniqueSlug($translation->slug, $translation->locale),
                    'status' => 'draft',
                    'body' => $translation->body,
                    'excerpt' => $translation->excerpt,
                    'seo_title' => $translation->seo_title,
                    'seo_description' => $translation->seo_description,
                    'og_image_id' => in_array(MediaRefs::id($translation->og_image_id), $kept, true) ? MediaRefs::id($translation->og_image_id) : null,
                    'author_name' => $translation->author_name,
                    'cover_alt' => $translation->cover_alt,
                    'focus_keyword' => $translation->focus_keyword,
                ]);
            }

            // Same categories (order = pivot position; index 0 drives a post's URL prefix) and the
            // same facet terms at their own positions. A limited member's copy keeps only the
            // categories inside their limits: adding one outside them is not theirs to do, even by
            // copying (the primary one was checked above).
            $categoryIds = [];
            $scopes = app(CategoryScopes::class);
            foreach ($entry->taxonomies()->get() as $taxonomy) {
                $pivot = $taxonomy->getRelation('pivot');
                $position = $pivot instanceof Pivot ? Cast::int($pivot->getAttribute('position')) : 0;
                if ($position >= Entry::FACET_POSITION_BASE) {
                    $copy->taxonomies()->attach($taxonomy->id, ['position' => $position, 'site_id' => $copy->site_id]);
                } elseif ($categoryIds === [] || $scopes->coversId($actor, $taxonomy->id)) {
                    $categoryIds[] = $taxonomy->id;
                }
            }
            if ($categoryIds !== []) {
                app(EntryCategoryWriter::class)->assign($copy, $categoryIds, $actor);
            }

            return $copy;
        });

        return $copy;
    }

    /** The original's own layout (or a post's own variant) when the theme still lists it for this kind of page, else none. */
    private function ownLayout(Entry $entry): ?string
    {
        $layout = $entry->template_override;

        return $layout !== null && TemplateCatalog::fitsEntry($layout, $entry->type) ? $layout : null;
    }

    /** Appends a suffix until the slug is free for this locale (site-scoped by RLS). */
    private function uniqueSlug(string $slug, string $locale): string
    {
        // The marker reads in the translation's language (any script, through Slugger); "copy" when
        // the word leaves nothing usable.
        $marker = Slugger::make(__('entries.copy_slug', [], $locale), $locale) ?: 'copy';
        $base = $slug === '' ? $marker : $slug.'-'.$marker;

        return Slugger::free(
            $base,
            fn (string $b): array => Slugger::takenAmong(EntryTranslation::query()->where('locale', $locale), 'slug', $b),
        );
    }
}
