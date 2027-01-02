<?php

return [

    // Consent choices one website stores an hour, from every visitor together (RecordConsent): far above what a
    // busy website gathers, so the table grows with visitors and never with one sender.
    'consent_rows_per_site_per_hour' => (int) env('STOREFRONT_CONSENT_ROWS_PER_SITE_PER_HOUR', 6000),

    // Public pages leave the origin cacheable by a shared edge (Cloudflare): no session, no cookie.
    // `s_maxage` is how long the edge may serve a copy without asking; for `stale_while_revalidate`
    // more seconds after that it may serve the old copy once while it fetches the new one. Browsers
    // always ask again (max-age=0). Only pages whose query string uses the `query_allow` keys alone
    // are cacheable; any other key (or a signed-in admin, a sent form, a preview, an error) answers
    // `private, no-store`.
    //
    // A day, because a change is purged as it commits (Storefront\EdgeCache): a short lifetime only
    // made the first view after it expire at origin speed (Cloudflare revalidates in line, it does
    // not serve the stale copy while it fetches, and answers a Speed Brain prefetch of an expired
    // page with 503). What no purge reaches keeps a shorter one (EdgeCacheHeaders): a host outside
    // the edge's zone (a customer's own domain, a second platform domain) keeps `unpurged_s_maxage`,
    // and every page expires by the site's next midnight, when what it shows by date alone (a deadline
    // "closing soon") moves.
    'edge_cache' => [
        's_maxage' => (int) env('STOREFRONT_EDGE_S_MAXAGE', 86400),
        // The one pace of every purge by host name (EdgePurgePace): a call a token, a token back every
        // `purge_pace_seconds`, at most `purge_burst` saved up; also the space between the jobs one
        // sweep queues (storefront:purge-edge --all after a deploy). Cloudflare limits purge requests
        // by rate, per account: all its zones on the same plan share it. The Free plan allows 5 a minute
        // (bucket of 25), so 15 seconds and 20 stay under it as long as no other zone purges much.
        // Paid plans (Pro 5 a second, Business 10 a second) can change both through the environment.
        // This rate sets how long a sweep takes: 10,000 host names are 100 calls, 25 minutes at one every
        // 15 seconds, and about 110 minutes while the sites' own edits use every token (one call a minute).
        'purge_pace_seconds' => (int) env('STOREFRONT_EDGE_PURGE_PACE', 15),
        'purge_burst' => (int) env('STOREFRONT_EDGE_PURGE_BURST', 20),
        // The domain name of the edge's one zone (`services.cloudflare.zone_id`): only names in it are
        // purged, and only their pages are kept for `s_maxage`. Not set: the first of `tenancy.base_domains`.
        'zone' => env('STOREFRONT_EDGE_ZONE'),
        'unpurged_s_maxage' => (int) env('STOREFRONT_EDGE_UNPURGED_S_MAXAGE', 300),
        // Kept short: Cloudflare was measured revalidating inline (18/11/2026), so a long window buys
        // nothing, and were an edge or browser ever to serve stale copies asynchronously, a day-long
        // window would undo the cut at the site's midnight.
        'stale_while_revalidate' => (int) env('STOREFRONT_EDGE_SWR', 60),
        'query_allow' => ['page', 'sau', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'],
        // The search suggestions (EdgeCacheHeaders:suggest): asked several times a second while a visitor
        // types, the same answer for everyone. A change to the site purges them with its pages (the purge
        // is by host); kept a minute, served a minute longer while refetched, so what no purge reaches (a
        // post whose publish time comes, a refused host purge, a host outside the edge's zone, a site
        // suspended or closed) shows at most two minutes late. Only the typed words may vary the address.
        'suggest' => [
            's_maxage' => (int) env('STOREFRONT_SUGGEST_S_MAXAGE', 60),
            'stale_while_revalidate' => (int) env('STOREFRONT_SUGGEST_SWR', 60),
            'query_allow' => ['q'],
        ],
    ],

    // The policy of a page that printed the website's Google tags, or the ids of its Meta Pixel or TikTok
    // Pixel (Storefront\Support\PageCsp). One switch for every tool. Off (the
    // default): the round that proves the tags' host list — the exact list goes as
    // Content-Security-Policy-Report-Only, reporting to /_csp-report, while the enforced policy lets
    // images, connections and frames reach any https host. On: that round is over — the enforced policy
    // names exactly the hosts of the tags that may load, and no Report-Only policy is sent. Switch it
    // on once /_csp-report stays quiet for each tool the storefront prints; while it is on, a tool added to
    // the list (TrackingProviders::CSP_SOURCES) is enforced without such a round. Scripts are exact in both.
    'tracking_csp' => [
        'enforce_exact' => (bool) env('STOREFRONT_TRACKING_CSP_ENFORCE_EXACT', false),
    ],

    // The headers and footers of «Khung trang» (Theme\Rendering\PageFrame) the website's pages are really drawn
    // with. The editor offers these alone, so nobody picks one that changes nothing for a visitor: a header or
    // footer that learns to draw another of PageFrame::HEADS / FOOTS adds its name here in the same change.
    'page_frame' => [
        'head' => ['site', 'over', 'mini', 'scroll', 'none'],
        'foot' => ['site', 'mini', 'none'],
    ],

];
