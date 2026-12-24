<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Http\Controllers;

use App\Modules\Identity\Models\User;
use App\Modules\Mcp\Actions\AllowConnection;
use App\Modules\Mcp\Enums\StopScreen;
use App\Modules\Mcp\Support\ConsentRequest;
use App\Modules\Mcp\Support\ConsentRules;
use App\Modules\Mcp\Support\MaskedEmail;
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
        $query = $request->server->getString('QUERY_STRING');
        $asked = ConsentRequest::fromQuery($query);
        if ($asked === null) {
            return $this->stopped(StopScreen::Expired, $query);
        }
        $site = $this->sites->connectable($asked->websiteUlid);
        if ($site === null) {
            return $this->stopped(StopScreen::Closed, $query);
        }

        $refusal = $tenancy->enter($site['id'], static fn (): ?StopScreen => $rules->refusal($asked, $site['id'], $user, $request));

        return $refusal !== null
            ? $this->stopped($refusal, $query, $site)
            : $this->screen($asked, $query, $site, $user, $this->pending->open($request->session(), $asked, $site['id'], $user->id));
    }

    public function decide(Request $request, AllowConnection $allow): Response
    {
        $user = $this->person($request);
        $key = $request->string('request')->toString();
        $decision = $request->string('decision')->toString();
        $claimed = in_array($decision, ['allow', 'deny'], true) ? $this->pending->claim($request->session(), $key, $user->id) : null;
        if ($claimed === null) {
            return $this->stopped(StopScreen::Expired, '', afterChoice: true);
        }

        $asked = $claimed['asked'];
        $site = $this->sites->connectable($asked->websiteUlid);
        if ($decision === 'deny') {
            $this->pending->close($request->session(), $key);

            return $this->done('denied', $site, $this->refusalAddress($asked));
        }

        try {
            $answer = $allow->handle($asked, $claimed['site'], $user, $request);
        } catch (Throwable $failed) {
            report($failed);
            $this->pending->release($key);

            return $site === null
                ? $this->stopped(StopScreen::Closed, $asked->toQuery(), afterChoice: true)
                : $this->screen($asked, $asked->toQuery(), $site, $user, $key, failed: true);
        }

        $this->pending->close($request->session(), $key);

        if ($answer instanceof StopScreen) {
            // a request that is used up is not carried on: another language would draw a fresh screen of it
            return $this->stopped($answer, $answer === StopScreen::Expired ? '' : $asked->toQuery(), $site, afterChoice: true);
        }

        return $this->done('allowed', $site, $answer);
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

    /**
     * @param  string  $query  the request as its address carries it, which the languages of the screen lead back to
     * @param  array{id: int, name: string, status: string, host: string}  $site
     */
    private function screen(ConsentRequest $asked, string $query, array $site, User $user, string $key, bool $failed = false): Response
    {
        return response()->view('mcp::consent', [
            'site' => $site,
            'query' => $query,
            'scopes' => $asked->scopes,
            'key' => $key,
            'failed' => $failed,
            'person' => $user->name,
            'email' => MaskedEmail::of($user->email),
        ], $failed ? 500 : 200);
    }

    /**
     * @param  string  $query  as for screen(); '' where there is no request to come back to
     * @param  array{id: int, name: string, status: string, host: string}|null  $site
     */
    private function stopped(StopScreen $why, string $query, ?array $site = null, bool $afterChoice = false): Response
    {
        // "expired" and "closed" name no website: theirs may not exist, or be one the person has no part in
        $named = in_array($why, [StopScreen::Expired, StopScreen::Closed], true) ? null : $site;

        return response()->view('mcp::stopped', ['why' => $why, 'query' => $query, 'site' => $named, 'focus' => $afterChoice], $why->status());
    }

    /** @param  array{id: int, name: string, status: string, host: string}|null  $site */
    private function done(string $choice, ?array $site, string $next): Response
    {
        // no other language here: the tab is about to carry the answer to the application
        return response()->view('mcp::done', ['choice' => $choice, 'site' => $site, 'query' => null, 'next' => $next]);
    }
}
