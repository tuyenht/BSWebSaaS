<?php

return [
    // «Xóa» on the «Biểu mẫu» list: a form with at most this many leads (spam included) is deleted
    // inside the web request, its leads through the foreign key's ON DELETE CASCADE. Above it the
    // form is switched to `deleting` (no lead taken, hidden on every screen) and a queued job
    // (DeleteLargeForm) deletes its leads in batches of delete_batch_leads (one short site
    // transaction each), then the form row. Each lead also takes its search words with it (up to
    // 64 rows in lead_search_terms), so the inline limit is kept low enough that the cascade stays
    // well under two seconds on a slower disk (20,000 leads × 42 words took 0.6 s on tmpfs).
    'delete_inline_max_leads' => (int) env('FORMS_DELETE_INLINE_MAX_LEADS', 5000),
    'delete_batch_leads' => (int) env('FORMS_DELETE_BATCH_LEADS', 2000),

    // «Tệp đính kèm»: the private disk the files visitors send with a lead are written to
    // (filesystems.php `leads`), and the largest file a field takes, in megabytes (board «Biểu
    // mẫu»: «Tối đa 20 MB mỗi tệp»). One value for every website until the plans carry it.
    'files_disk' => env('FORMS_FILES_DISK', 'leads'),
    'file_max_mb' => (int) env('FORMS_FILE_MAX_MB', 20),
    // The kinds a file field may be set to take (LeadFileKinds::KINDS), comma-separated. A kind
    // left out is not offered in «Biểu mẫu», its starting field is left out of new forms, and a
    // field already set to it is neither shown on the website nor collected. CVs are held back by
    // default: a recruiting site must delete the CV of anyone it does not hire (personal data
    // protection law 91/2025, art. 25). Each CV field has its own keeping period for that
    // (CvKeepingPeriod), without which it takes no CV; turning CVs on, by adding `cv` here
    // (`cad,cv,img`), is a decision of its own. Drawings and pictures (`cad`, `img`) also need the
    // website's plan to take them (`forms.attachments`) once attachments_by_plan is on; CVs depend
    // on this setting alone.
    'file_kinds' => array_values(array_filter(array_map('trim', explode(',', (string) env('FORMS_FILE_KINDS', 'cad,img'))))),
    // Whether drawings and pictures follow the website's plan (`forms.attachments`): on, a website's
    // existing drawing or picture field is drawn and collected only while its plan (or a value of its own)
    // takes them; otherwise it is hidden and not collected, never deleted, and the lead is kept. Adding a
    // new such field in «Biểu mẫu» asks the plan whatever this says (FormFieldTypes::addableFileKinds).
    // A code setting, not the environment. Off, every website's fields take the kinds above, as before the
    // key existed. The release turning it on runs `billing:keep-existing-features --in-use
    // --key=forms.attachments` before the reload (ONEOFFS_PRE) and again after it: a website with no plan
    // that added such fields under its kept value gets a value of its own no plan bought later takes away;
    // a website on a plan gets nothing from it, so what it added through its plan stays the plan's.
    'attachments_by_plan' => true,

    // Ceilings per website and hour on the public lead form, on top of the per-address limit (5 a minute
    // per form and address, an IPv6 line counted by its /64). They keep a bot that rotates addresses on a
    // domain with no bot check from burying a website: past `submissions_per_site_per_hour` a lead
    // is held in «Thư rác» as «Bị giữ lại» and mailed to nobody; past `owner_mails_per_site_per_hour` the lead
    // is still kept and listed, only the owner's email about it is held back. Sized well above a busy
    // small-business website's real traffic.
    'lead_ceilings' => [
        'submissions_per_site_per_hour' => (int) env('FORMS_SUBMISSIONS_PER_SITE_PER_HOUR', 60),
        'owner_mails_per_site_per_hour' => (int) env('FORMS_OWNER_MAILS_PER_SITE_PER_HOUR', 30),
        // A post whose sender's address is unknown (a customer domain reached through Cloudflare): no
        // per-address bucket can hold it, so every such post to one form of one website shares this
        // bound a minute; past it the post is refused with a message to wait, like the per-address limits.
        'address_unknown_per_form_per_minute' => (int) env('FORMS_ADDRESS_UNKNOWN_PER_FORM_PER_MINUTE', 20),
    ],
];
