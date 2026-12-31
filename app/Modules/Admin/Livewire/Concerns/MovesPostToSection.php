<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\Entries\PostCategoryChoices;
use App\Modules\Cms\Actions\MoveEntryToSection;
use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Exceptions\EntryMoveRejectedException;
use App\Modules\Cms\Exceptions\IncompleteLegalDocumentException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\PermalinkConfig;
use App\Modules\Workflow\Exceptions\InvalidTransitionException;
use App\Modules\Workflow\Services\WorkflowEngine;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Js;
use Illuminate\Validation\ValidationException;
use Throwable;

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
     * What the dialog offers, read from MoveEntryToSection itself so it offers only what the move takes.
     * When this member may not move this post anywhere (refusalFor), no targets but the reason key and
     * its sentence. Otherwise the sections the move takes this member's post into (sectionsFor: the
     * website's post sections it shows now, and where an approval workflow governs one, only with a
     * send-for-review move the member's role holds and none of the move's refusals there — one workflow
     * read per section) but its own, each
     * with the categories it may be filed under there, by key, and for a member limited to some
     * categories only those inside their limits. Nothing for a post not saved yet.
     *
     * When that leaves nothing, and a section with an approval workflow was left out only because the move
     * refuses this post there, `why` is that refusal's sentence, about the first such section in menu order
     * that has a category this member may choose (so no section or category is named that the dialog would
     * not list for them); null when there is none.
     *
     * An offer also carries the post's own section (from) and stored status, read once, for the dialog's lines.
     *
     * @return array{refused: ?string, why: ?string, from?: ?string, status?: string, targets: list<array{key: string, label: string, categories: list<array{ulid: string, label: string, root: bool}>}>}
     */
    public function moveChoices(): array
    {
        if ($this->ulid === null) {
            return ['refused' => null, 'why' => null, 'targets' => []];
        }
        $entry = $this->resolveOrFail($this->ulid);
        $this->authorize('update', $entry);
        $user = $this->user();
        $move = app(MoveEntryToSection::class);
        $from = app(SectionResolver::class)->forEntry($entry)['key'] ?? null;
        $refused = $move->refusalFor($entry, $user);
        if ($refused !== null) {
            return ['refused' => $refused, 'why' => $this->moveRefusal($refused, '', $this->choices(), $from, ''), 'targets' => []];
        }
        $scopes = app(CategoryScopes::class);
        // the same answers the move gives: its target check, and fileUnder category by category
        $sections = $move->sectionsFor($entry, $user, $this->locale);
        $inside = $scopes->isLimited($user) ? static fn (int $id): bool => $scopes->coversId($user, $id) : null;
        $among = fn (array $keys): array => $this->choices()->moveTargets($from, static fn (string $key): bool => in_array($key, $keys, true), $inside);
        $targets = $among($sections['open']);
        $why = null;
        if ($targets === [] && $sections['refusal'] !== null) {
            $first = $among($sections['refused'])[0]['key'] ?? null;
            $why = $first !== null ? $this->moveRefusal($sections['refusal'], '', $this->choices(), $from, $first) : null;
        }

        return ['refused' => null, 'why' => $why, 'from' => $from, 'status' => Cast::string($entry->status), 'targets' => $targets];
    }

    /**
     * What the open dialog draws, for the section picked (moveSection; the first on offer when it is none of them,
     * and moveCategory goes back to that section's first category when it is none of its): the sections to pick,
     * the picked one's categories, whether the post's address stays (both sections build addresses the same way),
     * and, when the picked section runs an approval workflow, what the move does to the post by its stored status
     * (public: sent for review and taken off the website · scheduled: its time dropped and sent for review ·
     * pending: sent for review again, by the new section's workflow · draft: sent for review · archived and the
     * retired private: left as they are, nothing sent).
     * Null when nothing is on offer. Reads the offer kept when the dialog opened and one workflow, the picked
     * section's; the move itself judges everything again.
     *
     * @return array{sections: list<array{key: string, label: string}>, section: string, categories: list<array{ulid: string, label: string, root: bool}>, from: string, to: string, flat: bool, review: ?string}|null
     */
    private function moveDialog(): ?array
    {
        $targets = $this->moveOffer['targets'] ?? [];
        if ($targets === [] || $this->ulid === null) {
            return null;
        }
        $from = $this->moveOffer['from'] ?? null;
        $picked = $targets[0];
        foreach ($targets as $target) {
            if ($target['key'] === $this->moveSection) {
                $picked = $target;
            }
        }
        $this->moveSection = $picked['key'];
        $ulids = array_column($picked['categories'], 'ulid');
        if (! in_array($this->moveCategory, $ulids, true)) {
            $this->moveCategory = $ulids[0];
        }
        $permalinks = app(PermalinkConfig::class);
        $pattern = static fn (?string $key): string => $key !== null ? $permalinks->pattern($key, 'posts') : PermalinkConfig::DEFAULT_PATTERN;
        $flat = $pattern($from) === $pattern($picked['key'])
            && ($pattern($from) === PermalinkConfig::DEFAULT_PATTERN || ($pattern($from) === 'base' && $permalinks->base((string) $from) === $permalinks->base($picked['key'])));
        $review = app(WorkflowEngine::class)->activeFor($picked['key']) === null ? null : match ($this->moveOffer['status'] ?? '') {
            EntryStatus::Published->value => 'public',
            EntryStatus::Scheduled->value => 'scheduled',
            EntryStatus::Pending->value => 'pending',
            EntryStatus::Draft->value => 'draft',
            EntryStatus::Archived->value => 'archived',
            EntryStatus::Private->value => 'private',
            default => null,
        };

        return [
            'sections' => array_map(static fn (array $target): array => ['key' => $target['key'], 'label' => $target['label']], $targets),
            'section' => $picked['key'],
            'categories' => $picked['categories'],
            'from' => $this->choices()->sectionLabel($from) ?? $this->listLabel,
            'to' => $picked['label'],
            'flat' => $flat,
            'review' => $review,
        ];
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
        // the move opens the post's editor again, so text not saved yet would be lost: every field the
        // browser's unsaved count watches (changeCount) must match the stored post first. Block text typed
        // in the builder arrives with this very request, and the blocks flag is otherwise worked out only
        // when the editor draws, so it is worked out again here.
        $this->blocksChanged = $this->blocksHash() !== ($this->saved['blocks'] ?? '') ? 1 : 0;
        if ($this->changeCount() > 0) {
            $this->refuseMove(Cast::string(__('entries.move.err_unsaved')));

            return;
        }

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
            $this->refuseMove($this->moveRefusal($e->reason, $e->path, $choices, $from, $section));

            return;
        } catch (AuthorizationException $e) {
            $this->refuseMove($e->getMessage() !== '' ? $e->getMessage() : Cast::string(__('entries.move.err_forbidden')));

            return;
        } catch (InvalidTransitionException) {
            $this->refuseMove($this->moveRefusal('target_forbidden', '', $choices, $from, $section));

            return;
        } catch (IncompleteLegalDocumentException $e) {
            // a post of an ordinary section has no place to choose a file, so a live one cannot be given it before the move
            // a live post into the «Văn bản» section without a document's facts says which ones
            $this->refuseMove($e->lacksFile() ? Cast::string(__('entries.move.err_no_file')) : Cast::string($e->validator->errors()->first()));

            return;
        } catch (ValidationException $e) {
            $this->refuseMove(Cast::string($e->validator->errors()->first() ?: __('entries.move.err_forbidden')));

            return;
        } catch (ModelNotFoundException) {
            $this->staleRow();

            return;
        } catch (Throwable $e) {
            $this->refuseMove($this->conflict($e));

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

    /** The sentence of a refused move's reason key, naming the section (or the address) it is about where the reason does. */
    private function moveRefusal(string $reason, string $path, PostCategoryChoices $choices, ?string $from, string $to): string
    {
        return Cast::string(match ($reason) {
            'source_governed' => __('entries.move.err_source_governed', ['section' => $choices->sectionLabel($from) ?? $this->listLabel]),
            'target_forbidden' => __('entries.move.err_target_forbidden', ['section' => $choices->sectionLabel($to) ?? $to]),
            'path_taken' => __('entries.move.err_path_taken', ['path' => $path]),
            'outside_limits' => app(CategoryScopes::class)->refusal($this->user()),
            'languages_live' => __('entries.move.err_languages_live', ['section' => $choices->sectionLabel($to) ?? $to]),
            'scheduled_later' => __('entries.err_scheduled_later'),
            'section_unavailable', 'category_invalid', 'not_post', 'trashed', 'approved_later', 'change_open' => __('entries.move.err_'.$reason),
            default => __('entries.move.err_forbidden'),
        });
    }

    /** A refused move: its sentence under `move`, for the dialog «Chưa chuyển được»; nothing changed. */
    private function refuseMove(string $why): void
    {
        $this->addError('move', $why);
    }
}
