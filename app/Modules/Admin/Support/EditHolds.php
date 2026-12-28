<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Cms\Support\EditPresence;
use App\Modules\Cms\Support\EditTargetKind;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\OpenTransaction;
use App\Modules\Tenancy\Context\SiteTime;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The rows of an admin list somebody else has open in the editor, in the list's words. A courtesy, not a
 * lock of the data: when it cannot be read, nothing is held and the list works as before.
 */
final readonly class EditHolds
{
    public function __construct(private EditPresence $presence, private SiteTime $time) {}

    /**
     * One query for all the ids: `label` on the row, `why` under an item that is off, `said` when an
     * action is refused, `unsaved` when what was typed is refused, `tip` with the time the first came.
     *
     * @param  list<int>  $ids
     * @param  string  $whyKey  the sentence that names the kind of row; its `_many` twin counts the others
     * @param  array<string, string>  $replace  more words for that sentence
     * @return array<int, array{label: string, why: string, said: string, unsaved: string, tip: string}> by row id
     */
    public function on(EditTargetKind $kind, array $ids, User $viewer, string $whyKey, array $replace = []): array
    {
        $open = OpenTransaction::now();
        try {
            // a savepoint inside the request's tenancy transaction: a failed read leaves it usable
            $others = DB::transaction(fn (): array => $this->presence->othersOn($kind, $ids, $viewer));
        } catch (QueryException $e) {
            $open->goneThrows($e);
            report($e);

            return [];
        }

        return array_map(function (array $people) use ($whyKey, $replace): array {
            $first = $people[0];
            $more = count($people) - 1;
            $say = fn (string $key): string => $more === 0
                ? __($key, ['name' => $first['name']] + $replace)
                : trans_choice($key.'_many', $more, ['name' => $first['name'], 'n' => $more] + $replace);
            $why = $say($whyKey);

            return [
                'label' => $say('catalog.held'),
                'why' => $why,
                'said' => __('catalog.held_refused', ['why' => $why]),
                'unsaved' => __('catalog.held_unsaved', ['why' => $why]),
                'tip' => __('catalog.held_since', ['text' => $why, 'time' => ($this->time->forDisplay($first['since']) ?? $first['since'])->format('H:i')]),
            ];
        }, $others);
    }
}
