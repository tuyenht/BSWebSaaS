<?php

use App\Modules\Admin\Console\SetGooglePictureKeys;
use App\Modules\Admin\Support\Media\PictureSources;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SecretCipher;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;

/*
 * `media:google-picture-keys` sets the keys of the Google app for picking pictures, switches Google Drive on
 * and off, and tells the state. It never prints the secret, and a refusal leaves what is set as it was.
 */

const GPK_ID = '1234567890-abcdwxyz.apps.googleusercontent.com';
const GPK_SECRET = 'GOCSPX-a-picture-secret';
const GPK_ASK_ID = 'Client ID (ends with .apps.googleusercontent.com)';
const GPK_ASK_SECRET = 'Client secret (not shown)';

function gpkClear(): void
{
    DB::connection('pgsql_admin')->statement('truncate platform_settings, audit_logs restart identity cascade');
}

beforeEach(function (): void {
    gpkClear();
});

afterEach(function (): void {
    gpkClear();
});

function gpkSet(object $test, string $id = GPK_ID, ?string $secret = GPK_SECRET): PendingCommand
{
    $command = $test->artisan('media:google-picture-keys')->expectsQuestion(GPK_ASK_ID, $id);

    return $secret === null ? $command : $command->expectsQuestion(GPK_ASK_SECRET, $secret);
}

/** @return array<string, mixed>|null */
function gpkStored(): ?array
{
    return app(PlatformSettings::class)->get('picture_sources', 'google');
}

/** @return list<string> the Audit lines, oldest first */
function gpkAudit(): array
{
    return DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'like', 'platform.picture_sources.%')->orderBy('id')->pluck('action')->all();
}

/** What the command says with these options, where nobody can answer. */
function gpkSays(array $options = []): string
{
    Artisan::call('media:google-picture-keys', [...$options, '--no-interaction' => true]);

    return Artisan::output();
}

it('asks for both keys, stores the secret encrypted, turns Google Drive on and records it', function (): void {
    gpkSet($this, '  '.GPK_ID." \n", ' '.GPK_SECRET."\r\n")
        ->expectsOutputToContain('Keys set (client ID …wxyz). Google Drive is on.')
        ->doesntExpectOutputToContain(GPK_SECRET)
        ->assertSuccessful();

    $raw = (string) DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', 'picture_sources')->value('value');
    expect(app(PictureSources::class)->drive())->toBe([GPK_ID, GPK_SECRET])
        ->and($raw)->not->toContain(GPK_SECRET)
        ->and(SecretCipher::decrypt(gpkStored()['client_secret']))->toBe(GPK_SECRET);
    $line = DB::connection('pgsql_admin')->table('audit_logs')->sole();
    expect($line->action)->toBe(SetGooglePictureKeys::AUDIT_KEYS)->and($line->site_id)->toBeNull()->and($line->actor_label)->toBe('console')
        ->and(json_decode((string) $line->meta, true))->toMatchArray(['client_id' => '…wxyz', 'drive' => true])
        ->and(json_encode($line))->not->toContain(GPK_SECRET)->not->toContain('GOCSPX')->not->toContain('1234567890');
});

it('refuses keys that cannot be Google\'s and keeps the old ones', function (string $id, ?string $secret): void {
    gpkSet($this)->assertSuccessful();
    gpkSet($this, $id, $secret)->expectsOutputToContain('Nothing was changed.')->assertFailed();

    expect(app(PictureSources::class)->drive())->toBe([GPK_ID, GPK_SECRET])->and(gpkAudit())->toHaveCount(1);
})->with([
    'no client id' => ['', null],
    'another address' => ['abcdef.example.com', null],
    'only the ending' => ['.apps.googleusercontent.com', null],
    'something after it' => [GPK_ID.'.evil.example', null],
    'a space inside' => ['1234 5678.apps.googleusercontent.com', null],
    'no secret' => [GPK_ID, '   '],
    'a secret in two parts' => [GPK_ID, "GOCSPX-one\nGOCSPX-two"],
]);

it('writes nothing for the same keys, and replaces them with others', function (): void {
    gpkSet($this)->assertSuccessful();
    gpkSet($this)->expectsOutputToContain('Nothing was changed.')->assertSuccessful();
    expect(gpkAudit())->toHaveCount(1);

    gpkSet($this, secret: 'GOCSPX-the-next-one')->assertSuccessful();
    expect(app(PictureSources::class)->drive())->toBe([GPK_ID, 'GOCSPX-the-next-one'])->and(gpkAudit())->toHaveCount(2);
});

it('switches Google Drive off and on again without asking, and keeps the keys', function (): void {
    gpkSet($this)->assertSuccessful();

    $this->artisan('media:google-picture-keys', ['--off' => true])->expectsOutputToContain('Google Drive is off.')->assertSuccessful();
    expect(app(PictureSources::class)->driveReady())->toBeFalse()->and(gpkStored()['client_id'])->toBe(GPK_ID);
    $this->artisan('media:google-picture-keys', ['--off' => true])->expectsOutputToContain('Google Drive is already off. Nothing was changed.')->assertSuccessful();
    $this->artisan('media:google-picture-keys', ['--on' => true])->expectsOutputToContain('Google Drive is on.')->assertSuccessful();

    expect(app(PictureSources::class)->drive())->toBe([GPK_ID, GPK_SECRET])
        ->and(gpkAudit())->toBe([SetGooglePictureKeys::AUDIT_KEYS, SetGooglePictureKeys::AUDIT_OFF, SetGooglePictureKeys::AUDIT_ON]);
});

it('refuses a switch with no keys, and two options at once', function (): void {
    $this->artisan('media:google-picture-keys', ['--on' => true])->expectsOutputToContain('No keys are set.')->assertFailed();
    $this->artisan('media:google-picture-keys', ['--on' => true, '--off' => true])->expectsOutputToContain('Give one of')->assertFailed();

    expect(gpkStored())->toBeNull()->and(gpkAudit())->toBe([]);
});

it('tells the state without the secret, also where nobody can answer', function (array $options): void {
    expect(gpkSays($options))->toContain('No keys are set: Google Drive is off.');
    gpkSet($this)->assertSuccessful();

    expect(gpkSays($options))->toContain('Keys are set (client ID …wxyz). Google Drive is on.')
        ->not->toContain('1234567890')->not->toContain('abcd')->not->toContain('GOCSPX')->not->toContain('no longer be read');
    gpkSays(['--off' => true]);
    expect(gpkSays($options))->toContain('Google Drive is off.');

    app(PlatformSettings::class)->put('picture_sources', 'google', ['client_id' => GPK_ID, 'client_secret' => 'not-encrypted', 'drive' => true]);
    expect(gpkSays($options))->toContain('can no longer be read');
    // a switch does not claim what does not work; off stays possible
    $this->artisan('media:google-picture-keys', ['--on' => true])->expectsOutputToContain('can no longer be read')->assertFailed();
    expect(gpkAudit())->toHaveCount(2);
    $this->artisan('media:google-picture-keys', ['--off' => true])->expectsOutputToContain('Google Drive is off.')->assertSuccessful();
})->with(['--show' => [['--show' => true]], 'no option' => [[]]]);
