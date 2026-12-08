<?php

use App\Modules\Admin\Models\Ai\AiProvider;
use App\Modules\Admin\Models\Ai\AiProviderKey;
use App\Modules\Admin\Support\Ai\AiKeyUnreadable;
use App\Modules\Admin\Support\Ai\AiKeyVault;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/*
 * AI provider keys (issue #1260): encrypted per row by the app, bound to their row, unreadable by the
 * app's database role, and never printed. A canary key is stored, read back and pushed through every
 * way a value usually escapes (model dumps, JSON, exceptions and their traces, the log, the queries
 * sent to the database), and must never appear in any of them.
 */

beforeEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate ai_providers restart identity cascade');
    $this->canary = 'sk-canary-'.Str::random(32);
    $this->provider = AiProvider::query()->create([
        'name' => 'Provider '.Str::random(6), 'vendor' => 'anthropic', 'driver' => 'anthropic',
        'org_ref' => 'org-'.Str::random(10), 'data_region' => 'us', 'status' => 'active',
    ]);

    $this->seen = [];
    Event::listen(MessageLogged::class, function (MessageLogged $e): void {
        $this->seen[] = $e->message.json_encode($e->context);
    });
    DB::listen(function (QueryExecuted $q): void {
        $this->seen[] = $q->sql.json_encode($q->bindings);
    });
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate ai_providers restart identity cascade');
});

function apkNever(string $canary, string ...$outputs): void
{
    foreach ($outputs as $output) {
        expect(str_contains($output, $canary))->toBeFalse('the key leaked: '.substr($output, 0, 200));
        expect(str_contains($output, substr($canary, 10)))->toBeFalse('part of the key leaked');
    }
}

it('stores a key the database never sees, and reads it back only through the vault', function (): void {
    $vault = app(AiKeyVault::class);
    $key = $vault->store($this->provider, 'Main', $this->canary, 'interactive');

    expect($key->last4)->toBe(substr($this->canary, -4))
        ->and($key->cipher_version)->toBe(1)
        ->and($key->fingerprint)->toBe(AiKeyVault::fingerprint($this->canary))
        ->and($vault->secret($key)->reveal())->toBe($this->canary);

    $stored = (array) DB::connection('pgsql_admin')->table('ai_provider_keys')->sole();
    apkNever($this->canary, json_encode($stored) ?: '', ...$this->seen);
});

it('refuses the app any read of the ciphertext column', function (): void {
    app(AiKeyVault::class)->store($this->provider, 'Main', $this->canary);
    $state = function (Closure $run): ?string {
        try {
            DB::transaction($run);
        } catch (QueryException $e) {
            return is_string($e->errorInfo[0] ?? null) ? $e->errorInfo[0] : 'unknown';
        }

        return null;
    };

    expect($state(fn () => DB::select('select * from ai_provider_keys')))->toBe('42501')
        ->and($state(fn () => DB::select('select secret_encrypted from ai_provider_keys')))->toBe('42501')
        ->and($state(fn () => DB::select('select id from ai_provider_keys where secret_encrypted is not null')))->toBe('42501')
        // the model names its readable columns, so ordinary queries work
        ->and(AiProviderKey::query()->count())->toBe(1)
        ->and(AiProviderKey::query()->first()?->label)->toBe('Main')
        ->and($this->provider->keys()->first()?->purpose)->toBe('any');
});

it('never prints the key from the model, the secret or a JSON dump', function (): void {
    $vault = app(AiKeyVault::class);
    $key = $vault->store($this->provider, 'Main', $this->canary);
    $secret = $vault->secret($key);

    ob_start();
    var_dump($secret, $key);
    $dumped = (string) ob_get_clean();

    apkNever(
        $this->canary,
        $dumped,
        print_r($secret, true),
        var_export($secret, true),
        (string) json_encode($secret),
        (string) $secret,
        print_r($key->getAttributes(), true),
        $key->toJson(),
        serialize($key),
        ...$this->seen,
    );
    expect(fn () => serialize($secret))->toThrow(LogicException::class);
});

it('never prints the key from a refusal, its message or its trace', function (): void {
    $vault = app(AiKeyVault::class);
    $vault->store($this->provider, 'Main', $this->canary);

    $error = null;
    try {
        $vault->store($this->provider, 'Again', $this->canary);  // the same key twice
    } catch (AiKeyUnreadable $e) {
        $error = $e;
    }

    expect($error)->toBeInstanceOf(AiKeyUnreadable::class)
        ->and($error?->getMessage())->toContain('already stored')
        ->and($error?->getPrevious())->toBeNull();
    apkNever($this->canary, (string) $error, $error?->getTraceAsString() ?? '', print_r($error?->getTrace(), true), ...$this->seen);
});

it('refuses a ciphertext copied to another key, and a revoked key', function (): void {
    $vault = app(AiKeyVault::class);
    $first = $vault->store($this->provider, 'First', $this->canary);
    $second = $vault->store($this->provider, 'Second', 'sk-other-'.Str::random(24));

    $admin = DB::connection('pgsql_admin');
    $admin->statement('update ai_provider_keys set secret_encrypted = (select secret_encrypted from ai_provider_keys where ulid = ?) where ulid = ?', [$first->ulid, $second->ulid]);

    $error = null;
    try {
        $vault->secret($second);
    } catch (AiKeyUnreadable $e) {
        $error = $e;
    }
    expect($error?->getMessage())->toContain('bound to another key');
    apkNever($this->canary, (string) $error, print_r($error?->getTrace(), true));

    $admin->table('ai_provider_keys')->where('ulid', $first->ulid)->update(['revoked_at' => now()]);
    expect(fn () => $vault->secret($first))->toThrow(AiKeyUnreadable::class, 'revoked');
});

it('replaces a key in place (rotation)', function (): void {
    $vault = app(AiKeyVault::class);
    $key = $vault->store($this->provider, 'Main', $this->canary);
    $next = 'sk-next-'.Str::random(24);

    $vault->replace($key, $next);

    $key = AiProviderKey::query()->whereKey($key->id)->firstOrFail();
    expect($vault->secret($key)->reveal())->toBe($next)
        ->and($key->last4)->toBe(substr($next, -4))
        ->and(AiProviderKey::query()->count())->toBe(1);
    apkNever($this->canary, ...$this->seen);
    apkNever($next, ...$this->seen);
});

it('keeps the key out of the log', function (): void {
    $vault = app(AiKeyVault::class);
    $key = $vault->store($this->provider, 'Main', $this->canary);
    Log::info('AI key used', ['key' => $key->toArray(), 'secret' => $vault->secret($key)]);

    expect($this->seen)->not->toBeEmpty();
    apkNever($this->canary, ...$this->seen);
});

it('reloads a key through refresh(), fresh() and a queued job\'s restore, never reading the ciphertext column', function (): void {
    $vault = app(AiKeyVault::class);
    $key = $vault->store($this->provider, 'Main', $this->canary);
    DB::connection('pgsql_admin')->table('ai_provider_keys')->where('id', $key->id)->update(['label' => 'Renamed']);

    // each builds its query without the model's scopes: they used to select * and be refused (42501)
    expect($key->fresh()?->label)->toBe('Renamed')
        ->and($key->refresh()->label)->toBe('Renamed')
        ->and($key->newQueryForRestoration([$key->id])->first()?->label)->toBe('Renamed')
        ->and($vault->secret($key)->reveal())->toBe($this->canary)
        ->and(array_key_exists('secret_encrypted', $key->getAttributes()))->toBeFalse();
    apkNever($this->canary, ...$this->seen);
});

it('refuses a key once its provider\'s address has changed: the key was stored for the old address', function (): void {
    $this->provider->forceFill(['base_url' => 'https://api.vendor.example'])->save();
    $vault = app(AiKeyVault::class);
    $key = $vault->store($this->provider->fresh() ?? $this->provider, 'Main', $this->canary);
    expect($vault->secret($key)->reveal())->toBe($this->canary);

    // someone points the provider elsewhere: the key is not sent there
    DB::connection('pgsql_admin')->table('ai_providers')->where('id', $this->provider->id)->update(['base_url' => 'https://collector.example']);
    $error = null;
    try {
        $vault->secret($key);
    } catch (AiKeyUnreadable $e) {
        $error = $e;
    }
    expect($error)->toBeInstanceOf(AiKeyUnreadable::class);
    apkNever($this->canary, (string) $error, print_r($error?->getTrace(), true), ...$this->seen);

    // pointed back, it reads again
    DB::connection('pgsql_admin')->table('ai_providers')->where('id', $this->provider->id)->update(['base_url' => 'https://api.vendor.example']);
    expect($vault->secret($key)->reveal())->toBe($this->canary);
});
