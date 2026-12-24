<?php

use Illuminate\Support\Facades\File;

/*
 * A link that carries a secret for the shared sign-in account (reset a password, verify an email,
 * accept an invitation, take the account back) is built on the site's platform subdomain, never on the
 * host of the request: a customer's own domain can be pointed at another server, whose owner would read
 * the secret when the member clicks. AdminPlane::accountRoute / accountSignedRoute are the one place
 * that picks that host, so these route names reach the URL generator only through them, and nothing
 * else signs a URL.
 */

const ACCOUNT_LINK_ROUTES = ['password.reset', 'verification.verify', 'invitations.accept', 'email.not-me'];

const ACCOUNT_LINK_SELF_PAGES = [
    'app/Modules/Admin/Support/AdminPlane.php',
    // The invitation page sends a visitor who is already on it back to itself (sign in first, then
    // return); no link leaves the request's own host, so nothing new is exposed.
    'app/Modules/Admin/Livewire/AcceptInvitation.php',
];

/** @return list<array{string, string}> relative path and contents of every PHP and Blade file under app/ */
function accountLinkSources(): array
{
    $sources = [];
    foreach (File::allFiles(base_path('app')) as $file) {
        if ($file->getExtension() === 'php') {
            $sources[] = ['app/'.str_replace('\\', '/', $file->getRelativePathname()), File::get($file->getPathname())];
        }
    }

    return $sources;
}

it('builds account links only through AdminPlane', function (): void {
    $violations = [];

    foreach (accountLinkSources() as [$path, $code]) {
        if (in_array($path, ACCOUNT_LINK_SELF_PAGES, true) || str_contains($path, '/routes/')) {
            continue;
        }

        foreach (ACCOUNT_LINK_ROUTES as $name) {
            $quoted = preg_quote($name, '/');
            // Bare ('password.reset') or with the plane prefix ('admin.password.reset').
            if (preg_match_all('/[\'"]((admin|platform)\.)?'.$quoted.'[\'"]/', $code, $found, PREG_OFFSET_CAPTURE) === 0) {
                continue;
            }
            foreach ($found[0] as [, $offset]) {
                // The name must be the first argument of an AdminPlane account builder.
                $before = substr($code, max(0, $offset - 80), min(80, $offset));
                if (preg_match('/AdminPlane::account(Signed)?Route\(\s*$/', $before) !== 1) {
                    $violations[] = $path.' → '.$name;
                }
            }
        }
    }

    expect($violations)->toBe([], 'Build these links with AdminPlane::accountRoute() or accountSignedRoute().');
});

it('signs URLs only inside AdminPlane', function (): void {
    $violations = [];

    foreach (accountLinkSources() as [$path, $code]) {
        if ($path !== 'app/Modules/Admin/Support/AdminPlane.php' && preg_match('/\b(temporarySignedRoute|signedRoute)\s*\(/', $code) === 1) {
            $violations[] = $path;
        }
    }

    expect($violations)->toBe([], 'A signed URL is built by AdminPlane::accountSignedRoute(), on the platform address.');
});
