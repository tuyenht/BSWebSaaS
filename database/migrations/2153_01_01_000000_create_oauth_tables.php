<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The four tables Laravel Passport 13 reads and writes when somebody lets an outside application (a
 * Claude MCP client) work in a website: who the application is, the one-time code it is given, and the
 * tokens it trades that code for. Column names and types are Passport's own (a uuid client id, 80
 * character token ids), so its models work on them unchanged. What differs from the migrations it ships:
 *
 *  - every time column is timestamptz (D11), and expires_at is NOT NULL on the code and both tokens:
 *    Passport always sets it, and a code or token without an end cannot be stored;
 *  - created_at and updated_at are NOT NULL with a default (Passport writes both by itself);
 *  - the references are real foreign keys, and oauth_auth_codes.user_id has no index (reason below);
 *  - no device-code table: that sign-in is not offered. Passport's switch for it must be off
 *    (Passport::$deviceCodeGrantEnabled = false) before its purge command runs, or the command looks for
 *    that table.
 * Passport's own migrations are never published into this directory, and Passport does not run them by itself.
 *
 *  - oauth_clients — one registered application. The uuid key is Passport's (an exception to D2);
 *    secret is a hash, NULL for a public client; revoked closes the application for good.
 *  - oauth_auth_codes — the one-time code, minutes long.
 *  - oauth_access_tokens — one row per access token; the token itself is never stored. user_id is NULL
 *    when no person stands behind it.
 *  - oauth_refresh_tokens — what renews an access token; each use revokes it and issues another.
 *
 * Platform-wide (list D6 in docs/design.md §17), no site_id and no row-level security: Passport reads them
 * by client or token id before any website is known, and no row holds a website's data. Which website an
 * application may work in is mcp_grants, a website table with row-level security.
 *
 * Deletes: codes and tokens go with their client and with their user, a refresh token with its access
 * token (Passport already refuses a refresh token whose access token is gone).
 *
 * Indexes, besides the keys:
 *  - oauth_access_tokens (client_id), oauth_auth_codes (client_id): a client's codes and tokens (asking
 *    again, revoking an application) and what a client's delete looks up;
 *  - oauth_access_tokens (user_id), partial: a person's tokens, and what an account's delete looks up.
 *    Nothing reads codes by user, and accounts are never deleted, so oauth_auth_codes.user_id has none
 *    (listed in ForeignKeyIndexCoverageTest);
 *  - oauth_refresh_tokens (access_token_id): a token's refresh token, asked per row by the purge;
 *  - oauth_clients (owner_type, owner_id), partial: an owner's applications;
 *  - expires_at on the three short-lived tables, for `passport:purge --expired`; created_at on
 *    oauth_clients, for finding old applications that never got a token (anybody who can reach the
 *    registration address may add one).
 *    Measured on PostgreSQL 17 with 100,000 clients, 300,000 access tokens and as many refresh tokens, with
 *    the index → without: 3,000 expired access tokens found in 13 → 90 ms, 6,000 expired refresh tokens
 *    deleted in 39 → 129 ms, old unused applications found in 6 → 52 ms, a client's tokens in 0.06 → 39 ms, a
 *    person's in 0.2 → 37 ms, a token's refresh token in 0.04 → 27 ms. Deleting those 3,000 access tokens
 *    takes 0.4 s, nearly all of it the look-up of their refresh tokens, and had not ended after 90 s without
 *    the index on access_token_id.
 *
 * app_user gets what Passport's repositories do at runtime and nothing else: SELECT and INSERT on all four;
 * UPDATE of `revoked` on codes and tokens (and updated_at where there is one), so a stored token can never
 * be given another user, client, scope or end; on a client `revoked` and updated_at only: a new name, secret
 * or return address needs a wider grant, given with the screen that asks for it; DELETE on codes and tokens,
 * for the purge. No DELETE on oauth_clients: Passport only marks a client revoked, and
 * deleting one also deletes the website connection that names it, which app_user cannot see outside that
 * website, so a clean-up run as app_user could not tell a used client from an unused one. Personal access
 * tokens are not offered: Passport names one after issuing it, and app_user may not change a token's name.
 *
 * Locks: four new, empty tables; their foreign keys take a brief SHARE ROW EXCLUSIVE lock on users until this
 * commits (reads go on, writes wait). lock_timeout keeps it from queueing behind a long transaction (the
 * migration fails after 5 s and is run again). down() drops all four under an ACCESS EXCLUSIVE lock on them
 * and on users until it commits, so reads of users wait too: every application must be registered and
 * allowed again. It needs 2154_01_01_000000 rolled back first
 * (mcp_grants references oauth_clients).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS oauth_clients (
                id            uuid PRIMARY KEY,
                owner_type    varchar(255) NULL,
                owner_id      bigint NULL,
                name          varchar(255) NOT NULL,
                secret        varchar(255) NULL,
                provider      varchar(255) NULL,
                redirect_uris text NOT NULL,
                grant_types   text NOT NULL,
                revoked       boolean NOT NULL,
                created_at    timestamptz NOT NULL DEFAULT now(),
                updated_at    timestamptz NOT NULL DEFAULT now()
            )
            SQL);
        DB::statement('CREATE INDEX IF NOT EXISTS oauth_clients_owner_type_owner_id_index ON oauth_clients (owner_type, owner_id) WHERE owner_id IS NOT NULL');
        DB::statement('CREATE INDEX IF NOT EXISTS oauth_clients_created_at_index ON oauth_clients (created_at)');

        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS oauth_auth_codes (
                id         char(80) PRIMARY KEY,
                user_id    bigint NOT NULL,
                client_id  uuid NOT NULL,
                scopes     text NULL,
                revoked    boolean NOT NULL,
                expires_at timestamptz NOT NULL,
                CONSTRAINT oauth_auth_codes_user_id_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
                CONSTRAINT oauth_auth_codes_client_id_foreign FOREIGN KEY (client_id) REFERENCES oauth_clients (id) ON DELETE CASCADE
            )
            SQL);
        DB::statement('CREATE INDEX IF NOT EXISTS oauth_auth_codes_client_id_index ON oauth_auth_codes (client_id)');
        DB::statement('CREATE INDEX IF NOT EXISTS oauth_auth_codes_expires_at_index ON oauth_auth_codes (expires_at)');

        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS oauth_access_tokens (
                id         char(80) PRIMARY KEY,
                user_id    bigint NULL,
                client_id  uuid NOT NULL,
                name       varchar(255) NULL,
                scopes     text NULL,
                revoked    boolean NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                expires_at timestamptz NOT NULL,
                CONSTRAINT oauth_access_tokens_user_id_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
                CONSTRAINT oauth_access_tokens_client_id_foreign FOREIGN KEY (client_id) REFERENCES oauth_clients (id) ON DELETE CASCADE
            )
            SQL);
        DB::statement('CREATE INDEX IF NOT EXISTS oauth_access_tokens_client_id_index ON oauth_access_tokens (client_id)');
        DB::statement('CREATE INDEX IF NOT EXISTS oauth_access_tokens_user_id_index ON oauth_access_tokens (user_id) WHERE user_id IS NOT NULL');
        DB::statement('CREATE INDEX IF NOT EXISTS oauth_access_tokens_expires_at_index ON oauth_access_tokens (expires_at)');

        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS oauth_refresh_tokens (
                id              char(80) PRIMARY KEY,
                access_token_id char(80) NOT NULL,
                revoked         boolean NOT NULL,
                expires_at      timestamptz NOT NULL,
                CONSTRAINT oauth_refresh_tokens_access_token_id_foreign FOREIGN KEY (access_token_id)
                    REFERENCES oauth_access_tokens (id) ON DELETE CASCADE
            )
            SQL);
        DB::statement('CREATE INDEX IF NOT EXISTS oauth_refresh_tokens_access_token_id_index ON oauth_refresh_tokens (access_token_id)');
        DB::statement('CREATE INDEX IF NOT EXISTS oauth_refresh_tokens_expires_at_index ON oauth_refresh_tokens (expires_at)');

        // the default privileges of the migrating role give app_user all four rights on a new table: take them
        // back first, then give what Passport needs
        DB::unprepared(<<<'SQL'
            REVOKE ALL ON oauth_clients, oauth_auth_codes, oauth_access_tokens, oauth_refresh_tokens FROM PUBLIC;
            DO $do$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_user') THEN
                    REVOKE ALL ON oauth_clients, oauth_auth_codes, oauth_access_tokens, oauth_refresh_tokens FROM app_user;
                    GRANT SELECT, INSERT ON oauth_clients TO app_user;
                    GRANT UPDATE (revoked, updated_at) ON oauth_clients TO app_user;
                    GRANT SELECT, INSERT, DELETE ON oauth_auth_codes, oauth_access_tokens, oauth_refresh_tokens TO app_user;
                    GRANT UPDATE (revoked) ON oauth_auth_codes, oauth_refresh_tokens TO app_user;
                    GRANT UPDATE (revoked, updated_at) ON oauth_access_tokens TO app_user;
                END IF;
            END
            $do$;
            SQL);
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('DROP TABLE IF EXISTS oauth_refresh_tokens');
        DB::statement('DROP TABLE IF EXISTS oauth_access_tokens');
        DB::statement('DROP TABLE IF EXISTS oauth_auth_codes');
        DB::statement('DROP TABLE IF EXISTS oauth_clients');
    }
};
