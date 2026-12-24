<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Http\Controllers;

use App\Modules\Identity\Models\User;
use App\Modules\Mcp\Actions\AllowConnection;
use App\Modules\Mcp\Enums\StopScreen;
use App\Modules\Mcp\Support\ConsentRequest;
use App\Modules\Mcp\Support\ConsentRules;
use App\Modules\Mcp\Support\PendingConsents;
use App\Modules\Tenancy\Context\SiteDirectory;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

/**
 * «Cho phép Claude Code truy cập website?»: a signed-in member of the platform's staff lets an application
 * work in one website. The screen is drawn every time, whatever was allowed before. A request that cannot be
 * granted gets a screen of ours; only the two buttons lead to the address the application registered.
 */
final readonly class AuthorizeController
{
    public function __construct(private SiteDirectory $sites, private PendingConsents $pending) {}

    public function show(Request $request, Tenancy $tenancy, ConsentRules $rules): Response
    {
        $user = $this->person($request);
        $asked = ConsentRequest::fromQuery($request->server->getString('QUERY_STRING'));
        $site = $asked === null ? null : $this->sites->connectable($asked->websiteUlid);
        if ($asked === null || $site === null) {
            return $this->stopped(StopScreen::Expired);
        }

        $refusal = $tenancy->enter($site['id'], static fn (): ?StopScreen => $rules->refusal($asked, $site['id'], $user));

        return $refusal !== null
            ? $this->stopped($refusal, $site)
            : $this->screen($asked, $site, $user, $this->pending->open($request->session(), $asked, $site['id'], $user->id));
    }

    public function decide(Request $request, AllowConnection $allow): Response
    {
        $user = $this->person($request);
        $key = $request->string('request')->toString();
        $decision = $request->string('decision')->toString();
        $claimed = in_array($decision, ['allow', 'deny'], true) ? $this->pending->claim($request->session(), $key, $user->id) : null;
        if ($claimed === null) {
            return $this->stopped(StopScreen::Expired);
        }

        $asked = $claimed['asked'];
        $site = $this->sites->connectable($asked->websiteUlid);
        if ($decision === 'deny') {
            $this->pending->close($request->session(), $key);

            return $this->done('denied', $site, $this->refusalAddress($asked));
        }

        try {
            $answer = $allow->handle($asked, $claimed['site'], $user);
        } catch (Throwable $failed) {
            report($failed);
            $this->pending->release($key);

            return $site === null ? $this->stopped(StopScreen::Expired) : $this->screen($asked, $site, $user, $key, failed: true);
        }

        $this->pending->close($request->session(), $key);

        return $answer instanceof StopScreen ? $this->stopped($answer, $site) : $this->done('allowed', $site, $answer);
    }

    private function person(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    private function refusalAddress(ConsentRequest $asked): string
    {
        return $asked->redirectUri.(str_contains($asked->redirectUri, '?') ? '&' : '?')
            .http_build_query(['error' => 'access_denied', 'state' => $asked->state]);
    }

    /** @param  array{id: int, name: string, status: string, host: string}  $site */
    private function screen(ConsentRequest $asked, array $site, User $user, string $key, bool $failed = false): Response
    {
        return response()->view('mcp::consent', [
            'site' => $site,
            'scopes' => $asked->scopes,
            'key' => $key,
            'failed' => $failed,
            'person' => $user->name,
            'email' => $this->masked($user->email),
        ], $failed ? 500 : 200);
    }

    /** @param  array{id: int, name: string, status: string, host: string}|null  $site */
    private function stopped(StopScreen $why, ?array $site = null): Response
    {
        // the "expired" screen names no website: its request may be about one that is closed or does not exist
        return response()->view('mcp::stopped', ['why' => $why, 'site' => $why === StopScreen::Expired ? null : $site], $why->status());
    }

    /** @param  array{id: int, name: string, status: string, host: string}|null  $site */
    private function done(string $choice, ?array $site, string $next): Response
    {
        return response()->view('mcp::done', ['choice' => $choice, 'site' => $site, 'next' => $next]);
    }

    /** "ha.nguyen@anvinh.vn" → "h•••@anvinh.vn", as the sign-in's second step writes it. */
    private function masked(string $email): string
    {
        $at = strrpos($email, '@');

        return $at === false || $at === 0 ? '•••' : mb_substr(substr($email, 0, $at), 0, 1).'•••'.substr($email, $at);
    }
}
