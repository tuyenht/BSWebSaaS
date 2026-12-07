<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Global (D6 — no site_id, no RLS, like social_identities): a member's passkeys, one more way to
 * pass the second step of sign-in. A passkey only works on the exact host it was made on
 * (`rp_id`), so a member who signs in on several hosts holds one per host.
 *
 * `credential_id` is the authenticator's id (base64url), unique across every member.
 * `credential` is the library's record of it (public key, sign counter, transports), as JSON;
 * the public key is not a secret. The `ulid` is the only id a screen ever shows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_passkeys', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('rp_id', 253);
            $table->text('credential_id')->unique();
            $table->jsonb('credential');
            $table->string('name', 80)->nullable();
            $table->timestampTz('last_used_at')->nullable();
            $table->timestampsTz();

            // the member's passkeys on one host: the sign-in offer, the cap, the account list
            $table->index(['user_id', 'rp_id']);
        });

        // said here so the table never depends on the migrating role's default privileges
        DB::statement(<<<'SQL'
            DO $$ BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_user') THEN
                    REVOKE ALL ON user_passkeys FROM app_user;
                    GRANT SELECT, INSERT, UPDATE, DELETE ON user_passkeys TO app_user;
                    EXECUTE format('GRANT USAGE, SELECT ON SEQUENCE %s TO app_user', pg_get_serial_sequence('user_passkeys', 'id'));
                END IF;
            END $$
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('user_passkeys');
    }
};
