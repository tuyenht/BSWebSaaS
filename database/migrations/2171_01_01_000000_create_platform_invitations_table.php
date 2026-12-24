<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Invitations to the platform's own staff (the operator console). Platform-wide on purpose (list D6
 * of docs/design.md §17: no site_id, no RLS): a website's `invitations` only ever hold rows of that
 * website, and loosening their isolation for rows of no website would weaken it for everyone.
 *
 *  - One open row per address (partial UNIQUE); an expired one is refreshed, never stacked.
 *  - The mailed token is never stored, only its SHA-256. State is read off the timestamps.
 *  - The role is one of the platform's three (CHECK): the row decides it, never the link.
 *  - app_user reads, adds and answers rows; never moves one to another address (no UPDATE
 *    right on the id, ulid, email or created_at). It deletes only what is long over
 *    (staff:prune-invitations): who invited whom stays in the audit log.
 *  - Both references to `users` are indexed by themselves: deleting an account looks them up.
 *
 * A new, empty table: its indexes are built with it. The two foreign keys take a brief SHARE ROW
 * EXCLUSIVE lock on users, and dropping them an ACCESS EXCLUSIVE one; lock_timeout keeps either from
 * queueing every sign-in behind a long transaction (the migration fails after 5 s and is run again).
 *
 * down() drops the table: open invitations are lost, nothing else.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        Schema::create('platform_invitations', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->string('email');
            $table->string('name', 255)->nullable();
            $table->string('role', 32);
            $table->char('token_hash', 64)->unique();
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('expires_at');
            $table->timestampTz('sent_at');
            $table->timestampTz('accepted_at')->nullable();
            $table->foreignId('accepted_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();
        });

        DB::statement('ALTER TABLE platform_invitations ALTER COLUMN email TYPE citext');
        DB::statement('CREATE UNIQUE INDEX platform_invitations_pending_unique ON platform_invitations (email) WHERE accepted_at IS NULL AND revoked_at IS NULL');
        DB::statement('CREATE INDEX platform_invitations_invited_by_index ON platform_invitations (invited_by) WHERE invited_by IS NOT NULL');
        DB::statement('CREATE INDEX platform_invitations_accepted_user_id_index ON platform_invitations (accepted_user_id) WHERE accepted_user_id IS NOT NULL');
        DB::statement("ALTER TABLE platform_invitations ADD CONSTRAINT platform_invitations_role_check CHECK (role IN ('super_admin', 'support', 'billing'))");
        DB::statement('ALTER TABLE platform_invitations ADD CONSTRAINT platform_invitations_single_outcome_check CHECK (accepted_at IS NULL OR revoked_at IS NULL)');
        DB::statement('ALTER TABLE platform_invitations ADD CONSTRAINT platform_invitations_accepted_user_check CHECK (accepted_user_id IS NULL OR accepted_at IS NOT NULL)');

        DB::statement('REVOKE ALL ON platform_invitations FROM app_user');
        DB::statement('GRANT SELECT, INSERT, DELETE ON platform_invitations TO app_user');
        DB::statement('GRANT UPDATE (name, role, token_hash, invited_by, expires_at, sent_at, accepted_at, accepted_user_id, revoked_at, updated_at) ON platform_invitations TO app_user');
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        Schema::dropIfExists('platform_invitations');
    }
};
