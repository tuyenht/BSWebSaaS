<?php

declare(strict_types=1);

namespace App\Modules\Admin\Console;

use App\Modules\Admin\Support\Media\PictureSources;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SecretCipher;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Shared\Support\Cast;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Sets the keys of the platform's Google app for picking pictures (PictureSources) and turns Google Drive on:
 * asks for the client id, then for the client secret without showing it. --off and --on switch Google Drive
 * and keep the keys. --show, or --no-interaction without another option, tells the state.
 *
 * The secret is stored encrypted and never printed; of the client id only its last characters are. Anything
 * refused leaves what is set as it was, and the same again writes nothing. A change is written in one
 * transaction with its line of the Audit log, named `console`, which holds no secret.
 */
final class SetGooglePictureKeys extends Command
{
    public const string AUDIT_KEYS = 'platform.picture_sources.keys_set';

    public const string AUDIT_ON = 'platform.picture_sources.turned_on';

    public const string AUDIT_OFF = 'platform.picture_sources.turned_off';

    /** What every Google client id ends with; the part before it is the id's own. */
    private const string ID_ENDS = '.apps.googleusercontent.com';

    private const string CLIENT_ID = '/\A[A-Za-z0-9][A-Za-z0-9-]{5,119}\.apps\.googleusercontent\.com\z/';

    #[\Override]
    protected $signature = 'media:google-picture-keys
        {--on : Turn Google Drive on again, with the keys already set}
        {--off : Turn Google Drive off and keep the keys}
        {--show : Show whether keys are set and Google Drive is on}';

    #[\Override]
    protected $description = 'Set the Google keys for picking pictures in Google Drive, switch it on or off, or show its state';

    public function handle(PlatformSettings $settings): int
    {
        $options = array_values(array_filter(['on', 'off', 'show'], fn (string $name): bool => $this->option($name) === true));
        if (count($options) > 1) {
            return $this->refuse('Give one of --on, --off and --show.');
        }

        return match ($options[0] ?? null) {
            'on' => $this->turn($settings, true),
            'off' => $this->turn($settings, false),
            'show' => $this->show($settings),
            default => $this->input->isInteractive() ? $this->askForKeys($settings) : $this->show($settings),
        };
    }

    private function askForKeys(PlatformSettings $settings): int
    {
        $id = trim(Cast::string($this->ask('Client ID (ends with '.self::ID_ENDS.')')));
        if (preg_match(self::CLIENT_ID, $id) !== 1) {
            return $this->refuse('That is not a Google client ID; it ends with '.self::ID_ENDS.'.');
        }
        // no fallback: where the terminal cannot hide the answer, the command stops instead of showing it
        $secret = trim(Cast::string($this->secret('Client secret (not shown)', false)));
        if ($secret === '' || preg_match('/\A[\x21-\x7E]{1,255}\z/', $secret) !== 1) {
            return $this->refuse('The client secret is empty or holds characters no Google secret has.');
        }

        $written = $this->write($settings, self::AUDIT_KEYS, static function (?array $row) use ($id, $secret): ?array {
            $same = $row !== null && ($row['client_id'] ?? null) === $id && ($row['drive'] ?? null) === true
                && hash_equals(SecretCipher::decrypt(Cast::string($row['client_secret'] ?? null)), $secret);

            return $same ? null : ['client_id' => $id, 'client_secret' => SecretCipher::encrypt($secret), 'drive' => true];
        });

        $this->info($written
            ? 'Keys set (client ID '.self::ending($id).'). Google Drive is on.'
            : 'The same keys are already set and Google Drive is on. Nothing was changed.');

        return self::SUCCESS;
    }

    private function turn(PlatformSettings $settings, bool $on): int
    {
        $row = $settings->get(PictureSources::GROUP, PictureSources::KEY);
        if (! self::filled($row)) {
            return $this->refuse('No keys are set. Run the command without an option to set them.');
        }
        if ($on && ! self::readable($row)) {
            return $this->refuse('The stored secret can no longer be read, so Google Drive cannot work. Run the command without an option to set the keys again.');
        }
        $written = $this->write($settings, $on ? self::AUDIT_ON : self::AUDIT_OFF, static fn (?array $row): ?array => $row === null || ($row['drive'] ?? null) === $on ? null : [...$row, 'drive' => $on]);

        $this->info('Google Drive is '.($written ? '' : 'already ').($on ? 'on.' : 'off.').($written ? '' : ' Nothing was changed.'));

        return self::SUCCESS;
    }

    private function show(PlatformSettings $settings): int
    {
        $row = $settings->get(PictureSources::GROUP, PictureSources::KEY);
        if (! self::filled($row)) {
            $this->warn('No keys are set: Google Drive is off.');

            return self::SUCCESS;
        }
        $this->info('Keys are set (client ID '.self::ending(Cast::string($row['client_id'] ?? null)).'). Google Drive is '.(($row['drive'] ?? null) === true ? 'on.' : 'off.'));
        if (! self::readable($row)) {
            $this->warn('The stored secret can no longer be read, so Google Drive does not work: set the keys again.');
        }

        return self::SUCCESS;
    }

    /**
     * Writes what $change makes of the stored row, with its line of the Audit log; false when it changes nothing.
     * Writers queue on an advisory lock taken first: a row lock locks nothing while no row exists.
     *
     * @param  callable(array<string, mixed>|null): (array<string, mixed>|null)  $change
     */
    private function write(PlatformSettings $settings, string $action, callable $change): bool
    {
        return DB::transaction(static function () use ($settings, $action, $change): bool {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['platform_settings:'.PictureSources::GROUP.':'.PictureSources::KEY]);
            $row = $settings->change(PictureSources::GROUP, PictureSources::KEY, $change);
            if ($row === null) {
                return false;
            }
            Audit::recordOrFail($action, [
                'site_id' => null,
                'actor_label' => 'console',
                'meta' => ['client_id' => self::ending(Cast::string($row['client_id'] ?? null)), 'drive' => $row['drive'] ?? null],
            ]);

            return true;
        });
    }

    private function refuse(string $why): int
    {
        $this->error($why.' Nothing was changed.');

        return self::FAILURE;
    }

    /** @param  array<string, mixed>|null  $row */
    private static function filled(?array $row): bool
    {
        return $row !== null && Cast::string($row['client_id'] ?? null) !== '' && Cast::string($row['client_secret'] ?? null) !== '';
    }

    /**
     * Whether the settings key still opens the stored secret.
     *
     * @param  array<string, mixed>|null  $row
     */
    private static function readable(?array $row): bool
    {
        return SecretCipher::decrypt(Cast::string($row['client_secret'] ?? null)) !== '';
    }

    /** The last four characters of the id's own part, enough to tell two apps apart. */
    private static function ending(string $id): string
    {
        return '…'.substr(str_ends_with($id, self::ID_ENDS) ? substr($id, 0, -strlen(self::ID_ENDS)) : $id, -4);
    }
}
