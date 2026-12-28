<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The facts of an official document («Văn bản»: a law, a decree, a decision, an association's own
 * paper) a post of the «Văn bản» section carries: one row per post, beside it (1:1), so `entries` itself
 * is untouched. The summary («Trích yếu») is the post's title, translated as usual; the number, the
 * dates and the issuer are not translated.
 *
 *  - entry_id: the primary key, a plain foreign key CASCADE: a post purged from the Trash takes its row
 *    with it; a post in the Trash keeps it. The key leads with the column, so it is also the lookup
 *    Postgres runs when a post is purged (`WHERE entry_id = $1`, no site_id, RLS bypassed). Plain, not
 *    (site_id, entry_id): entries has no (site_id, id) key, and adding one to that big table is a
 *    decision of its own (as for entry_drafts, form_placements, entry_search_words). The writer
 *    (SaveLegalDocument) locks the post under the site's RLS and takes site_id from it, and the policy
 *    below refuses a row of another site.
 *  - site_id CASCADE (D4).
 *  - doc_number («Số hiệu», e.g. `15/2026/NĐ-CP`) and issuer («Cơ quan ban hành»): citext (D12), so the
 *    duplicate check ignores case. Trimmed, no two spaces in a row, never an empty string, at most 100
 *    and 255 characters: a key column has to fit a btree entry.
 *  - issued_on («Ngày ban hành») and effective_on («Ngày hiệu lực»; null = in force from the day it was
 *    issued; before issued_on = retroactive, allowed): calendar days, not instants, so `date` (D11 is
 *    for instants).
 *  - doc_number, issued_on and issuer are NULL while a draft is not finished. A public post of the
 *    section has all three: the application holds that on every road to the website
 *    (LegalDocumentPublication), since the post's status lives in another table.
 *  - validity («Tình trạng»): `in_force`, `partial` (some of its articles no longer are) or `expired`,
 *    chosen by hand (a repealed document has no end date set in advance); varchar + CHECK (D13). «Not yet
 *    in force» is never stored: it follows from effective_on and today's date. A document no longer in
 *    force is still listed.
 *  - created_at, updated_at: timestamptz (D11).
 *
 * Indexes (ADR-18, each led by site_id as the list queries are shaped):
 *  - (site_id, issued_on DESC, entry_id): the newest first, keyset by (issued_on, entry_id), and the
 *    year filter (a range on issued_on). DESC puts the drafts with no day yet (NULL) before the rest.
 *  - (site_id, issuer_key, issued_on DESC, entry_id): the same, for one issuer, case ignored, and the
 *    lookup of the spelling a website already uses for an issuer (SaveLegalDocument keeps it). Under RLS
 *    only a leakproof operator can be an index condition for app_user: citext's `=` and lower() are not,
 *    text's `=` is (.claude/rules/migrations.md). So the lower-cased issuer is kept as plain text beside
 *    it (issuer_key, a stored generated column: the same lower() citext compares with, so it never
 *    differs from the unique key's idea of "the same issuer") and matched against lower-cased input.
 *  - UNIQUE (site_id, issuer, doc_number, year of issued_on): one number per issuer per year, case
 *    ignored. The year is in the key because a number that carries no year (`123/QĐ-UBND`) starts again
 *    from 1 every year; one that carries it is still refused. `EXTRACT(year FROM date)` is IMMUTABLE on
 *    PostgreSQL 14+ (its `extract(text, date)` form), which an index expression requires. A draft that
 *    lacks one of the three clashes with nothing (NULLs are distinct). Enforced by
 *    the index at every write, under the writer's lock or not: the writer turns its violation into
 *    DuplicateLegalDocumentException.
 *  - RLS + FORCE, fail closed, like every website table; app_user reads and writes.
 *
 * A new, empty table: its indexes are built with it (CONCURRENTLY is for existing tables). Adding the
 * foreign keys takes a brief SHARE ROW EXCLUSIVE lock on sites and entries; lock_timeout keeps it from
 * queueing every write behind a long transaction (the migration fails after 5 s and is run again). No
 * column of an existing table changes (PgBouncer needs no restart). down() drops the table: the posts
 * stay, their number, dates, issuer and status are lost.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS legal_document_details (
                entry_id     bigint PRIMARY KEY REFERENCES entries (id) ON DELETE CASCADE,
                site_id      bigint NOT NULL REFERENCES sites (id) ON DELETE CASCADE,
                doc_number   citext,
                issued_on    date,
                effective_on date,
                issuer       citext,
                issuer_key   text GENERATED ALWAYS AS (lower(issuer::text)) STORED,
                validity     varchar(16) NOT NULL DEFAULT 'in_force',
                created_at   timestamptz,
                updated_at   timestamptz,
                CONSTRAINT legal_document_details_doc_number_check CHECK (doc_number::text = btrim(doc_number::text) AND doc_number::text <> '' AND position('  ' in doc_number::text) = 0 AND char_length(doc_number::text) <= 100),
                CONSTRAINT legal_document_details_issuer_check CHECK (issuer::text = btrim(issuer::text) AND issuer::text <> '' AND position('  ' in issuer::text) = 0 AND char_length(issuer::text) <= 255),
                CONSTRAINT legal_document_details_validity_check CHECK (validity IN ('in_force', 'partial', 'expired'))
            )
            SQL);
        DB::statement('CREATE INDEX IF NOT EXISTS legal_document_details_site_issued_idx ON legal_document_details (site_id, issued_on DESC, entry_id)');
        DB::statement('CREATE INDEX IF NOT EXISTS legal_document_details_site_issuer_issued_idx ON legal_document_details (site_id, issuer_key, issued_on DESC, entry_id)');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS legal_document_details_number_unique ON legal_document_details (site_id, issuer, doc_number, (EXTRACT(year FROM issued_on)))');
        DB::statement('ALTER TABLE legal_document_details ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE legal_document_details FORCE ROW LEVEL SECURITY');
        DB::statement('DROP POLICY IF EXISTS legal_document_details_site_isolation ON legal_document_details');
        DB::statement(<<<'SQL'
            CREATE POLICY legal_document_details_site_isolation ON legal_document_details
                FOR ALL
                USING      (site_id = NULLIF(current_setting('app.current_site_id', true), '')::bigint)
                WITH CHECK (site_id = NULLIF(current_setting('app.current_site_id', true), '')::bigint)
            SQL);
        // the default privileges of the migrating role give these too; said here so the table never depends on them
        DB::statement(<<<'SQL'
            DO $$ BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_user') THEN
                    GRANT SELECT, INSERT, UPDATE, DELETE ON legal_document_details TO app_user;
                END IF;
            END $$
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS legal_document_details');
    }
};
