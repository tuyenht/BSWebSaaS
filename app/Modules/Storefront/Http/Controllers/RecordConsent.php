<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Http\Controllers;

use App\Modules\Shared\Support\Cast;
use App\Modules\Storefront\Support\VisitorLimit;
use App\Modules\Storefront\Tracking\Consent\ConsentChoiceTally;
use App\Modules\Storefront\Tracking\Consent\ConsentNotices;
use App\Modules\Storefront\Tracking\Consent\ConsentRecord;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * One consent choice of a website's visitor, sent by the website's own script: a JSON body
 *
 *     {"visitor_key": "…", "locale": "vi", "version": "2026-12-09", "source": "banner", "gpc": false,
 *      "choices": {"analytics": true, "ads": false, "functional": true}}
 *
 * stored as one consent_records row of the host's website (never one named in the body). Public like
 * /_click: no session, no cookie, no CSRF token. Answers, in this order:
 *  - 429 for an address past its limit across every website (MAX_ATTEMPTS_PER_ADDRESS) or on this
 *    website (MAX_ATTEMPTS); otherwise the request counts against both before anything else is
 *    looked at, so a refused or oversized body is not a free try;
 *  - 403 for a request the browser marks as sent from another site (Sec-Fetch-Site). A request
 *    bringing the session cookie is taken like any other: nothing of the session is read, and a
 *    visitor who has just sent a form must still be able to change or withdraw a choice at once;
 *  - 413 for a body over MAX_BODY, by its Content-Length and by reading no further than one byte
 *    past it;
 *  - 422 for a body that is not exactly the shape above: visitor_key a random base64url string of
 *    22–64 characters, the three groups each a boolean, gpc a boolean, source one of
 *    ConsentRecord::SOURCES, no other field — or whose (locale, version) answers no notice of the
 *    website (ConsentNotices::answered()): what its pages of that language show now, words and
 *    tools in use (the platform's version is recorded on first use); or, for a withdrawal (nothing
 *    granted), any earlier notice of that language, so a page opened before a newer notice can
 *    still take consent back. Under any other version nothing is granted and the answer is 422, yet
 *    what the choice takes back from the visitor's latest record is stored (takenBack()): that row
 *    stands under the notice the consent was given for, so the page's own need not be known.
 *    The website's script writes a grant only once this answered 204;
 *  - 204 otherwise. A choice equal to the visitor's latest one (same notice, choices and gpc) made
 *    within DEDUPE_SECONDS stores nothing; any other is one new row (at most
 *    `storefront.consent_rows_per_site_per_hour` a website an hour: past it 429; what the choice
 *    takes back from the visitor's latest record is stored all the same), counted in the website's daily
 *    tally (ConsentChoiceTally) in the same transaction.
 * The address is a rate-limit key only: no IP, no user agent is stored. The platform console's host
 * resolves to no website and answers 404 (SetCurrentSite) before this runs.
 */
final readonly class RecordConsent
{
    /** Where the website's script sends a choice. */
    public const string PATH = '/_consent';

    /** Choices one visitor may send to one website a minute (VisitorLimit; mobile carriers put many visitors behind one address). */
    public const int MAX_ATTEMPTS = 30;

    /** Choices one known address may send across every website a minute (one host header per website is free to pick). */
    public const int MAX_ATTEMPTS_PER_ADDRESS = 90;

    /** Longest body read: the fields above with room to spare. */
    public const int MAX_BODY = 1024;

    /** A choice equal to the visitor's latest one within this many seconds is not stored again. */
    public const int DEDUPE_SECONDS = 600;

    private const string VISITOR_KEY = '/\A[A-Za-z0-9_-]{22,64}\z/';

    private const array FIELDS = ['choices', 'gpc', 'locale', 'source', 'version', 'visitor_key'];

    /** The current site arrives per call, never through the constructor: it is request-scoped (Octane). */
    public function __invoke(Request $request, CurrentSite $site, ConsentNotices $notices, ConsentChoiceTally $tally): Response
    {
        if (VisitorLimit::waitEverywhere($request, 'consent-ip:', self::MAX_ATTEMPTS_PER_ADDRESS) > 0
            || VisitorLimit::wait($request, 'consent:'.$site->id().':', self::MAX_ATTEMPTS) > 0) {
            return response()->noContent(Response::HTTP_TOO_MANY_REQUESTS);
        }

        $fetchSite = $request->headers->get('Sec-Fetch-Site');
        if ($fetchSite !== null && $fetchSite !== 'same-origin') {
            return response()->noContent(Response::HTTP_FORBIDDEN);
        }

        $body = (int) $request->headers->get('Content-Length', '0') > self::MAX_BODY ? null : $this->read($request);
        if ($body === null) {
            return response()->noContent(Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        $choice = $this->parse($body);
        if ($choice === null) {
            return response()->noContent(Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $withdrawal = ! in_array(true, $choice['choices'], true);
        $notice = $notices->answered($choice['locale'], $choice['version'], $withdrawal);
        if ($notice === null) {
            // nothing is granted, yet the part taken back holds
            $this->lockVisitor($site->id(), $choice['visitor_key']);
            $row = $this->takenBack($choice);
            if ($row !== null) {
                $this->store($choice, $row, $tally);
            }

            return response()->noContent(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->lockVisitor($site->id(), $choice['visitor_key']);
        if (! $this->repeatsLatest($choice, $notice->id)) {
            $row = $this->storable($site->id(), $choice, $notice->id);
            if ($row === null) {
                return response()->noContent(Response::HTTP_TOO_MANY_REQUESTS);
            }
            $this->store($choice, $row, $tally);
            if ($row['choices'] !== $choice['choices']) {
                return response()->noContent(Response::HTTP_TOO_MANY_REQUESTS);   // the group it adds is not granted
            }
        }

        return response()->noContent();
    }

    /** One visitor's choices are taken one at a time, so two equal requests sent together store once. */
    private function lockVisitor(int $siteId, string $visitorKey): void
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['consent:'.$siteId.':'.$visitorKey]);
    }

    /**
     * Stores the record $row of $choice, counted in the same transaction, so the two commit or roll back together.
     *
     * @param  array{visitor_key: string, gpc: bool}  $choice
     * @param  array{notice_id: int, choices: array{analytics: bool, ads: bool, functional: bool}, source: string}  $row
     */
    private function store(array $choice, array $row, ConsentChoiceTally $tally): void
    {
        $record = ConsentRecord::query()->create([
            'visitor_key' => $choice['visitor_key'],
            'notice_id' => $row['notice_id'],
            'choices' => $row['choices'],
            'gpc' => $choice['gpc'],
            'source' => $row['source'],
        ]);
        $tally->record($record->id);
    }

    /** The body, read from its stream no further than one byte past MAX_BODY; null when it is longer. */
    private function read(Request $request): ?string
    {
        $body = stream_get_contents($request->getContent(true), self::MAX_BODY + 1);
        if ($body === false) {
            return '';
        }

        return strlen($body) <= self::MAX_BODY ? $body : null;
    }

    /**
     * The choice in $body when it has exactly the expected fields, each of the expected type.
     *
     * @return array{visitor_key: string, locale: string, version: string, choices: array{analytics: bool, ads: bool, functional: bool}, gpc: bool, source: string}|null
     */
    private function parse(string $body): ?array
    {
        $json = json_decode($body, true, 4);
        if (! is_array($json) || array_is_list($json)) {
            return null;
        }
        $fields = array_keys($json);
        sort($fields);
        if ($fields !== self::FIELDS) {
            return null;
        }

        ['visitor_key' => $key, 'locale' => $locale, 'version' => $version, 'choices' => $choices, 'gpc' => $gpc, 'source' => $source] = $json;
        if (! is_string($key) || preg_match(self::VISITOR_KEY, $key) !== 1
            || ! is_string($locale) || preg_match(ConsentNotices::LOCALE, $locale) !== 1
            || ! is_string($version) || preg_match(ConsentNotices::VERSION, $version) !== 1
            || ! is_bool($gpc)
            || ! is_string($source) || ! in_array($source, ConsentRecord::SOURCES, true)
            || ! is_array($choices)) {
            return null;
        }
        $groups = array_keys($choices);
        sort($groups);
        $known = ConsentRecord::GROUPS;
        sort($known);
        if ($groups !== $known) {
            return null;
        }
        $canonical = [];
        foreach (ConsentRecord::GROUPS as $group) {
            if (! is_bool($choices[$group])) {
                return null;
            }
            $canonical[$group] = $choices[$group];
        }

        /** @var array{analytics: bool, ads: bool, functional: bool} $canonical */
        return ['visitor_key' => $key, 'locale' => $locale, 'version' => $version, 'choices' => $canonical, 'gpc' => $gpc, 'source' => $source];
    }

    /**
     * What to record for $choice, null for no record. Past the website's hourly ceiling only what the choice takes
     * back is taken (takenBack()), as the website's script does at once whatever the answer. A choice that adds no
     * group is then recorded as it was sent. The first time the ceiling is passed in an hour is written to the log.
     *
     * @param  array{visitor_key: string, choices: array{analytics: bool, ads: bool, functional: bool}, source: string}  $choice
     * @return array{notice_id: int, choices: array{analytics: bool, ads: bool, functional: bool}, source: string}|null
     */
    private function storable(int $siteId, array $choice, int $noticeId): ?array
    {
        $ceiling = Cast::int(config('storefront.consent_rows_per_site_per_hour'));
        $asked = ['notice_id' => $noticeId, 'choices' => $choice['choices'], 'source' => $choice['source']];
        $count = RateLimiter::hit('consent-rows:'.$siteId, 3600);
        if ($count <= $ceiling) {
            return $asked;
        }
        if ($count === $ceiling + 1) {
            Log::warning('A website reached its hourly ceiling of consent records; new grants wait for the next hour.', ['site_id' => $siteId, 'ceiling' => $ceiling]);
        }
        $taken = $this->takenBack($choice);

        return $taken !== null && $taken['choices'] === $choice['choices'] ? $asked : $taken;
    }

    /**
     * The withdrawal inside $choice: what the visitor's latest record still allows once the groups $choice says no
     * to are gone, under the notice that consent was given for (a group $choice adds is in force under none). Null
     * when it takes nothing back. A group is taken back once for each grant stored, so the hourly ceiling bounds these
     * too; withdrawals that began before a grant and waited for its lock may each add a row (created_at is the start of
     * the transaction), which MAX_ATTEMPTS bounds.
     *
     * @param  array{visitor_key: string, choices: array{analytics: bool, ads: bool, functional: bool}}  $choice
     * @return array{notice_id: int, choices: array{analytics: bool, ads: bool, functional: bool}, source: string}|null
     */
    private function takenBack(array $choice): ?array
    {
        /** @var ConsentRecord|null $latest */
        $latest = ConsentRecord::query()
            ->select(['notice_id', 'choices'])
            ->where('visitor_key', $choice['visitor_key'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
        if ($latest === null) {
            return null;
        }
        $choices = $choice['choices'];
        $takesBack = false;
        foreach (ConsentRecord::GROUPS as $group) {
            $granted = ($latest->choices[$group] ?? false) === true;
            $takesBack = $takesBack || ($granted && ! $choices[$group]);
            $choices[$group] = $granted && $choices[$group];
        }

        return $takesBack ? ['notice_id' => $latest->notice_id, 'choices' => $choices, 'source' => 'withdraw'] : null;
    }

    /**
     * Whether the visitor's latest record, made within DEDUPE_SECONDS, already says this: same
     * notice, same choices, same gpc (the source may differ: the state is what is kept). Only the
     * latest counts, so going back to an earlier choice is always stored.
     *
     * @param  array{visitor_key: string, choices: array{analytics: bool, ads: bool, functional: bool}, gpc: bool}  $choice
     */
    private function repeatsLatest(array $choice, int $noticeId): bool
    {
        // the database's clock, the one that wrote created_at; the site_id comes from the model's scope
        /** @var ConsentRecord|null $latest */
        $latest = ConsentRecord::query()
            ->select(['notice_id', 'choices', 'gpc'])
            ->where('visitor_key', $choice['visitor_key'])
            ->whereRaw('created_at > now() - make_interval(secs => ?)', [self::DEDUPE_SECONDS])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
        if ($latest === null) {
            return false;
        }

        $stored = [];
        foreach (ConsentRecord::GROUPS as $group) {
            $stored[$group] = $latest->choices[$group] ?? null;
        }

        return $latest->notice_id === $noticeId && $latest->gpc === $choice['gpc'] && $stored === $choice['choices'];
    }
}
