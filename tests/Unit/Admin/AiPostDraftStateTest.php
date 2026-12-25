<?php

use App\Modules\Admin\Support\Ai\AiPostDrafts;

/*
 * The state a press or an insert names a draft at: one form, compared by its parts, whatever the browser made of
 * their order.
 */

it('knows a state by its parts and in any order, and no other', function (): void {
    $view = ['ulid' => '01ARZ3NDEKTSV4RRFFQ69G5FAV', 'run' => 3, 'status' => 'done', 'words_charged' => 700, 'rows' => []];
    $state = AiPostDrafts::state($view);

    expect($state)->toBe(['ulid' => '01ARZ3NDEKTSV4RRFFQ69G5FAV', 'run' => 3, 'status' => 'done', 'words_charged' => 700])
        ->and(AiPostDrafts::isAt($state, $view))->toBeTrue()
        ->and(AiPostDrafts::isAt(array_reverse($state, true), $view))->toBeTrue()
        ->and(AiPostDrafts::isAt(json_decode((string) json_encode($state), true), $view))->toBeTrue()
        ->and(AiPostDrafts::isAt(null, null))->toBeTrue();
    foreach ([null, [], array_values($state), $state['ulid'], ['run' => 2] + $state, ['run' => '3'] + $state, ['status' => 'writing'] + $state, ['words_charged' => 0] + $state, array_diff_key($state, ['words_charged' => 0])] as $other) {
        expect(AiPostDrafts::isAt($other, $view))->toBeFalse();
    }
    expect(AiPostDrafts::isAt($state, null))->toBeFalse();
});
