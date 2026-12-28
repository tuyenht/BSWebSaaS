<?php

use App\Modules\Admin\Models\AiPostDraft;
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

it('tells a draft whose stopped row came in from the one before, in the same run', function (): void {
    $draft = static fn (string $status, int $words): AiPostDraft => (new AiPostDraft)->forceFill(['ulid' => '01ARZ3NDEKTSV4RRFFQ69G5FAV', 'run' => 4, 'status' => $status, 'words_charged' => $words]);
    $was = AiPostDrafts::stateOf($draft('stopped', 700));

    expect($was)->toBe(['ulid' => '01ARZ3NDEKTSV4RRFFQ69G5FAV', 'run' => 4, 'status' => 'stopped', 'words_charged' => 700])
        ->and(AiPostDrafts::isAt($was, AiPostDrafts::stateOf($draft('stopped', 700))))->toBeTrue()
        ->and(AiPostDrafts::isAt($was, AiPostDrafts::stateOf($draft('done', 700))))->toBeFalse()
        ->and(AiPostDrafts::isAt($was, AiPostDrafts::stateOf($draft('stopped', 760))))->toBeFalse();
});
