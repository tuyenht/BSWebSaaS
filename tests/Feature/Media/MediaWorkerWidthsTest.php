<?php

declare(strict_types=1);

// The media Worker answers 400 for a width it does not list, so a width the app may print and the
// Worker does not know is a broken picture on every website. The two lists are compared here; the
// Worker may know more than the app asks for, because a new width goes live there first
// (docs/runbooks/media-worker-deploy.md).

/** @return list<int> */
function mediaWorkerWidths(): array
{
    $source = (string) file_get_contents(base_path('deploy/media-worker/src/index.js'));
    expect(preg_match_all('/const ALLOWED_WIDTHS = new Set\(\[([\d, ]+)\]\);/', $source, $lists))
        ->toBe(1, 'index.js no longer lists its widths as `const ALLOWED_WIDTHS = new Set([ … ]);`');

    return array_map(intval(...), explode(',', $lists[1][0]));
}

it('answers every width the app may ask for', function (): void {
    $asked = config('media.widths');

    expect($asked)->toBeArray()->not->toBeEmpty()
        ->and(array_values(array_diff($asked, mediaWorkerWidths())))->toBe([]);
});
