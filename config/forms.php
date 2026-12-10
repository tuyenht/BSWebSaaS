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
    // protection law 91/2025, art. 25), and that shorter keeping period is not built yet. Adding
    // `cv` here (`cad,cv,img`) turns them on. Drawings and pictures (`cad`, `img`) also need the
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
];
