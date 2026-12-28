<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Leads;

use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PreviewMode;
use App\Modules\Storefront\Tracking\Consent\ConsentCookie;
use App\Modules\Storefront\Tracking\Consent\ConsentNotices;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\ResolvedHost;
use DateTimeInterface;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;
use Throwable;

/**
 * Hands a lead a visitor really sent from a website's form to the website's webhook (SendLeadWebhook),
 * and turns it into one «lead» conversion for the
 * website's tracking tools (SendLeadConversion), from the request that posted it. The page is kept at
 * the edge, one copy for every visitor, so the request is the only place that knows this visitor:
 *
 *  - Only a stored, non-spam lead, posted on a website's own host (never a preview), counts.
 *  - A browser that asks not to be tracked (`Sec-GPC: 1` or `DNT: 1`) sends nothing, whatever its
 *    consent cookie says: the rule the tags follow in the browser (GoogleTag).
 *  - Consent comes from the `__Host-bs_consent` cookie (ConsentCookie), when the browser sent exactly
 *    one (over plain HTTP on a customer's own domain, from one `bs_consent` and nothing else; only()),
 *    and counts only when it answers the notice the website shows now in the language of the
 *    form's page (ConsentNotices::shown()): a choice made for older words, or in another language
 *    only, grants nothing here, as the page's own script treats it. Ads need its ads digit: only then are the email and phone hashed (LeadHashes)
 *    and the `_fbp`, `_fbc` and `_ttp` cookies taken. Google Analytics needs analytics consent and the
 *    `_ga` cookie; a website in consent mode «off» grants analytics alone, which the job reads with
 *    the website's tools, so the `_ga` ids ride along here.
 *  - Nothing that could be sent → no conversion is queued (the webhook job is, and decides for itself).
 *  - Where the lead came from (the click ids and campaign tags of the page it was sent from) is kept
 *    by LeadAttributions, with the ads consent read the same way; a browser's do-not-track signal
 *    means no ads consent there too.
 *
 * Reads only to check a cookie that grants Analytics or Ads against the notice shown now (the tools in
 * use and the website's newest notice, two queries); everything else comes from the request and the
 * lead already in memory. The one write is LeadAttributions' row, only when the page had a source.
 * That read runs in a savepoint of its own: a failed query would otherwise abort the request's
 * transaction and the lead with it. When it fails the fault is reported and no consent counts; the
 * webhook job and the lead stay.
 * Each job is pushed once the request's transaction has committed (a rolled-back lead sends
 * nothing), and a queue that cannot take it is reported, never shown to the visitor or allowed to
 * lose their lead.
 */
final readonly class LeadConversions
{
    /** The namespace of the UUIDs derived from leads: the same lead gives the same event id, on every retry. */
    private const string EVENT_NAMESPACE = '3d0d7837-8241-49a8-99ff-cfa10faf678b';

    /** How many `_ga_<stream>` cookies are read: a website has one stream, a visitor rarely more. */
    private const int GA_STREAMS_MAX = 4;

    private const int COOKIE_HEADER_MAX = 8192;

    private const int USER_AGENT_MAX = 512;

    private const int PAGE_URL_MAX = 1024;

    /** A longer Referer is not read for the page's path or campaign. */
    private const int REFERER_MAX = 8192;

    /** Only services are held: the website in context is read per call (a controller outlives its request under Octane). */
    public function __construct(private Dispatcher $bus, private LeadAttributions $attributions) {}

    /**
     * Queues, after the request's transaction commits, the lead's handover to the website's webhook
     * (SendLeadWebhook, which reads whether there is one) and its conversion when anything may be sent.
     * The webhook is the website's own software receiving its own leads, like the lead email: it does
     * not wait for the visitor's ads consent, and a browser's do-not-track signal does not stop it.
     * Then keeps where the lead came from, when its page had a click id or a campaign tag.
     */
    public function capture(Request $request, FormSubmission $lead): void
    {
        $siteId = $this->leadSite($request, $lead);
        if ($siteId === null) {
            return;
        }
        $this->afterCommit(new SendLeadWebhook($siteId, $lead->ulid, strtolower($request->getHost()), app()->getLocale()));

        $consent = self::consent($request);
        $conversion = $this->conversion($request, $lead, $siteId, $consent);
        if ($conversion !== null) {
            $this->afterCommit(new SendLeadConversion($conversion));
        }

        $this->attributions->record($siteId, $lead, self::ownPage($request), $consent->ads);
    }

    /** The event id of a lead: the same lead gives the same id, on every retry and to every receiver. */
    public static function eventId(string $leadUlid): string
    {
        return Uuid::v5(Uuid::fromString(self::EVENT_NAMESPACE), 'form_submission:'.$leadUlid)->toRfc4122();
    }

    /** Pushes $job once the request's transaction has committed; a queue fault never reaches the visitor. */
    private function afterCommit(object $job): void
    {
        DB::afterCommit(function () use ($job): void {
            try {
                $this->bus->dispatch($job);
            } catch (Throwable $e) {
                // the visitor's lead is stored and their confirmation shown: a queue fault is ours to see
                report($e);
            }
        });
    }

    /** The website of a stored, non-spam lead posted on one of its own hosts (never a preview); else null. */
    private function leadSite(Request $request, FormSubmission $lead): ?int
    {
        $host = $request->attributes->get(ResolvedHost::class);
        $current = app(CurrentSite::class);
        if ($lead->is_spam || PreviewMode::on() || ! $host instanceof ResolvedHost || ! $current->hasId()) {
            return null;
        }
        $siteId = $current->id();

        return $host->siteId === $siteId && $lead->site_id === $siteId ? $siteId : null;
    }

    /** The conversion this request's lead may send, or null when nothing may be sent. */
    public function from(Request $request, FormSubmission $lead): ?LeadConversion
    {
        $siteId = $this->leadSite($request, $lead);

        return $siteId === null ? null : $this->conversion($request, $lead, $siteId, self::consent($request));
    }

    /** The conversion of $lead on $siteId, with the visitor's $consent (consent()), or null when nothing may be sent. */
    private function conversion(Request $request, FormSubmission $lead, int $siteId, ConsentCookie $consent): ?LeadConversion
    {
        if (self::doNotTrack($request)) {
            return null;
        }

        $cookies = self::cookies($request);
        $gaClientId = self::gaClientId($cookies['_ga'] ?? null);
        if (! $consent->ads && $gaClientId === null) {
            return null;
        }

        $ads = $consent->ads;
        $stored = $lead->getAttribute('created_at');

        return new LeadConversion(
            siteId: $siteId,
            eventId: self::eventId($lead->ulid),
            eventTime: $stored instanceof DateTimeInterface ? $stored->getTimestamp() : now()->getTimestamp(),
            pageUrl: self::pageUrl($request),
            // only Meta and TikTok use it, and only with ads granted: otherwise it is not kept in the job
            userAgent: $ads ? self::userAgent($request) : null,
            analytics: $consent->analytics,
            ads: $ads,
            gaClientId: $gaClientId,
            gaSessions: $gaClientId === null ? [] : self::gaSessions($cookies),
            emailHash: $ads ? LeadHashes::email(Cast::stringOrNull($lead->getAttribute('email'))) : null,
            phoneHash: $ads ? LeadHashes::phone(Cast::stringOrNull($lead->getAttribute('phone'))) : null,
            phoneHashPlus: $ads ? LeadHashes::phoneWithPlus(Cast::stringOrNull($lead->getAttribute('phone'))) : null,
            fbp: $ads ? self::match('/\Afb\.\d\.\d{1,13}\.\d{1,25}\z/', $cookies['_fbp'] ?? null) : null,
            fbc: $ads ? self::match('/\Afb\.\d\.\d{1,13}\.[A-Za-z0-9_.\-]{1,500}\z/', $cookies['_fbc'] ?? null) : null,
            ttp: $ads ? self::match('/\A[A-Za-z0-9_.\-]{1,128}\z/', $cookies['_ttp'] ?? null) : null,
        );
    }

    /** The browser asks not to be tracked (`Sec-GPC: 1` or `DNT: 1`): no consent counts, whatever its cookie says. */
    private static function doNotTrack(Request $request): bool
    {
        return $request->headers->get('Sec-GPC') === '1' || $request->headers->get('DNT') === '1';
    }

    /**
     * The visitor's choice, when it counts for this form: nothing under a do-not-track signal, and
     * nothing unless the cookie answers the notice a page in the form's language (the locale
     * StoreLeadRequest set) shows now. A cookie that grants neither Analytics nor Ads is read with no
     * query.
     */
    private static function consent(Request $request): ConsentCookie
    {
        if (self::doNotTrack($request)) {
            return ConsentCookie::none();
        }
        $consent = ConsentCookie::parse(self::only($request));
        $locale = app()->getLocale();
        $answered = $consent->answering($locale);
        if (! $consent->grantsTracking() || $answered === null) {
            return ConsentCookie::none();
        }
        // resolved per call: the website and its notices are the request's
        $notices = app(ConsentNotices::class);
        $level = DB::transactionLevel();
        try {
            $shown = DB::transaction(static fn (): string => $notices->shown($locale, $notices->tools())['version']);
        } catch (Throwable $e) {
            if (DB::transactionLevel() < $level) {
                // the connection dropped and the lead with it: there is nothing to tell a tool about
                throw $e;
            }
            report($e);

            return ConsentCookie::none();
        }

        return $shown === $answered ? $consent : ConsentCookie::none();
    }

    /**
     * The request's cookies as the browser sent them, read from the Cookie header: these are written
     * by scripts (the platforms' tags, the consent script), so they are neither encrypted nor known by
     * name in advance (`_ga_<stream>`), and the framework's cookie decryption would drop them.
     *
     * @return array<string, string>
     */
    private static function cookies(Request $request): array
    {
        $header = substr((string) $request->headers->get('cookie', ''), 0, self::COOKIE_HEADER_MAX);
        $cookies = [];
        foreach (explode(';', $header) as $pair) {
            $eq = strpos($pair, '=');
            if ($eq === false) {
                continue;
            }
            $name = trim(substr($pair, 0, $eq));
            if ($name !== '' && ! isset($cookies[$name])) {
                $cookies[$name] = trim(substr($pair, $eq + 1));
            }
        }

        return $cookies;
    }

    /**
     * The consent cookie's value, or null (nothing granted). One cookie of a name per host is all a
     * browser keeps, so a second copy can only be planted (a nameless cookie whose value spells the
     * name, which an older browser still takes from a sibling host; over HTTP, one written on the parent
     * domain), and any second copy means no choice:
     *  - over HTTPS, and on a platform subdomain whatever the scheme (where a sibling website could
     *    write the plain name for every other), only the `__Host-` cookie, when exactly one came;
     *  - over plain HTTP on a customer's own domain (ConsentCookie::PLAIN), the copies of both names
     *    together, when exactly one came and it is the plain name: a browser sends no `__Host-` cookie
     *    over HTTP, so one there can only be planted.
     * A Cookie header longer than COOKIE_HEADER_MAX is not read at all: padding could push the
     * visitor's own cookie past any cut and leave a planted one before it.
     */
    private static function only(Request $request): ?string
    {
        $header = (string) $request->headers->get('cookie', '');
        if (strlen($header) > self::COOKIE_HEADER_MAX) {
            return null;
        }
        $found = self::copies($header, ConsentCookie::NAME);
        $host = $request->attributes->get(ResolvedHost::class);
        if ($request->isSecure() || ($host instanceof ResolvedHost && $host->isPlatformSubdomain)) {
            return count($found) === 1 ? $found[0] : null;
        }
        $plain = self::copies($header, ConsentCookie::PLAIN);

        return $found === [] && count($plain) === 1 ? $plain[0] : null;
    }

    /**
     * The values of the cookies named $name in the Cookie $header.
     *
     * @return list<string>
     */
    private static function copies(string $header, string $name): array
    {
        $found = [];
        foreach (explode(';', $header) as $pair) {
            $eq = strpos($pair, '=');
            if ($eq !== false && trim(substr($pair, 0, $eq)) === $name) {
                $found[] = trim(substr($pair, $eq + 1));
            }
        }

        return $found;
    }

    /** The client id in a `_ga` cookie (GA1.1.1234567890.1700000000 → 1234567890.1700000000). */
    private static function gaClientId(?string $value): ?string
    {
        return $value !== null && preg_match('/\AGA\d+\.\d+\.(\d{1,20}\.\d{1,20})\z/', $value, $m) === 1 ? $m[1] : null;
    }

    /**
     * The session id in each `_ga_<stream>` cookie, by stream: GS1.1.<session>.… or GS2.1.s<session>$….
     *
     * @param  array<string, string>  $cookies
     * @return array<string, string>
     */
    private static function gaSessions(array $cookies): array
    {
        $sessions = [];
        foreach ($cookies as $name => $value) {
            if (count($sessions) >= self::GA_STREAMS_MAX) {
                break;
            }
            // a numeric cookie name comes back as an int key
            if (preg_match('/\A_ga_([A-Z0-9]{4,20})\z/', (string) $name, $stream) !== 1) {
                continue;
            }
            if (preg_match('/\AGS1\.\d+\.(\d{1,20})(?:\.|\z)/', $value, $m) === 1 || preg_match('/\AGS2\.\d+\.s(\d{1,20})(?:\$|\z)/', $value, $m) === 1) {
                $sessions[$stream[1]] = $m[1];
            }
        }

        return $sessions;
    }

    /**
     * The page the form was sent from: the Referer when it is a page of this same host, without its
     * query or fragment (a query may carry what a visitor typed elsewhere), else the website's home.
     */
    private static function pageUrl(Request $request): string
    {
        $home = $request->getSchemeAndHttpHost().'/';
        $page = self::ownPage($request);
        if ($page === null) {
            return $home;
        }
        $url = $request->getSchemeAndHttpHost().$page['path'];

        return strlen($url) <= self::PAGE_URL_MAX && preg_match('/[\x00-\x20\x7F]/', $url) === 0 ? $url : $home;
    }

    /**
     * The path and raw query of the Referer when it is a page of this same host (http or https, no
     * user or password, at most 8 KB), else null. The fragment is never read.
     *
     * @return array{path: string, query: string}|null
     */
    private static function ownPage(Request $request): ?array
    {
        $referer = $request->headers->get('referer');
        if (! is_string($referer) || strlen($referer) > self::REFERER_MAX) {
            return null;
        }
        $parts = parse_url($referer);
        if (! is_array($parts) || ! in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || strcasecmp($parts['host'] ?? '', $request->getHost()) !== 0 || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $path = $parts['path'] ?? '/';

        return ['path' => str_starts_with($path, '/') ? $path : '/'.$path, 'query' => $parts['query'] ?? ''];
    }

    private static function userAgent(Request $request): ?string
    {
        $agent = $request->userAgent();
        if (! is_string($agent)) {
            return null;
        }
        $agent = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $agent));

        return $agent === '' ? null : mb_substr($agent, 0, self::USER_AGENT_MAX);
    }

    private static function match(string $pattern, ?string $value): ?string
    {
        return $value !== null && preg_match($pattern, $value) === 1 ? $value : null;
    }
}
