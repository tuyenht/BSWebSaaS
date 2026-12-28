<?php

use Illuminate\Support\Facades\File;

/*
 * The storefront's pages start their session themselves, so the check the admin pages make before
 * anyone asks who is signed in (HoldSessionToHost) does not run there. A storefront class that asks
 * who is signed in therefore also asks SignedInSession::stillValid() whether that session holds here.
 */

it('asks whether the session holds wherever the storefront asks who is signed in', function (): void {
    // They run behind the admin's own sign-in only: the consent notice's settings screen and its preview.
    $behindSignIn = ['Tracking/Consent/ConsentNotices.php', 'Tracking/Consent/ConsentNoticeDraft.php'];
    $readers = $violations = [];

    foreach (File::allFiles(base_path('app/Modules/Storefront')) as $file) {
        $path = str_replace('\\', '/', $file->getRelativePathname());
        $code = File::get($file->getPathname());
        if ($file->getExtension() !== 'php' || preg_match('/\bAuth::|\bauth\(|->user\(|@auth\b|@guest\b|Contracts\\\\Auth\\\\/', $code) !== 1) {
            continue;
        }
        $readers[] = $path;
        if (! in_array($path, $behindSignIn, true) && ! str_contains($code, '->stillValid(')) {
            $violations[] = $path;
        }
    }

    // the search itself works: the two places that show a member more than a visitor are among them
    expect($readers)->toContain('Support/MemberPreview.php', 'Http/Middleware/ShowSiteStatePage.php')
        ->and($violations)->toBe([], 'Ask App\Modules\Shared\Contracts\SignedInSession::stillValid() before trusting the signed-in member.');
});
