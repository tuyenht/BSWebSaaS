<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\EditHolds;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Support\EditTargetKind;
use App\Modules\Cms\Support\HiddenSections;
use Closure;

/**
 * The list of pages, posts or documents says who else has a row open in the editor, and refuses what would
 * change that row under them. The Trash holds nothing.
 */
trait SaysWhoHasEntriesOpen
{
    /** The row whose typed title or address was refused: it keeps its field and what is in it. */
    public string $typedUlid = '';

    /** Which of the two fields: 'title' or 'slug'. */
    public string $typedIn = '';

    /** Counts the refusals, so the browser opens the field again after each. */
    public int $typedTry = 0;

    /** @var list<int> the rows this draw shows */
    private array $shownIds = [];

    /** @var array<int, array{label: string, why: string, said: string, unsaved: string, tip: string}>|null */
    private ?array $rowLocks = null;

    /**
     * Who has these rows open, by row id (one query; more only where the plan closes a section and a row is
     * held). Nobody in a section the plan does not give, the list's own or, in a list of every post, the one a
     * post is filed in: a form left open there can never be saved, so nothing waits for it.
     *
     * @param  list<int>  $ids
     * @return array<int, array{label: string, why: string, said: string, unsaved: string, tip: string}>
     */
    private function holds(array $ids): array
    {
        if ($this->closedSection() !== null) {
            return [];
        }

        $holds = app(EditHolds::class)->on(EditTargetKind::Entry, $ids, $this->actingUser(), 'entries.held_why',
            ['noun' => $this->words('entries.noun_'.$this->entryType)]);
        $hidden = app(HiddenSections::class);
        if ($holds === [] || $this->entryType !== 'post' || $hidden->postsSql()[0] === '') {
            return $holds;
        }
        $given = Entry::query()->select('id')->whereKey(array_keys($holds));
        $hidden->exceptPosts($given);

        return array_intersect_key($holds, $given->get()->keyBy('id')->all());
    }

    /**
     * The held rows of this draw, read once for the rows shown and the ticked ones together.
     *
     * @param  iterable<Entry>  $ticked
     * @return array<int, array{label: string, why: string, said: string, unsaved: string, tip: string}> by row id
     */
    private function rowLocks(iterable $ticked = []): array
    {
        if ($this->tab === 'trash') {
            return [];
        }
        if ($this->rowLocks === null) {
            $ids = $this->shownIds;
            foreach ($ticked as $row) {
                $ids[] = $row->id;
            }
            $this->rowLocks = $this->holds(array_values(array_unique($ids)));
        }

        return $this->rowLocks;
    }

    /**
     * Refuse a change to a row somebody else has open, with the reason the row shows. A member with no
     * right to the change ($may answers false) is left to the action, which says that instead.
     *
     * @param  (Closure(): bool)|null  $may
     */
    private function refusedAsHeld(Entry $entry, ?Closure $may = null): bool
    {
        $hold = $this->holds([$entry->id])[$entry->id] ?? null;
        if ($hold === null || ($may !== null && ! $may())) {
            return false;
        }
        $this->refuse($hold['said']);

        return true;
    }

    /**
     * As refusedAsHeld(), for a text typed on the row: the field stays open with it.
     *
     * @param  'title'|'slug'  $field
     */
    private function refusedTyped(Entry $entry, string $field): bool
    {
        $hold = $this->holds([$entry->id])[$entry->id] ?? null;
        if ($hold === null) {
            return false;
        }
        $this->holdTyped($entry, $field);
        $this->refuse($hold['unsaved']);

        return true;
    }

    /**
     * The next draw keeps this row's field open with what was typed in it.
     *
     * @param  'title'|'slug'  $field
     */
    private function holdTyped(Entry $entry, string $field): void
    {
        $this->typedUlid = $entry->ulid;
        $this->typedIn = $field;
        $this->typedTry++;
    }

    /** May this member change the row's status in some way? */
    private function maySetStatus(Entry $entry): bool
    {
        $user = $this->actingUser();

        return $user->can('publish', $entry) || $user->can('submit', $entry);
    }
}
