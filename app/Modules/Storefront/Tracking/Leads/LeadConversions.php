<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Leads;

use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PreviewMode;
use App\Modules\Storefront\Tracking\Consent\ConsentCookie;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\ResolvedHost;
use DateTimeInterface;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;
use Throwable;

/**
 * Turns a lead a visitor really sent from a website's form into one «lead» conversion for the
 * website's tracking tools (SendLeadConversion), from the request that posted it. The page is kept at
 * the edge, one copy for every visitor, so the request is the only place that knows this visitor:
 *
 *  - Only a stored, non-spam lead, posted on a website's own host (never a preview), counts.
 *  - A browser that asks not to be tracked (`Sec-GPC: 1` or `DNT: 1`) sends nothing, whatever its
 *    consent cookie says: the rule the tags follow in the browser (GoogleTag).
 *  - Consent comes from the `bs_consent` cookie (ConsentCookie). Ads need its ads digit: only then are
 *    the email and phone hashed (LeadHashes) and the `_fbp`, `_fbc` and `_ttp` cookies taken. Google
 *    Analytics needs analytics consent and the `_ga` cookie; a website in consent mode «off» grants
 *    analytics alone, which the job reads with the website's tools, so the `_ga` ids ride along here.
 *  - Nothing that could be sent → nothing is queued.
 *
 * No query: everything comes from the request and the lead already in memory. The job is pushed once
 * the request's transaction has committed (a rolled-back lead sends nothing), and a queue that cannot
 * take it is reported, never shown to the visitor or allowed to lose their lead.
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

    /** Only the bus is held: the website in context is read per call (a controller outlives its request under Octane). */
    public function __construct(private Dispatcher $bus) {}

    /** Queues the lead's conversion, after the request's transaction commits, when anything may be sent. */
    public function capture(Request $request, FormSubmission $lead): void
    {
        $conversion = $this->from($request, $lead);
        if ($conversion === null) {
            return;
        }

        DB::afterCommit(function () use ($conversion): void {
            try {
                $this->bus->dispatch(new SendLeadConversion($conversion));
            } catch (Throwable $e) {
                // the visitor's lead is stored and their confirmation shown: a queue fault is ours to see
                report($e);
            }
        });
    }

    /** The conversion this request's lead may send, or null when nothing may be sent. */
    public function from(Request $request, FormSubmission $lead): ?LeadConversion
    {
        $host = $request->attributes->get(ResolvedHost::class);
        $current = app(CurrentSite::class);
        if ($lead->is_spam || PreviewMode::on() || ! $host instanceof ResolvedHost || ! $current->hasId()) {
            return null;
        }
        $siteId = $current->id();
        if ($host->siteId !== $siteId || $lead->site_id !== $siteId) {
            return null;
        }
        if ($request->headers->get('Sec-GPC') === '1' || $request->headers->get('DNT') === '1') {
            return null;
        }

        $cookies = self::cookies($request);
        $consent = ConsentCookie::parse($cookies[ConsentCookie::NAME] ?? null);
        $gaClientId = self::gaClientId($cookies['_ga'] ?? null);
        if (! $consent->ads && $gaClientId === null) {
            return null;
        }

        $ads = $consent->ads;
        $stored = $lead->getAttribute('created_at');

        return new LeadConversion(
            siteId: $siteId,
            eventId: Uuid::v5(Uuid::fromString(self::EVENT_NAMESPACE), 'form_submission:'.$lead->ulid)->toRfc4122(),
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
        $referer = $request->headers->get('referer');
        if (! is_string($referer)) {
            return $home;
        }
        $parts = parse_url($referer);
        if (! is_array($parts) || ! in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || strcasecmp($parts['host'] ?? '', $request->getHost()) !== 0 || isset($parts['user']) || isset($parts['pass'])) {
            return $home;
        }
        $path = $parts['path'] ?? '/';
        $url = $request->getSchemeAndHttpHost().(str_starts_with($path, '/') ? $path : '/'.$path);

        return strlen($url) <= self::PAGE_URL_MAX && preg_match('/[\x00-\x20\x7F]/', $url) === 0 ? $url : $home;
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
