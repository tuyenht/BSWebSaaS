<?php

/*
|--------------------------------------------------------------------------
| Free trial
|--------------------------------------------------------------------------
|
| idle_pause_days — a free-trial website (its plan is the free one, plans.is_free, and it pays for no
| plan) that no member has opened in its admin for this many days is paused by the daily
| billing:pause-idle-trials (customer sign-up, decision H). Counted from the member's last visit
| (sites.last_admin_seen_at), else from the website's creation. Its owner or an admin signing in opens
| it again. Fixed here, changed by a reviewed change only: it is a rule of the trial, not a setting.
|
| idle_pause_enabled — the switch for that daily pass (TRIAL_IDLE_PAUSE_ENABLED). Off by default: the
| pass then pauses nothing. Before turning it on, `billing:pause-idle-trials --dry-run` says how many
| websites the first run would pause.
*/

return [

    'idle_pause_days' => 60,

    'idle_pause_enabled' => (bool) env('TRIAL_IDLE_PAUSE_ENABLED', false),

];
