<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Http\Controllers;

use App\Modules\Cms\Models\Entry;
use App\Modules\Forms\Actions\SubmitForm;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Models\FormSubmissionFile;
use App\Modules\Forms\Support\CvKeepingPeriod;
use App\Modules\Shared\Contracts\PageLinks;
use App\Modules\Shared\Support\BotCheck\BotCheckGauge;
use App\Modules\Shared\Support\BotCheck\BotCheckScope;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\ClientAddress;
use App\Modules\Shared\Support\SafeLink;
use App\Modules\Shared\Support\TurnstileHosts;
use App\Modules\Shared\Support\TurnstileVerifier;
use App\Modules\Storefront\Http\Requests\StoreLeadRequest;
use App\Modules\Storefront\Tracking\Leads\LeadConversions;
use App\Modules\Tenancy\Context\SiteResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Public storefront lead capture: POST /forms/{key}. CSRF-exempt (see bootstrap/app.php) — a
 * session-less public endpoint defended by Turnstile (on hosts the platform's widget serves) + honeypot +
 * rate-limit (§23/R20). The form
 * is resolved by key within the host's site context (RLS, fail-closed) once, by the request that
 * validated it, the lead is captured via
 * SubmitForm, and the visitor is redirected back to the page with a localized confirmation — or,
 * when the form names a thank-you page (`settings.redirect_entry`, the page's ulid) that a visitor
 * can open on this site in their language, sent there with a 303. Files sent with the lead are
 * passed to SubmitForm apart from the answers; how many did not come through is told on the
 * thank-you card. A clean lead is also queued as one conversion for the website's tracking tools,
 * as far as the visitor's consent allows (Tracking\Leads\LeadConversions). Too many attempts from one IP
 * (an IPv6 line counted by its /64) are throttled with a plain-language message (no 429 dead end) and
 * never leave the page (on a customer domain behind the customer's own Cloudflare the address is
 * unknown: no per-address bucket; every such post to the form shares one bound a minute,
 * `forms.lead_ceilings.address_unknown_per_form_per_minute`). Per form and address, two limits: failed posts
 * (filed as spam) at 5 a minute, and every post that passed validation at 20 a minute, so the many
 * people behind one mobile carrier's address are not refused for each other's clean leads.
 * Past the website's hourly ceiling (`forms.lead_ceilings.submissions_per_site_per_hour`, counted
 * per site_id by SubmitForm for a lead that passed the honeypot and the bot check, each file kept
 * counting one more) a person is never refused: the lead is held in «Thư rác» to review and mailed to
 * nobody, and the owner gets one digest mail for the hour.
 *
 * The background bot check (Shared\Contracts\BotChallenge, sent by sf-lead-form.js in `_check`) is only counted,
 * once the lead is saved, for a post whose honeypot is empty: it never changes what happens to a lead.
 *
 * A save that fails on the server (not a refusal) is reported, rolled back whole and answered the same
 * way: back to the form with what was typed and a banner with its own retry (files have to be chosen
 * again: a browser keeps none). Nothing after the save can undo the lead: a read that may fail runs in
 * its own savepoint, is reported and falls back (no conversion, the ordinary thank-you card). A database
 * connection that drops during such a read takes the lead with it: the answer is the same banner. When the
 * drop is met between two reads, by the statement that opens a savepoint, or after the save's last query,
 * or when the commit fails, the answer is the server's error page and the form shows the banner when it is
 * next opened. None of these ever leaves a thank-you.
 *
 * The endpoint has no CSRF token (the page is cached at the edge), so it refuses a post another
 * website sends: `Sec-Fetch-Site: cross-site`, or an `Origin` naming another host. A header that is
 * missing (an old browser) or an opaque `Origin: null` (a privacy setting, a sandboxed page) is let
 * through: only a header that is there and names another website refuses. `Sec-Fetch-Site: same-site`
 * (a page under the same registrable domain, e.g. another website on the same platform base) passes
 * only with an `Origin` that is one of this website's own hosts; with no or an opaque `Origin` it
 * refuses, as the form itself always posts same-origin. The refusal gives the form back on this
 * website with one plain sentence, never filed silently. What was typed comes back with every refusal,
 * within the bounds of StoreLeadRequest.
 */
final readonly class FormSubmissionController
{
    /** Failed posts (filed as spam: the honeypot, a missing or refused token) per form and address a minute. */
    private const int MAX_FAILURES = 5;

    /** Every post per form and address a minute: high, as many people may share one address. */
    private const int MAX_SENDS = 20;

    private const int DECAY_SECONDS = 60;

    private const int UNKNOWN_COUNT_SECONDS = 35 * 86400;

    /** The hidden field with the background check's answer. No form field can have this name: theirs start with a letter. */
    private const string CHECK_FIELD = '_check';

    public function __construct(private SubmitForm $submit, private PageLinks $pages, private LeadConversions $conversions, private SiteResolver $sites) {}

    public function __invoke(StoreLeadRequest $request, string $key): RedirectResponse
    {
        $form = $request->leadForm();
        abort_if($form === null, 404);

        if ($this->fromAnotherSite($request, Cast::int($form->site_id))) {
            return redirect()->to($this->ownPage($request))->withInput()->withErrors(['form' => __('forms.cross_site')]);
        }

        $address = (string) $request->ip();
        $failures = null;
        if (! TurnstileHosts::covers($request->getHost()) && ClientAddress::isCloudflareEdge($address)) {
            // A customer domain behind the customer's own Cloudflare: the visitor's address is unknown, so
            // there is no per-address bucket (it would hold every visitor of the domain). Every such post
            // to this form of this website shares one bound a minute
            // (`forms.lead_ceilings.address_unknown_per_form_per_minute`), and the website's ceiling
            // (SubmitForm) still applies. Counted per website and day, to see how often it happens.
            $site = Cast::int($form->site_id);
            RateLimiter::hit('lead-address-unknown:'.$site.':'.now()->format('Ymd'), self::UNKNOWN_COUNT_SECONDS);
            $sends = 'lead-unknown-sends:'.$site.'|'.$form->id;
            $maxSends = Cast::int(config('forms.lead_ceilings.address_unknown_per_form_per_minute'));
        } else {
            $bucket = $form->id.'|'.ClientAddress::bucket($address);
            $failures = 'lead-submit:'.$bucket;
            $sends = 'lead-sends:'.$bucket;
            $maxSends = self::MAX_SENDS;
        }

        if ($failures !== null && RateLimiter::tooManyAttempts($failures, self::MAX_FAILURES)) {
            return $this->rateLimited($failures);
        }
        // Counted before it is compared: one atomic increment, so two posts landing at once cannot both
        // take the last place. A refused post stays counted, which changes nothing: the count is past the
        // bound until the minute ends either way.
        if (RateLimiter::hit($sends, self::DECAY_SECONDS) > $maxSends) {
            return $this->rateLimited($sends);
        }

        [$data, $files] = $request->answersAndFiles();

        $sent = array_sum(array_map(count(...), $files));
        // the fields a file came with: a browser keeps none, so a failed send asks for it again
        $carried = array_keys($files);

        // the request's own transaction, which holds the lead until its commit; read before the save, as a
        // connection dropped inside the save takes it down
        $level = DB::transactionLevel();
        try {
            // A savepoint inside the request's tenant transaction: a fault part way through the save rolls
            // all of it back, so the send can be tried again without ever giving two leads.
            $lead = DB::transaction(fn (): FormSubmission => $this->submit->handle(
                $form,
                $data,
                honeypot: $request->string('company_website')->toString(),
                turnstileToken: $request->string('cf-turnstile-response')->toString(),
                meta: [
                    'ip' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                    'source_url' => $request->headers->get('referer'),
                ],
                files: $files,
                host: $request->getHost(),
                // The lead and each file kept with it count toward the website's hour, once SubmitForm has
                // found the lead clean: a post that fails the checks never uses the hour up.
                ceilingWeight: 1,
                // how long the page this was sent from said a CV is kept
                cvMonths: Cast::arr($request->input(CvKeepingPeriod::POSTED)),
            ));
            if (DB::transactionLevel() < $level) {
                throw new RuntimeException('The connection dropped during the save of a lead.');
            }
        } catch (ValidationException|HttpExceptionInterface $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);

            // back to the form with what was typed, where the «Chưa gửi được» banner offers the retry
            return $this->sendFailed(back(), $carried);
        }
        // what the checks refused; a lead held past the website's ceiling passed them
        $refused = $lead->status === 'spam' && ! $lead->isHeld();
        if ($failures !== null && $refused) {
            try {
                RateLimiter::hit($failures, self::DECAY_SECONDS);
            } catch (Throwable $e) {
                report($e);
            }
        }

        $this->observeCheck($request, $form, $refused);

        // The website's tracking tools learn of a real lead from here only (the page is kept at the
        // edge, the page after a post prints no tag): queued once the lead is saved, if consent allows.
        // A fault here must never cost the visitor their saved lead or their confirmation: capture() runs
        // each of its queries in a savepoint (none may fail outside one), and what it queued stays queued.
        try {
            $this->conversions->capture($request, $lead);
        } catch (Throwable $e) {
            report($e);
        }

        $thankYou = $this->thankYouPath($form);
        if ($thankYou !== null) {
            return $this->unlessLost($request, redirect()->to($thankYou, 303), $level, $carried);
        }

        $confirmation = $form->successMessageFor(app()->getLocale()) ?? (string) __('forms.submit_success');
        $back = back()->with('form_success', $confirmation)->with('form_success_key', $form->key);

        // The files that did not come through (refused, over the count, not written, or past the
        // website's ceiling): the thank-you card says how many. A spam lead keeps none and is told nothing more.
        $missed = $refused ? 0 : $sent - $lead->files->where('status', FormSubmissionFile::STORED)->count();

        return $this->unlessLost($request, $missed > 0 ? $back->with('form_files_missed', $missed) : $back, $level, $carried);
    }

    /** Counts how the background bot check would have judged this post. */
    private function observeCheck(StoreLeadRequest $request, Form $form, bool $refused): void
    {
        if (trim($request->string('company_website')->toString()) !== '') {
            return; // the honeypot already tells what sent it
        }
        $asked = TurnstileHosts::covers($request->getHost()) && app(TurnstileVerifier::class)->isConfigured();
        app(BotCheckGauge::class)->observe(
            BotCheckScope::Contact,
            Cast::int($form->site_id),
            $form->key,
            $request->input(self::CHECK_FIELD),
            $request->userAgent(),
            turnstile: $asked ? ! $refused : null, // with an empty honeypot, only Turnstile refuses (SubmitForm)
        );
    }

    /**
     * $thanks, turned into the «Chưa gửi được» answer when the lead is gone: the request's transaction (the
     * $level it was saved at) went with a dropped connection since the save, or rolls back after all (its
     * commit failed, or a failed query was swallowed). The session is saved after the transaction and would
     * otherwise show the thank-you card on the next page.
     *
     * @param  list<string>  $carried  the fields a file came with
     */
    private function unlessLost(StoreLeadRequest $request, RedirectResponse $thanks, int $level, array $carried): RedirectResponse
    {
        $form = url()->previous();
        $lost = function () use ($request, $thanks, $form, $carried): void {
            $request->session()->forget(['form_success', 'form_success_key', 'form_files_missed']);
            $thanks->setTargetUrl($form)->setStatusCode(302);
            $this->sendFailed($thanks, $carried);
        };
        // nothing is left to roll back once the connection dropped, so a callback would never run
        DB::transactionLevel() < $level ? $lost() : DB::afterRollBack($lost);

        return $thanks;
    }

    /**
     * The «Chưa gửi được» answer: what was typed goes back, and the fields a file came with are named (their
     * keys only, nothing about the files) so the page asks for those files again.
     *
     * @param  list<string>  $carried
     */
    private function sendFailed(RedirectResponse $back, array $carried): RedirectResponse
    {
        $back->withInput()->with('form_send_failed', true);

        return $carried === [] ? $back : $back->with('form_files_lost', $carried);
    }

    /** Back to the form, with what StoreLeadRequest keeps of the answers and the wait the bound $throttle has left. */
    private function rateLimited(string $throttle): RedirectResponse
    {
        return back()->withInput()->withErrors([
            'form' => __('forms.rate_limited', ['seconds' => RateLimiter::availableIn($throttle)]),
        ]);
    }

    /**
     * A post another website sent: the browser says so (`Sec-Fetch-Site: cross-site`), or names an
     * origin whose host is not this one. A missing header or `Origin: null` names no website: let through,
     * except after `Sec-Fetch-Site: same-site`, which must name one of this website's own hosts.
     */
    private function fromAnotherSite(StoreLeadRequest $request, int $siteId): bool
    {
        $fetchSite = strtolower((string) $request->headers->get('Sec-Fetch-Site'));
        if ($fetchSite === 'cross-site') {
            return true;
        }
        $origin = trim((string) $request->headers->get('Origin'));
        $opaque = $origin === '' || strtolower($origin) === 'null';
        $host = $opaque ? null : parse_url($origin, PHP_URL_HOST);

        if ($fetchSite === 'same-site') {
            // A sibling page (another website under the same base, which may hide itself behind
            // `Origin: null`): only one of this website's own hosts is let through.
            return ! is_string($host) || ! ($this->isThisHost($host, $request) || $this->sites->resolve($host)?->siteId === $siteId);
        }
        if ($opaque) {
            return false;
        }

        return ! is_string($host) || ! $this->isThisHost($host, $request);
    }

    private function isThisHost(string $host, StoreLeadRequest $request): bool
    {
        return strcasecmp(rtrim($host, '.'), rtrim($request->getHost(), '.')) === 0;
    }

    /** Where a refused post goes back to: the page it came from when that page is on this host, else the home page. */
    private function ownPage(StoreLeadRequest $request): string
    {
        $previous = url()->previous();
        $host = parse_url($previous, PHP_URL_HOST);

        return is_string($host) && strcasecmp($host, $request->getHost()) === 0 ? $previous : $request->getSchemeAndHttpHost().'/';
    }

    /**
     * The thank-you page's path in the visitor's language: only a ulid that PageLinks resolves to a
     * published page of this site (another site's ulid, a post, a draft, a trashed page or any other value
     * resolves to nothing), and only a path on this site — never an absolute or `//host` link. Read in a
     * savepoint: when it fails, the lead stays and the visitor gets the ordinary thank-you card.
     */
    private function thankYouPath(Form $form): ?string
    {
        $ulid = Cast::arr($form->settings)['redirect_entry'] ?? null;
        if (! is_string($ulid) || $ulid === '') {
            return null;
        }
        try {
            return DB::transaction(function () use ($ulid): ?string {
                $path = $this->pages->paths([$ulid], app()->getLocale())[$ulid] ?? null;

                // PageLinks answers for any published entry; only a page may be a thank-you page, never a post
                return SafeLink::isSitePath($path) && Entry::query()->where('ulid', $ulid)->where('type', 'page')->exists() ? $path : null;
            });
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
