<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Support\Leads\LeadCsvExport;
use App\Modules\Admin\Support\Leads\LeadExportTicket;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Forms\Models\Form;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * The download behind «Tải tệp về máy» in «Khách liên hệ». The dialog checked the member's password
 * (or code) and issued a one-time ticket; this opens it, once, for that member on that website, and
 * streams the CSV of the filter the ticket holds (LeadCsvExport).
 *
 * Asked again here, whatever the ticket says: the plan has «Khách liên hệ», the member manages leads
 * (forms.manage), and this is not a support session (staff never take a file of visitors' personal
 * data on a member's behalf). The audit row (who, which filter, never the search text) is written
 * in the request's own transaction before the first byte: when it cannot be written, no file goes
 * out. A second row, once the file is written, says how many leads it held.
 *
 * One download at a time per member, whatever the website, and one per website, whoever asks: two
 * locks, taken before the ticket is spent and let go when the file ends (or when its audit row cannot
 * be written). A second ask while one runs goes back to the list, which says so, and writes nothing;
 * its ticket still opens the file until it expires. The locks last LeadCsvExport::MAX_SECONDS plus a
 * minute at most, so a stream that never ran cannot keep them; the file itself stops at MAX_SECONDS
 * with its «unfinished» line.
 */
final class LeadExportController
{
    /** How long the locks last at most: the file's own time cap and a minute more. */
    public const int LOCK_SECONDS = LeadCsvExport::MAX_SECONDS + 60;

    /** The member's lock: named by their ulid, never their database id. */
    public static function memberLockKey(User $user): string
    {
        return 'lead-export-running:member:'.$user->ulid;
    }

    /** The website's lock (a key of the server's cache, never shown). */
    public static function siteLockKey(int $siteId): string
    {
        return 'lead-export-running:site:'.$siteId;
    }

    public function __invoke(Request $request, string $token, CurrentSite $current, Entitlement $entitlement, SupportSession $support, SiteTime $time, Tenancy $tenancy, LeadCsvExport $export): StreamedResponse|RedirectResponse
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);
        abort_unless(in_array('contacts', $entitlement->entitledModuleKeys(), true), 403);
        abort_unless(Gate::allows('forms.manage'), 403);
        $support->forbid();
        // a HEAD request would spend the ticket, take the locks and write the opening row, yet never run
        // the stream that lets go of them
        abort_unless($request->isMethod('GET'), 405);

        $siteId = $current->id();
        $locks = self::begin($user, $siteId);
        if ($locks === null) {
            return redirect()->route('admin.forms.index')->with('leads.notice', __('leads.export_running'));
        }
        try {
            return $this->download($token, $user, $siteId, $locks, $time, $tenancy, $export);
        } catch (Throwable $e) {
            self::end($locks);

            throw $e;
        }
    }

    /**
     * The file, or the way back to the list when the ticket opens nothing. The locks are let go here in
     * the second case, and by the stream in the first; when this throws, by the caller.
     *
     * @param  list<Lock>  $locks
     */
    private function download(string $token, User $user, int $siteId, array $locks, SiteTime $time, Tenancy $tenancy, LeadCsvExport $export): StreamedResponse|RedirectResponse
    {
        $filter = LeadExportTicket::take($token, $user, $siteId);
        if ($filter === null) {
            self::end($locks);

            return redirect()->route('admin.forms.index')->with('leads.notice', __('leads.export_expired'));
        }

        $keys = Form::query()->whereIn('ulid', array_slice($filter['forms'], 0, 50))->orderBy('id')->limit(50)->pluck('key')->all();
        Audit::recordOrFail('forms.leads.exported', ['meta' => [
            'tab' => $filter['tab'],
            'forms' => array_values(array_map(fn (mixed $key): string => Cast::string($key), $keys)),
            'when' => $filter['when'],
            'from' => $filter['from'],
            'to' => $filter['to'],
            'search' => trim($filter['search']) !== '',
        ]]);

        $locale = app()->getLocale();
        $name = LeadCsvExport::fileName($time);

        return new StreamedResponse(function () use ($export, $tenancy, $siteId, $filter, $locale, $locks): void {
            // A big list takes longer than a page: no time limit while this file is written (the
            // worker's own limit is put back afterwards, since an Octane worker sets it once when it
            // starts), and the writer is not stopped when the browser goes away, so it can see that
            // and say so in the closing audit row.
            $limit = (int) ini_get('max_execution_time');
            set_time_limit(0);
            $ignored = ignore_user_abort(true);
            $out = fopen('php://output', 'wb');
            $written = 0;
            $complete = false;
            try {
                if ($out === false) {
                    return;
                }
                try {
                    $complete = $export->write($siteId, $filter, $locale, $out, $written);
                } catch (Throwable $e) {
                    report($e);
                    // the browser already holds part of the file: its last line says it is not whole
                    $export->unfinished($out);
                }
            } finally {
                if ($out !== false) {
                    fclose($out);
                }
                try {
                    $tenancy->enter($siteId, fn () => Audit::record('forms.leads.export_finished', ['meta' => [
                        'rows' => $written,
                        'complete' => $complete,
                    ]]));
                } finally {
                    ignore_user_abort((bool) $ignored);
                    set_time_limit($limit);
                    self::end($locks);
                }
            }
        }, 200, [
            'Content-Type' => 'text/csv; charset=UTF-16LE',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /**
     * Both locks, or null when one is held (the other is let go again).
     *
     * @return list<Lock>|null
     */
    private static function begin(User $user, int $siteId): ?array
    {
        $taken = [];
        try {
            foreach ([self::memberLockKey($user), self::siteLockKey($siteId)] as $key) {
                $lock = Cache::lock($key, self::LOCK_SECONDS);
                // listed before it is asked for: when the cache takes it and the answer is lost, it is let
                // go too (letting go of a lock somebody else holds does nothing)
                $taken[] = $lock;
                if (! $lock->get()) {
                    self::end($taken);

                    return null;
                }
            }
        } catch (Throwable $e) {
            self::end($taken);

            throw $e;
        }

        return $taken;
    }

    /**
     * Let go of each lock on its own: one the cache cannot release now is reported and expires by itself.
     *
     * @param  list<Lock>  $locks
     */
    private static function end(array $locks): void
    {
        foreach ($locks as $lock) {
            try {
                $lock->release();
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
