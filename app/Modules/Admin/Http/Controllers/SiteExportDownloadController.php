<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Models\SiteExport;
use App\Modules\Admin\Support\SiteExport\SiteExportAccess;
use App\Modules\Admin\Support\SiteExport\SiteExportStorage;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Models\Site;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * «Tải về» in «Dữ liệu & Phục hồi»: the website's content file, for whoever may take the content out now
 * (SiteExportAccess, asked again whatever the screen showed) and never in a support session.
 *
 * The export is looked up by its ulid in the current website (the model's site scope + RLS: another
 * website's finds nothing). One of this website whose file is not offered now leads back to the screen,
 * which says so. The audit row is written first, in the request's own transaction: without it no address
 * goes out. Then a 302 to the object, signed for a minute and answering as a download; the store reads
 * the time when the download starts, so a slow one still ends. That address is in the answer's header only.
 */
final class SiteExportDownloadController
{
    public function __invoke(Request $request, string $ulid, SiteExportAccess $access, SupportSession $support, CurrentSite $current): RedirectResponse
    {
        $user = Auth::user();
        abort_unless($user instanceof User && $access->allows($user), 403);
        $support->forbid();
        // a HEAD request would write a download that never was
        abort_unless($request->isMethod('GET'), 405);

        $export = SiteExport::query()->where('ulid', strtoupper($ulid))
            ->first(['id', 'site_id', 'ulid', 'format', 'status', 'day', 'storage_key', 'expires_at']);
        abort_if($export === null, 404);
        if (! $export->isDownloadable() || $export->storage_key === null) {
            return redirect()->route('admin.settings.backup')->with('site_export.notice', __('site_export.screen.gone'));
        }

        Audit::recordOrFail('settings.content_export.downloaded', [
            'auditable_type' => SiteExport::class,
            'auditable_id' => $export->id,
            'meta' => ['format' => $export->format],
        ]);

        $site = Str::limit(Str::slug(Cast::string(Site::query()->whereKey($current->id())->value('name'))), 60, '');

        return redirect()->away(SiteExportStorage::link($export->storage_key, ($site === '' ? 'website' : $site).'-'.$export->day.'.zip'))
            ->withHeaders(['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer']);
    }
}
