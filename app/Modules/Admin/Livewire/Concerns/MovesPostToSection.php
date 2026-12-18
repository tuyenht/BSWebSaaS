<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\Entries\PostCategoryChoices;
use App\Modules\Cms\Actions\MoveEntryToSection;
use App\Modules\Cms\Exceptions\EntryMoveRejectedException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\ContentSections;
use App\Modules\Workflow\Exceptions\InvalidTransitionException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Js;
use Illuminate\Validation\ValidationException;

/**
 * «Chuyển sang mục khác…» in the post editor's ⋮ (board 07): one saved post moves to another content
 * section, under a main category of it (MoveEntryToSection does the move and every check on the
 * stored post; the form's unsaved text is not part of it). What the dialog offers is read only when
 * it opens (moveChoices), so drawing the editor costs nothing more. A refusal is put under `move`,
 * in the plain sentence of its reason, for the dialog «Chưa chuyển được»; a move that went through
 * opens the post's editor again (its section is read from the stored post), saying where it went.
 */
trait MovesPostToSection
{
    /**
     * The sections a post may move to — the ones the move itself takes a post into (the website's post
     * sections it shows now) but its own — each with the categories it may be filed under there, by key,
     * and for a member limited to some categories only those inside their limits. Empty for a page or a
     * post not saved yet.
     *
     * @return list<array{key: string, label: string, categories: list<array{ulid: string, label: string, root: bool}>}>
     */
    public function moveChoices(): array
    {
        if ($this->ulid === null) {
            return [];
        }
        $entry = $this->resolveOrFail($this->ulid);
        $this->authorize('update', $entry);
        if ($entry->type !== 'post') {
            return [];
        }
        $legal = app(LegalDocumentSection::class);
        $posts = array_flip(app(ContentSections::class)->postSectionKeys());
        $user = $this->user();
        $scopes = app(CategoryScopes::class);
        // the same answers the move gives: MoveEntryToSection's target check, and fileUnder category by category
        $offered = static fn (string $key): bool => isset($posts[$key]) && ! $legal->hides($key);
        $inside = $scopes->isLimited($user) ? static fn (int $id): bool => $scopes->coversId($user, $id) : null;

        return $this->choices()->moveTargets(app(SectionResolver::class)->forEntry($entry)['key'] ?? null, $offered, $inside);
    }

    /**
     * Move the saved post to the section with key $section, filed under the category with key $category
     * as its main one (a key moveChoices gave; an id is never taken). Both are client-sent: the action
     * judges them against the website's own sections and categories, and the member's rights at the
     * post and at the target, under the post's row lock.
     */
    public function moveToSection(string $section, string $category): void
    {
        $this->resetErrorBag('move');
        if ($this->ulid === null) {
            $this->refuseMove(Cast::string(__('entries.move.err_not_post')));

            return;
        }
        $entry = Entry::withTrashed()->where('ulid', $this->ulid)->first();
        if ($entry === null) {
            $this->staleRow();

            return;
        }
        $this->authorize('update', $entry);

        $choices = $this->choices();
        $from = app(SectionResolver::class)->forEntry($entry)['key'] ?? null;
        if ($section === '' || mb_strlen($section) > 64) {
            $this->refuseMove(Cast::string(__('entries.move.err_section_unavailable')));

            return;
        }
        // a key of this website's post categories only: another website's key, or anything else, is never found
        $id = $choices->idOf($category);
        $target = $id !== null ? Taxonomy::query()->whereKey($id)->where('vocabulary', 'post_cat')->first() : null;
        if (! $target instanceof Taxonomy) {
            $this->refuseMove(Cast::string(__('entries.move.err_category_invalid')));

            return;
        }

        try {
            $moved = app(MoveEntryToSection::class)->handle($entry, $section, $target, $this->user(), $this->locale);
        } catch (EntryMoveRejectedException $e) {
            $this->refuseMove($this->moveRefusal($e, $choices, $from, $section));

            return;
        } catch (AuthorizationException $e) {
            $this->refuseMove($e->getMessage() !== '' ? $e->getMessage() : Cast::string(__('entries.move.err_forbidden')));

            return;
        } catch (InvalidTransitionException) {
            $this->refuseMove($this->moveRefusal(new EntryMoveRejectedException('target_forbidden'), $choices, $from, $section));

            return;
        } catch (ValidationException $e) {
            // a live post into the «Văn bản» section without a document's facts says which ones
            $this->refuseMove(Cast::string($e->validator->errors()->first() ?: __('entries.move.err_forbidden')));

            return;
        } catch (ModelNotFoundException) {
            $this->staleRow();

            return;
        }

        $label = $choices->sectionLabel($moved->section) ?? $moved->section;
        $words = [Cast::string(__('entries.move.done', [
            'section' => $label,
            'category' => $choices->isSectionRoot($moved->categoryId) ? $label : ($choices->name($moved->categoryId) ?? ''),
        ]))];
        if ($moved->routesMoved > 0) {
            $words[] = Cast::string(__('entries.move.done_address'));
        }
        if ($moved->submitted) {
            $words[] = Cast::string(__('entries.move.done_pending'));
        }
        $this->skipRender();
        $this->js('window.bsLeaveTo('.Js::encode($this->editUrl($entry)).', '.Js::encode(['text' => implode(' ', $words)]).')');
    }

    /** The sentence of a refused move, naming the section it is about where the reason does. */
    private function moveRefusal(EntryMoveRejectedException $refused, PostCategoryChoices $choices, ?string $from, string $to): string
    {
        return Cast::string(match ($refused->reason) {
            'source_governed' => __('entries.move.err_source_governed', ['section' => $choices->sectionLabel($from) ?? $this->listLabel]),
            'target_forbidden' => __('entries.move.err_target_forbidden', ['section' => $choices->sectionLabel($to) ?? $to]),
            'path_taken' => __('entries.move.err_path_taken', ['path' => $refused->path]),
            'section_unavailable', 'category_invalid', 'not_post', 'trashed', 'approved_later', 'change_open' => __('entries.move.err_'.$refused->reason),
            default => __('entries.move.err_forbidden'),
        });
    }

    /** A refused move: its sentence under `move`, for the dialog «Chưa chuyển được»; nothing changed. */
    private function refuseMove(string $why): void
    {
        $this->addError('move', $why);
    }
}
