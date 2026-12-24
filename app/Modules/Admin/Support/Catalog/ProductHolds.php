<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Catalog;

use App\Modules\Cms\Support\EditPresence;
use App\Modules\Cms\Support\EditTargetKind;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Context\SiteTime;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The products somebody else has open in the editor, in the list's words. A courtesy, not a lock of the
 * data: when it cannot be read, nothing is held and the list works as before.
 */
final readonly class ProductHolds
{
    public function __construct(private EditPresence $presence, private SiteTime $time) {}

    /**
     * One query for all the ids: `label` on the row, `why` under an item that is off, `said` when an
     * action is refused, `unsaved` when what was typed is refused, `tip` with the time the first came.
     *
     * @param  list<int>  $productIds
     * @return array<int, array{label: string, why: string, said: string, unsaved: string, tip: string}> by product id
     */
    public function on(array $productIds, User $viewer): array
    {
        try {
            // a savepoint inside the request's tenancy transaction: a failed read leaves it usable
            $others = DB::transaction(fn (): array => $this->presence->othersOn(EditTargetKind::Product, $productIds, $viewer));
        } catch (QueryException $e) {
            report($e);

            return [];
        }

        return array_map(function (array $people): array {
            $first = $people[0];
            $more = count($people) - 1;
            $say = fn (string $key): string => $more === 0
                ? __('catalog.'.$key, ['name' => $first['name']])
                : trans_choice('catalog.'.$key.'_many', $more, ['name' => $first['name'], 'n' => $more]);
            $why = $say('held_why');

            return [
                'label' => $say('held'),
                'why' => $why,
                'said' => __('catalog.held_refused', ['why' => $why]),
                'unsaved' => __('catalog.held_unsaved', ['why' => $why]),
                'tip' => __('catalog.held_since', ['text' => $why, 'time' => ($this->time->forDisplay($first['since']) ?? $first['since'])->format('H:i')]),
            ];
        }, $others);
    }
}
