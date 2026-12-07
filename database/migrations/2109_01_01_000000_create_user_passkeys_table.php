<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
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
    }

    public function down(): void
    {
        Schema::dropIfExists('user_passkeys');
    }
};
