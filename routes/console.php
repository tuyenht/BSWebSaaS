<?php

use App\Modules\Monitoring\Support\LockOptionalEventMutex;
use App\Modules\Rbac\Actions\PurgeTrashedRoles;
use App\Modules\Rbac\Models\Role;
use App\Modules\Shared\Support\Cast;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Every overlap lock names how long it lasts: at most half an hour for a task that runs several times an
// hour (ten minutes when it runs every minute), less than the wait for the next run for the others. A run
// cut short by a restart leaves its lock behind; it lapses by itself and the task goes on.

// Empty each site's media Trash of masters older than the retention window (config
// media.trash_retention_days). Runs on the `scheduler` container (docker compose schedule:work).
Schedule::command('media:purge-trash')->daily()->withoutOverlapping(720);

// Delete the uploads left in the staging folder that never became a library file, once over an hour
// old (SweepStagedUploads). Off the hour, beside none of the hourly jobs.
Schedule::command('media:sweep-staged')->hourlyAt(40)->withoutOverlapping(30);

// Empty each site's menu trash of items removed more than 30 days ago (MenuRules::TRASH_DAYS),
// each with its whole branch. Runs on the `scheduler` container (docker compose schedule:work).
Schedule::command('menus:purge-trash')->daily()->withoutOverlapping(720);

// Empty each site's product Trash of products removed more than 30 days ago (ProductTrash::DAYS).
Schedule::command('products:purge-trash')->daily()->withoutOverlapping(720);

// Empty each site's post and page Trash of entries removed more than 30 days ago (config
// cms.trash_retention_days, EntryTrash).
Schedule::command('entries:purge-trash')->daily()->withoutOverlapping(720);

// Empty each site's redirect Trash of redirects removed more than 30 days ago (Redirect::TRASH_DAYS).
Schedule::command('redirects:purge-trash')->daily()->withoutOverlapping(720);

// Delete Livewire's temporary uploads stored over a day ago (the redirect import's CSV files, on their
// own local disk: config/livewire.php), so a file sent and never read does not stay on the server.
Schedule::command('uploads:purge-temporary')->hourly()->withoutOverlapping(55);

// Empty each site's «Khách liên hệ» Trash of leads moved there more than 30 days ago (LeadTrash::DAYS),
// with their search words and the bell's notices of them.
Schedule::command('leads:purge-trash')->daily()->withoutOverlapping(720);

// Delete each site's leads older than its «Thời hạn lưu giữ liên hệ» (LeadRetention: 12/24/36 months,
// 24 when never set, none for «Không tự xóa»; a shortened period waits 7 days) and its spam sent and
// last changed over 30 days ago, with their search words and the bell's notices of them.
Schedule::command('leads:purge-old')->daily()->withoutOverlapping(720);

// Take the CVs whose keeping period has ended off their lead, then delete every file that has left its
// lead (those, a CV a member deleted, and the files of leads that are gone): the object first, then the
// row (SweepLeadFiles). Hourly, so an erased visitor's CV does not outlive the erase by more than an hour.
Schedule::command('forms:sweep-files')->hourly()->withoutOverlapping(55);

// Delete the lead-file objects no row names (a request killed after writing a file and before
// committing leaves one, which neither the sweeper nor an erase can reach), once over an hour old
// (ReconcileLeadFiles). Daily, off the hour so it never runs beside the hourly sweeper.
Schedule::command('forms:reconcile-files')->dailyAt('03:30')->withoutOverlapping(720);

// Delete the files of website exports 24 hours after they were made, and mark failed an export no job
// ends any more (SweepSiteExports).
Schedule::command('exports:sweep')->hourlyAt(25)->withoutOverlapping(30);

// Empty each site's role trash of custom roles removed more than 30 days ago (Role::TRASH_DAYS).
// --days=0 empties it now (before rolling back the migration that added the trash).
Artisan::command('roles:purge-trash {--days='.Role::TRASH_DAYS.' : how many days a role stays in the trash}', function (PurgeTrashedRoles $purge): int {
    $raw = $this->option('days');
    if (! (is_int($raw) && $raw >= 0) && ! (is_string($raw) && preg_match('/^\d{1,5}$/', $raw) === 1)) {
        $this->error('--days must be a whole number of days, 0 or more.');

        return 1;
    }
    $days = (int) $raw;
    ['purged' => $purged, 'held' => $held] = $purge->handle($days);
    $this->info("Purged {$purged} role(s) left in the trash over {$days} day(s).");
    if ($held > 0) {
        $this->warn("Kept {$held} role(s) in the trash: someone still holds them (role ids in the log).");
    }

    return 0;
})->purpose('Delete for good the custom roles left in the trash longer than the retention window');
Schedule::command('roles:purge-trash')->daily()->withoutOverlapping(720);

// Re-count every category's posts and products and correct a drifted total (logged per drift).
// 20:15 UTC is 03:15 in Vietnam: the sites are quiet, and the purges (00:00 UTC) and the audit
// month check (03:00 UTC) run hours apart from it. An hour a night, here and in the other recounts of
// every website below: the next night goes on with the websites that were left (SiteTurns).
Schedule::command('cms:reconcile-category-counts --minutes=60')->dailyAt('20:15')->timezone('UTC')->withoutOverlapping(720);

// Re-count the items visitors see on each category page, per language (the search suggestion's
// «· N mục»), and correct a drifted total (logged per drift). 20:30 UTC is 03:30 in Vietnam: after
// the admin totals' re-count, before the product search words (20:45).
Schedule::command('cms:reconcile-category-public-counts --minutes=60')->dailyAt('20:30')->timezone('UTC')->withoutOverlapping(720);

// Recount every website's running totals (site_counters: the media library's stored and Trash
// bytes) and correct a drifted one (logged per drift). 20:20 UTC is 03:20 in Vietnam: after the
// purges (00:00 UTC), between the category re-counts.
Schedule::command('counters:reconcile --minutes=60')->dailyAt('20:20')->timezone('UTC')->withoutOverlapping(720);

// Recount the customers on every plan of the sales catalog («Khách đang dùng», billing_item_counters)
// and correct a drifted one (logged per drift). 20:25 UTC is 03:25 in Vietnam, beside the other
// re-counts.
Schedule::command('billing:reconcile-counters')->dailyAt('20:25')->timezone('UTC')->withoutOverlapping(720);

// Re-count each customer's live websites (tenants.live_site_count, the customer list's «Nhiều website
// trước», kept by a trigger on sites) and correct a drifted one (logged per drift). 20:35 UTC is 03:35 in
// Vietnam, beside the other re-counts.
Schedule::command('customers:reconcile-site-counts')->dailyAt('20:35')->timezone('UTC')->withoutOverlapping(720);

// Re-count what every platform promotion has given (its uses and the money, against its limits) from the uses
// on record and report each that differs (one warning per promotion). Nothing is corrected: a person looks
// first, then runs it with --fix. 20:40 UTC is 03:40 in Vietnam, after the other re-counts; on one server
// only, whichever takes it first.
Schedule::command('billing:reconcile-promotions')->dailyAt('20:40')->timezone('UTC')->withoutOverlapping(720)->onOneServer();

// Ask the e-invoice issuer again for every invoice still requested: the after-commit event that asks first
// can be lost, so the sweep is what makes sure none is forgotten (phase 1's manual issuer answers
// «requested» and nothing changes until staff type the number from Bkav). The overlap lock lasts 30
// minutes, not a day: a sweep killed by a scheduler restart must not keep the next ones out.
Schedule::command('billing:issue-invoices')->everyFifteenMinutes()->withoutOverlapping(30);

// Expire checkouts whose time to pay is over (a late transfer can still pay them), cancel plan change
// checkouts 7 days past it, and orders of services holding a promotion's use once their 7 late days and 3 days
// more for staff to confirm are over, then expire websites' first plans never paid within 7 days, once those same
// days of their checkouts are over, their checkouts cancelled: what they held is released.
Schedule::command('billing:expire')->hourly()->withoutOverlapping(30);

// Pause the free-trial websites no member has opened in their admin for trial.idle_pause_days days (each
// pause audited); their owner or an admin signing in opens them again. Once a day is enough: the
// threshold is in days.
Schedule::command('billing:pause-idle-trials')->dailyAt('02:40')->timezone('UTC')->withoutOverlapping(60);

// Open the renewal order of every active plan whose period ends within 7 days (not while checkout is
// switched off: the command says so and opens nothing), then roll every plan whose period has ended:
// renewed when paid, ended when set to stop, past due otherwise, and ended unpaid once the days staff have
// to confirm a payment after the day its customer was told are over (RollPeriod; it runs whether checkout is
// on or not).
// The roll runs often so a paid period starts close to its end; both overlap locks last 30 minutes, so a
// pass killed by a scheduler restart does not keep the next ones out.
Schedule::command('billing:renew')->hourlyAt(20)->withoutOverlapping(30);
Schedule::command('billing:roll')->everyFifteenMinutes()->withoutOverlapping(30);

// Check the search words of the 500 products each site edited last, and of the next 10,000 by id after
// where the last night stopped (so every product is checked in turn), against their names and SKU, and
// write again the ones that differ (one warning per site that had any: a write path missed them).
// 20:45 UTC is 03:45 in Vietnam, after the category re-count.
Schedule::command('catalog:search-words --recent=500 --rolling=10000')->dailyAt('20:45')->timezone('UTC')->withoutOverlapping(720);

// Tell each website that has used 80 % or 95 % of its storage, once per mark. 21:35 UTC is 04:35 in
// Vietnam: after the recount of 20:20 has had its hour, so it reads corrected totals.
Schedule::command('storage:notify-near-limit --minutes=60')->dailyAt('21:35')->timezone('UTC')->withoutOverlapping(720);

// Find the websites that have used 80 % or more of a limit of their plan (a use of one is never near), for
// the console's «Tổng quan». 22:40 UTC is 05:40 in Vietnam: after the recount of 20:20 and the backups, and
// its hour ends before the jobs of 07:00.
Schedule::command('sites:measure-limits --minutes=60')->dailyAt('22:40')->timezone('UTC')->withoutOverlapping(720);

// Check the storefront search words of the next 10,000 posts/pages, products and categories of each
// site after where the previous night stopped, and write again the ones that differ (one warning per
// site and kind that had any). 21:00 UTC is 04:00 in Vietnam, after the admin product words.
Schedule::command('search:words --rolling=10000')->dailyAt('21:00')->timezone('UTC')->withoutOverlapping(720);

// Check which pages show which form (form_placements, kept by every page save) against the bodies of
// the next 10,000 page languages of each site that has a form, after where the site's last check stopped,
// and write again the ones that differ (a form made after a page named its key, a missed save). A night
// checks the sites reached within an hour; the others go first the next night.
// 21:15 UTC is 04:15 in Vietnam, after the storefront search words.
Schedule::command('forms:placements --rolling=10000 --minutes=60')->dailyAt('21:15')->timezone('UTC')->withoutOverlapping(720);

// Queue again the delete of a form left in `deleting` with no run queued for 30 minutes (a lost job,
// or one stuck behind a long queue, which the new run takes over):
// it is hidden on every screen, so nobody could ask again, and its leads are personal data.
Schedule::command('forms:resume-deletes')->hourly()->withoutOverlapping(55);

// Publish scheduled entries the moment their slot arrives (status=scheduled, published_at<=now).
// Runs on the `scheduler` container (docker compose schedule:work).
Schedule::command('entries:publish-due')->everyMinute()->withoutOverlapping(10);

// Take off the website the posts, pages and products whose end time has come (status=published,
// expires_at<=now → archived, «Gỡ khỏi website»). Their detail pages already answer 404 from that
// moment; the sweep is what takes them out of the lists, the sitemap and search, and purges the edge.
Schedule::command('entries:unpublish-due')->everyMinute()->withoutOverlapping(10);
Schedule::command('products:unpublish-due')->everyMinute()->withoutOverlapping(10);

// Drain each site's Valkey-buffered storefront views into entries.view_count.
Schedule::command('entries:flush-views')->everyFiveMinutes()->withoutOverlapping(30);

// Turn each tapped site's Valkey-buffered contact button taps into its daily tallies (contact_click_daily).
Schedule::command('contact:flush-clicks')->everyFiveMinutes()->withoutOverlapping(30);

// Turn each visited site's Valkey-buffered page views into its daily totals (page_view_daily).
// In the foreground like the taps' flush. It visits every site with traffic: measure it before that is thousands of sites.
Schedule::command('page-views:flush')->everyFiveMinutes()->withoutOverlapping(30);

// Retention: contact button tallies are kept 90 days (contact_click_daily).
Schedule::command('contact:prune-clicks')->daily()->withoutOverlapping(720);

// Retention: a site's daily page views are kept 400 days (page_view_daily).
Schedule::command('page-views:prune')->daily()->withoutOverlapping(720);

// Retention: visitors' consent records are kept 36 months, then removed with the banner texts no
// record points at any more (consent_records, consent_notices).
Schedule::command('consent:prune')->dailyAt('03:45')->timezone('UTC')->withoutOverlapping(720);

// One mail to the platform's staff about the abuse reports of the days before that had no mail of their
// own (abuse_reports.is_mailed); none when there is nothing to tell. After the morning summary.
Schedule::command('abuse-reports:digest')
    ->dailyAt('08:35')
    ->timezone(Cast::string(config('monitoring.timezone'), 'Asia/Ho_Chi_Minh'))
    ->withoutOverlapping(720)
    ->onOneServer();

// Retention: the abuse reports about free-trial websites are kept 12 months (abuse_reports). On one
// machine a night, should the scheduler ever run on several.
Schedule::command('abuse-reports:purge')->dailyAt('03:25')->timezone('UTC')->withoutOverlapping(720)->onOneServer();

// Retention: in-app notifications are kept 90 days (site_notifications).
Schedule::command('notifications:prune')->daily()->withoutOverlapping(720);
// The same 90 days for the platform console's own notices (platform_notifications).
Schedule::command('platform-notifications:prune')->daily()->withoutOverlapping(720);

// Retention: revision history keeps the newest cms.revisions.keep per entry and language, and
// removes older ones past cms.revisions.days (entry_revisions).
Schedule::command('cms:prune-revisions')->daily()->withoutOverlapping(720);

// Delete what people who left an editor without closing it left behind, a day old (edit_sessions).
// 18:33 UTC is 01:33 in Vietnam, a minute only the every-minute tasks share.
Schedule::command('presence:purge')->dailyAt('18:33')->timezone('UTC')->withoutOverlapping(720);

// Give the «Văn bản» section to each website whose plan includes it and that does not have it yet (a
// website's own value opens it as soon as it is turned on). 19:07 UTC is 02:07 in Vietnam, a minute no
// other daily job has.
Schedule::command('cms:open-legal-documents')->dailyAt('19:07')->timezone('UTC')->withoutOverlapping(720);

// The same for the «Thư viện tài liệu» section: 02:22 in Vietnam, a minute no other daily job has.
Schedule::command('cms:open-document-library')->dailyAt('19:22')->timezone('UTC')->withoutOverlapping(720);

// Posts AI wrote that nobody changed for seven days, with the texts they were written from,
// and the runs over a text nobody changed for as long
// (PurgeAiPostDrafts): 01:48 in Vietnam, beside no other daily job.
Schedule::command('ai:purge-drafts')->dailyAt('18:48')->timezone('UTC')->withoutOverlapping(720);

// Check the platform's shared Google/Facebook sign-in apps with their providers: refused keys hide
// that sign-in button on every website using the shared app (the password still works); a network
// fault keeps the last status (CheckSocialApps).
Schedule::command('social:check-apps')->everySixHours()->withoutOverlapping(300);

// Customers' own domains expire and get pointed elsewhere: mark the failing ones, stop serving a
// domain that has been failing for 30 days, drop the ones never pointed here (design.md §28).
Schedule::command('domains:recheck')->daily()->withoutOverlapping(720);

// The names still waiting to be pointed or proved are checked again — and get HTTPS once they
// point here — every 15 minutes, and every minute in the first hour after they were attached (the
// owner is most likely pointing them right then). Two entries, two locks: a slow 15-minute run
// never holds back the every-minute look at new names. In the background so a slow resolver never
// holds back the tasks after it. Each lock lapses should its run die: the every-minute run stops
// taking new names after 45 seconds, the 15-minute one after
// tenancy.custom_domains.recheck_budget_seconds; the HTTPS requests that follow stop after 10 and
// 240 seconds. A run still going when its next one is due makes that one skip, never pile up.
Schedule::command('domains:recheck-waiting --recent')->everyMinute()->withoutOverlapping(5)->runInBackground();
Schedule::command('domains:recheck-waiting')->everyFifteenMinutes()->withoutOverlapping(20)->runInBackground();

// The audit log is one table per month (UTC): make sure the running month and the next three
// exist. The command fails when fewer than two lie ahead, which the morning summary reports.
Schedule::command('audit:months')->dailyAt('03:00')->timezone('UTC')->withoutOverlapping(720);

// Retention of the audit log: on the 1st of each month, remove the months older than the running
// month and the 24 full months before it, with an audit row saying so.
Schedule::command('audit:prune')->monthlyOn(1, '03:30')->timezone('UTC')->withoutOverlapping(720);

// The mail log is one table per month (UTC), kept 90 days: make sure the coming months exist (the
// command fails when fewer than two lie ahead), then drop the months and day counts past 90 days.
Schedule::command('mail:months')->dailyAt('03:05')->timezone('UTC')->withoutOverlapping(720);
Schedule::command('mail:prune')->dailyAt('03:35')->timezone('UTC')->withoutOverlapping(720);

// The AI usage log is one table per month (UTC), kept 13 months: same pair as the mail log.
Schedule::command('ai:usage-months')->dailyAt('03:10')->timezone('UTC')->withoutOverlapping(720);
Schedule::command('ai:usage-prune')->dailyAt('03:40')->timezone('UTC')->withoutOverlapping(720);

// Tokens and one-time codes of outside applications (MCP) go a week after they end; an access token stays
// while its renewal still works. Never with --revoked: a used renewal's row is how a second use is noticed.
Schedule::command('passport:purge --expired')->dailyAt('03:20')->timezone('UTC')->withoutOverlapping(720);

// Retention: a request to undo a sign-in email change is kept 7 days after it expired, then removed
// (email_change_reversals holds email addresses).
Schedule::command('email-reversals:prune')->dailyAt('03:50')->timezone('UTC')->withoutOverlapping(720);

// Invitations to the platform's staff hold a name and an address: gone 90 days after they were answered,
// withdrawn or ran out.
Schedule::command('staff:prune-invitations')->dailyAt('03:55')->timezone('UTC')->withoutOverlapping(720);

// Failed jobs are kept 30 days: time enough to retry one, and the data of the people named in it does not
// stay on the server for good. Expired password links are left alone on purpose: auth:clear-resets would
// go by their 60 minutes and delete the week-long owner invitations kept in the same table.
Schedule::command('queue:prune-failed --hours=720')->dailyAt('03:50')->timezone('UTC')->withoutOverlapping(720);

// Error notices: the morning summary of the counting day that just closed, at a local time set
// explicitly (the app clock stays UTC). Mails only when there is something to say.
Schedule::command('monitoring:summary')
    ->dailyAt(Cast::string(config('monitoring.summary_at'), '08:00'))
    ->timezone(Cast::string(config('monitoring.timezone'), 'Asia/Ho_Chi_Minh'))
    ->withoutOverlapping(720);

// The Cloudflare Workers free plan allows 100,000 requests per UTC day for the whole account: mail
// the owner at 50 / 80 / 100 percent. Quiet when the mailer or the Cloudflare token is not set.
Schedule::command('monitoring:worker-quota')->hourly()->withoutOverlapping(10);

// Warn the owner before the cache server is full. A full server refuses the write the overlap lock
// needs, and this task is the one that must still run then.
Schedule::command('monitoring:cache-memory')->hourly()->withoutOverlapping(10)
    ->preventOverlapsUsing(new LockOptionalEventMutex(app(CacheEventMutex::class)));

// The scheduler's heartbeat: a data-free ping an outside watcher expects every 5 minutes. Only
// when an address is configured.
Schedule::command('monitoring:heartbeat')
    ->everyFiveMinutes()
    ->when(fn (): bool => filled(config('monitoring.heartbeat_url')));

// Website purges wait in one line for the edge cache (EdgePurgeLine). A worker killed mid-job leaves
// them there: queue a job when something waits, and say so when it has waited too long. A queued job
// that was lost before it started keeps its one-job lock, so the next one is queued only when the
// lock lapses (PurgeEdgeLine::$uniqueFor, six minutes).
Schedule::command('storefront:purge-edge-waiting')->everyMinute()->withoutOverlapping(5);
