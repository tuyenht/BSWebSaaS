<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Http\Middleware\RequireWebsiteAuthenticator;
use App\Modules\Admin\Support\Media\PickCodeNotExchanged;
use App\Modules\Admin\Support\Media\PickState;
use App\Modules\Admin\Support\Media\PickTicket;
use App\Modules\Admin\Support\Media\PickTickets;
use App\Modules\Admin\Support\Media\PictureSources;
use App\Modules\Admin\Support\OAuthFlow;
use App\Modules\Admin\Support\OAuthNonces;
use App\Modules\Admin\Support\OAuthRoundTrip;
use App\Modules\Admin\Theme\AdminChromeResolver;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Media\Jobs\DeleteLargeMediaFolder;
use App\Modules\Media\Models\MediaFolder;
use App\Modules\Media\Services\GoogleDriveFiles;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Http\Middleware\EnsureSiteActive;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * Choosing pictures in Google Drive for the media library: the way out and the way back, both on the
 * website's own host.
 *
 * start() opens the pick's ticket (PickTickets) and sends the browser to Google, with the platform's own app
 * for pictures (PictureSources). Google answers the shared callback (OAuthController::callback), which
 * exchanges nothing for this purpose: it hands Google's code back here under a single-use token. finish()
 * exchanges it only in the browser, the session and for the member that began, on the same website and host,
 * and leaves the access token and the ids of the chosen files in the ticket. What came of the pick is read
 * from the ticket (GoogleDriveImportController), never from an address.
 */
final readonly class GoogleDrivePickController
{
    /** The most files one pick takes; a pick of more is refused whole. */
    public const int MAX_FILES = 20;

    public function __construct(
        private PictureSources $sources,
        private PickTickets $tickets,
        private OAuthRoundTrip $trip,
        private OAuthFlow $flow,
        private SupportSession $support,
    ) {}

    /**
     * A form post from the picker, answered by a redirect to Google. Browsers hold such a redirect to the page's
     * form-action; the admin sends no content policy (AddSecurityHeaders), so nothing has to name Google.
     *
     * `pick`: the pick code the picker made (PickTickets), good for one start. `folder`: the slug of the folder
     * the pictures are for. What has not the shape of a code, a code used before and a folder this website does
     * not have are «not found», told by the same small page as a pick that brought nothing back: the answer
     * stands in the window opened for Google.
     */
    public function start(Request $request): RedirectResponse|Response
    {
        $app = $this->sources->drive();
        if ($app === null) {
            return $this->page($request, false, 404);
        }
        // the pictures would come from the staff member's own Google account
        $this->support->forbid();
        $member = $request->user();
        abort_unless($member instanceof User, 403);

        $code = $request->input('pick');
        if (! is_string($code) || ! PickTickets::isCode($code)
            || ($folderId = $this->folderId($request)) === false
            || ! $this->tickets->open($request, $code, PictureSources::DRIVE, $folderId)) {
            return $this->page($request, false, 404);
        }

        $toGoogle = $this->trip->begin(
            $request, $request->getSchemeAndHttpHost(), PictureSources::PROVIDER, PictureSources::DRIVE_PURPOSE,
            $app[0], $member->id, $member->signInFingerprint(), PickTickets::keyOf($code),
        );
        $hint = $this->googleAddress($member);

        return $hint === null ? $toGoogle : $toGoogle->setTargetUrl($toGoogle->getTargetUrl().'&login_hint='.rawurlencode($hint));
    }

    /**
     * The address of the Google account the member linked, for Google to offer that account first; null unless it
     * is the proved address of their own account. A link keeps the address as Google gave it, proved or not.
     */
    private function googleAddress(User $member): ?string
    {
        $email = $member->email_verified_at === null ? null
            : $member->socialIdentities()->where('provider', PictureSources::PROVIDER)->value('email');

        return is_string($email) && mb_strtolower($email) === mb_strtolower($member->email) ? $email : null;
    }

    /**
     * The end of a pick. The token and the flow's nonce are spent whatever follows. Anything that does not match
     * the start leaves the ticket as it was, and Google's code is never exchanged. Someone whose session ended
     * meanwhile gets the same small page as anyone else.
     *
     * The answer is a page of its own for the window Google was opened in: whether the files arrived, and a
     * button that closes it. It names no account, file or code, and is kept by no cache. After files that
     * arrived it carries the hash of the pick's code, by which the picker tells it that it may close itself.
     */
    public function finish(Request $request): Response
    {
        $data = OAuthRoundTrip::take($request->query('token'));
        $cookie = $data === null ? null : OAuthNonces::spend($request, Cast::string($data['nonce'] ?? null), OAuthRoundTrip::nonceMinutes());
        $ticket = $data === null || $cookie === null ? null : $this->ticketOf($request, $data);
        // the page of a pick that ended well, reloaded: it keeps the sentence and says nothing else
        $received = $request->query('token') === null && $request->query('done') === '1';
        if ($data !== null && $ticket !== null) {
            $this->settle($ticket, $data);
            $received = $this->tickets->ofKey($request, $ticket->key)?->state === PickState::Ready;
        }

        $answer = $this->page($request, $received, pick: $received ? $ticket?->key : null);

        return $cookie === null ? $answer : $answer->withCookie($cookie);
    }

    /** The small page of the window Google was, or was to be, opened in. */
    private function page(Request $request, bool $received, int $status = 200, ?string $pick = null): Response
    {
        $member = $request->user();

        return response()->view('admin::drive-return', [
            'received' => $received,
            'pick' => $pick,
            'chrome' => app(AdminChromeResolver::class)->attributes($member instanceof User ? $member : null),
        ], $status)->withHeaders(['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow']);
    }

    /**
     * The waiting ticket these data end, or null unless everything is as it was at the start: this purpose, the
     * member and how they sign in, the website, its host and the session (the ticket's own check), and the
     * member may still add pictures here now. The route stands outside the signed-in group, so what that
     * group asks of a website and of its members is asked here.
     *
     * @param  array<array-key, mixed>  $data
     */
    private function ticketOf(Request $request, array $data): ?PickTicket
    {
        $member = $request->user();
        if (($data['purpose'] ?? null) !== PictureSources::DRIVE_PURPOSE || ($data['provider'] ?? null) !== PictureSources::PROVIDER
            || ! $member instanceof User || $member->id !== Cast::int($data['user_id'] ?? null) || ! $member->signsInAs(Cast::string($data['account'] ?? null))
            || ($data['origin'] ?? null) !== $request->getSchemeAndHttpHost()
            || Cast::int($data['site'] ?? null) !== app(CurrentSite::class)->id()
            || $this->support->active()
            || $request->attributes->get(EnsureSiteActive::PAUSED) === true
            || ! Gate::allows('media.upload')
            || app(RequireWebsiteAuthenticator::class)->holds($request)) {
            return null;
        }
        $ticket = $this->tickets->ofKey($request, Cast::string($data['ticket'] ?? null));

        return $ticket !== null && $ticket->source === PictureSources::DRIVE && $ticket->state === PickState::Waiting ? $ticket : null;
    }

    /** @param  array<array-key, mixed>  $data */
    private function settle(PickTicket $ticket, array $data): void
    {
        $error = $data['error'] ?? null;
        $ids = $error === null ? self::fileIds(Cast::string($data['picked_file_ids'] ?? null)) : [];
        // nothing was chosen: there is nothing to ask an access token for
        if ($error === PickState::Cancelled->value || ($error === null && $ids === [])) {
            $this->tickets->cancel($ticket);

            return;
        }
        if ($error !== null) {
            $this->tickets->fail($ticket, $error === PickTicket::ORGANISATION ? PickTicket::ORGANISATION : PickTicket::PROVIDER);

            return;
        }
        // none of them is taken, so Google's code is not exchanged either
        if (count($ids) > self::MAX_FILES) {
            $this->tickets->fail($ticket, PickTicket::TOO_MANY, count($ids));

            return;
        }
        $app = $this->sources->drive();
        if ($app === null) {
            $this->tickets->fail($ticket, PickTicket::NOT_READY);

            return;
        }

        try {
            $tokens = $this->flow->exchangeCode(PictureSources::PROVIDER, Cast::string($data['code'] ?? null), $app[0], $app[1], OAuthFlow::callbackUrl(), Cast::string($data['verifier'] ?? null));
        } catch (Throwable $fault) {
            report(PickCodeNotExchanged::from($fault));
            $this->tickets->fail($ticket, PickTicket::EXCHANGE);

            return;
        }
        // only the access token is kept: none was asked for that would outlive the pick
        $accessToken = Cast::string($tokens['access_token'] ?? null);
        $seconds = Cast::int($tokens['expires_in'] ?? null);
        if ($accessToken === '' || $seconds <= 0) {
            report(PickCodeNotExchanged::withoutToken());
            $this->tickets->fail($ticket, PickTicket::EXCHANGE);

            return;
        }
        $this->tickets->ready($ticket, $accessToken, $seconds, $ids);
    }

    /** @return list<string> the Drive ids in Google's comma-separated list, each once; anything else is left out */
    private static function fileIds(string $list): array
    {
        return array_values(array_unique(array_filter(explode(',', $list), GoogleDriveFiles::isId(...))));
    }

    /** The folder of this website the form names by its slug, null when it names none, false when there is no such folder here. */
    private function folderId(Request $request): int|false|null
    {
        $slug = $request->input('folder');
        if ($slug === null || $slug === '') {
            return null;
        }
        // the site scope of the model: another website's folder is not found here
        $folder = is_string($slug) ? MediaFolder::query()->where('slug', $slug)->first(['id']) : null;

        return $folder === null || DeleteLargeMediaFolder::pending(app(CurrentSite::class)->id(), $folder->id) ? false : $folder->id;
    }
}
