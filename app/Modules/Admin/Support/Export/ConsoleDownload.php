<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Export;

use App\Modules\Admin\Errors\ExportAlreadyRunning;
use App\Modules\Shared\Support\BoundedRead;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * What the downloads of the admin's logs share: who may ask (askedFromPage), one download at a time per
 * person (lock), and the writing of a long file after the request (stream).
 *
 * Only the admin's own page may ask for a file, since asking writes an audit row and starts a long read:
 * a link another website shows (or opens unseen) is refused with the plain 403 page before anything is
 * written. As the form endpoint's check (FormSubmissionController), the browser's `Sec-Fetch-Site`
 * decides: `cross-site` refuses, and so does `same-site` (a sibling host under the same base; a top-level
 * link sends no Origin to tell which sibling); `same-origin` (the screen's own button, a plain link) and
 * `none` (an address the person typed or bookmarked) pass. A browser too old to send that header is taken
 * more strictly than the form takes it: its Origin, or else its Referer, must name the page's host (the
 * admin sends its address under the strict-origin-when-cross-origin policy that AddSecurityHeaders sets),
 * and neither header present refuses.
 */
final class ConsoleDownload
{
    /** The longest one file is written for (10 minutes); past it the file ends as unfinished. */
    public const int MAX_SECONDS = 600;

    /** How long the one-at-a-time lock lasts at most, so a stream that never ran cannot keep it. */
    public const int LOCK_SECONDS = self::MAX_SECONDS + 60;

    /** Refuses a request that is not a GET (405) or was not asked from the admin's own page (403). */
    public static function askedFromPage(Request $request): void
    {
        // a HEAD request would take the lock and write the opening row, yet never run the stream that
        // releases the one and closes the other
        abort_unless($request->isMethod('GET'), 405);
        abort_unless(self::sameOrigin($request), 403);
    }

    /** The lock $key, or the plain «wait» page (429) with $busyKey's sentence. */
    public static function lock(string $key, string $busyKey): Lock
    {
        $lock = Cache::lock($key, self::LOCK_SECONDS);
        if (! $lock->get()) {
            throw new ExportAlreadyRunning($busyKey);
        }

        return $lock;
    }

    /**
     * The file. $write gets the output and the count of rows written so far, by reference (a failure still
     * says how far it got), and returns whether the file is whole; $unfinished writes the last line of a file
     * that failed part way; $finish gets the count and whether it is whole. $lock is let go at the end.
     *
     * @param  Closure(resource, int &$written): bool  $write
     * @param  Closure(resource): void  $unfinished
     * @param  Closure(int, bool): void  $finish
     */
    public static function stream(Lock $lock, string $fileName, Closure $write, Closure $unfinished, Closure $finish): StreamedResponse
    {
        $locale = app()->getLocale();

        return new StreamedResponse(function () use ($lock, $write, $unfinished, $finish, $locale): void {
            // A big log takes longer than a page: no time limit while this file is written (the
            // worker's own limit is put back afterwards, since an Octane worker sets it once when it
            // starts), and the writer is not stopped when the browser goes away, so it can see that
            // and say so in the closing audit row.
            $limit = (int) ini_get('max_execution_time');
            set_time_limit(0);
            $ignored = ignore_user_abort(true);
            $out = fopen('php://output', 'wb');
            $written = 0;
            $complete = false;
            $before = app()->getLocale();
            // the file is in the language the member reads the screen in
            app()->setLocale($locale);
            try {
                if ($out === false) {
                    return;
                }
                try {
                    $complete = $write($out, $written);
                } catch (Throwable $e) {
                    // a search no index serves gives up at the list's time limit, as on the screen
                    if (! ($e instanceof QueryException && BoundedRead::timedOut($e))) {
                        report($e);
                    }
                    // the browser already holds part of the file: its last line says it is not whole
                    $unfinished($out);
                }
            } finally {
                if ($out !== false) {
                    fclose($out);
                }
                try {
                    /** @var int $written */
                    $finish($written, $complete);
                } finally {
                    $lock->release();
                    app()->setLocale($before);
                    ignore_user_abort((bool) $ignored);
                    set_time_limit($limit);
                }
            }
        }, 200, [
            'Content-Type' => 'text/csv; charset=UTF-16LE',
            'Content-Disposition' => 'attachment; filename="'.$fileName.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /**
     * Whether the admin's own page asked: `Sec-Fetch-Site` same-origin or none; with no such
     * header (an old browser), an Origin, else a Referer, on the same host.
     */
    private static function sameOrigin(Request $request): bool
    {
        $fetchSite = strtolower(trim((string) $request->headers->get('Sec-Fetch-Site')));
        if ($fetchSite !== '') {
            return in_array($fetchSite, ['same-origin', 'none'], true);
        }
        $origin = trim((string) $request->headers->get('Origin'));
        $from = $origin !== '' ? $origin : trim((string) $request->headers->get('Referer'));
        $parts = $from === '' ? false : parse_url($from);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        // the whole origin must match: scheme, host and port, not the host alone
        return $scheme === strtolower($request->getScheme())
            && strcasecmp(rtrim($parts['host'], '.'), rtrim($request->getHost(), '.')) === 0
            && (int) $port === (int) $request->getPort();
    }
}
