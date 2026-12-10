<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Leads;

use App\Modules\Forms\Models\FormSubmission;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Keeps where a lead came from (`lead_attributions`), read from the address of the website's own page
 * the form was sent from: the ad platforms' click ids (gclid, fbclid, ttclid) and the campaign tags
 * (utm_source … utm_content). No cookie, no script: the page the visitor landed on from an ad carries
 * them, and the form on that page posts with it as its Referer. LeadConversions decides whether the
 * lead counts (stored, not spam, the website's own host, never a preview) and hands over the page
 * only when it is one of the same host.
 *
 *  - Only the five utm keys and the page's path are kept (last_touch); no host, no other query key
 *    (a query may carry what a visitor typed elsewhere), no fragment. Each value is UTF-8, without
 *    control characters, at most 255 characters; the path at most 512, else left out.
 *  - A click id is kept only in the shape its column allows, else left out, and only when the visitor
 *    had granted ads consent: without it the id could never go to its platform, so it is not kept.
 *  - Neither a click id nor a utm key → no row.
 *  - first_touch stays empty: keeping the visit's first campaign needs a cookie, which needs the
 *    visitor's consent first.
 *
 * One insert, in the request's own site transaction, inside a savepoint: a refused row rolls back to
 * the savepoint, so the transaction (and the visitor's lead in it) carries on. A failure is logged
 * without the values and never reaches the visitor.
 */
final readonly class LeadAttributions
{
    public const array UTM_KEYS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'];

    public const array CLICK_IDS = ['gclid', 'fbclid', 'ttclid'];

    public const int VALUE_MAX = 255;

    public const int PATH_MAX = 512;

    /**
     * Stores the lead's source, when its page had one.
     *
     * @param  array{path: string, query: string}|null  $page  the same-host page the form was sent from
     */
    public function record(int $siteId, FormSubmission $lead, ?array $page, bool $adsConsent): void
    {
        try {
            $source = self::source($page);
            if ($source !== null && ! $adsConsent) {
                $source['click_ids'] = array_fill_keys(self::CLICK_IDS, null);
                // with the click ids gone, a page without a campaign tag has no source left (its path alone is none)
                $source = array_intersect_key($source['last_touch'], array_flip(self::UTM_KEYS)) === [] ? null : $source;
            }
            // never outside the request's site transaction: with no transaction there is no site in the database's context
            if ($source === null || DB::transactionLevel() === 0) {
                return;
            }
            DB::transaction(fn (): bool => LeadAttribution::query()->insert([
                'site_id' => $siteId,
                'form_submission_id' => $lead->getKey(),
                ...$source['click_ids'],
                'last_touch' => json_encode($source['last_touch'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'consent_ads' => $adsConsent,
                'event_id' => LeadConversions::eventId($lead->ulid),
            ]));
        } catch (Throwable $e) {
            // the values (and the statement, which carries them) are the visitor's: only what failed is logged
            Log::warning('A lead\'s source was not stored.', [
                'site_id' => $siteId,
                'exception' => $e::class,
                'sqlstate' => $e instanceof QueryException ? $e->getCode() : null,
            ]);
        }
    }

    /**
     * The click ids and last touch of a page, or null when it carries neither a click id nor a utm key.
     *
     * @param  array{path: string, query: string}|null  $page
     * @return array{click_ids: array{gclid: ?string, fbclid: ?string, ttclid: ?string}, last_touch: array<string, string>}|null
     */
    public static function source(?array $page): ?array
    {
        if ($page === null || $page['query'] === '') {
            return null;
        }
        parse_str($page['query'], $query);

        $clickIds = [];
        foreach (self::CLICK_IDS as $key) {
            $value = $query[$key] ?? null;
            $clickIds[$key] = is_string($value) && preg_match('/\A[A-Za-z0-9_.\-]{1,255}\z/', $value) === 1 ? $value : null;
        }

        $touch = [];
        foreach (self::UTM_KEYS as $key) {
            $value = self::clean($query[$key] ?? null);
            if ($value !== null) {
                $touch[$key] = $value;
            }
        }

        if ($touch === [] && array_filter($clickIds) === []) {
            return null;
        }

        $path = $page['path'];
        if (strlen($path) <= self::PATH_MAX && mb_check_encoding($path, 'UTF-8') && preg_match('/[\x00-\x20\x7F]/', $path) === 0) {
            $touch['path'] = $path;
        }

        return ['click_ids' => $clickIds, 'last_touch' => $touch];
    }

    /** A tag's value: UTF-8 kept as it is, control characters taken out, trimmed, cut to 255 characters; else null. */
    private static function clean(mixed $value): ?string
    {
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            return null;
        }
        $value = trim((string) preg_replace('/\p{Cc}+/u', '', $value));

        return $value === '' ? null : rtrim(mb_substr($value, 0, self::VALUE_MAX));
    }
}
