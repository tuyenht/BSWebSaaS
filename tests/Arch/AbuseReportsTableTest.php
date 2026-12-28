<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/*
 * The abuse reports have no row-level security, and the owner of a reported website must never learn who
 * reported it: so the table and its model are named in the Signup module only, never by the admin, the
 * website's pages, its activity log or its exports.
 */

/** Whether $source names the abuse reports table, its model or the class that reads it. */
function namesAbuseReports(string $source): bool
{
    return preg_match('/\babuse_reports\b|\bAbuseReports?\b/', $source) === 1;
}

it('names the abuse reports in the Signup module only', function (): void {
    $elsewhere = [];
    $inside = 0;
    $files = Finder::create()->files()->in([app_path(), base_path('routes'), base_path('themes'), resource_path()])->name(['*.php', '*.js']);
    foreach ($files as $file) {
        if (! namesAbuseReports($file->getContents())) {
            continue;
        }
        $path = str_replace(base_path().'/', '', (string) $file->getRealPath());
        if (str_starts_with($path, 'app/Modules/Signup/')) {
            $inside++;
        } else {
            $elsewhere[] = $path;
        }
    }

    // the schedule's comment names the table it empties
    expect(array_values(array_diff($elsewhere, ['routes/console.php'])))->toBe([])
        ->and($inside)->toBeGreaterThan(3);
});

it('sees the table and the model however they are named', function (string $source): void {
    expect(namesAbuseReports($source))->toBeTrue();
})->with([
    'query builder' => ["DB::table('abuse_reports')->get();"],
    'raw SQL' => ['select 1 from public.abuse_reports r'],
    'the model' => ['AbuseReport::query()'],
    'an import' => ['use App\Modules\Signup\Models\AbuseReport;'],
]);
