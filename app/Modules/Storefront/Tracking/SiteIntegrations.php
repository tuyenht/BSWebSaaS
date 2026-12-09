<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking;

use App\Modules\Shared\Contracts\SecretBox;
use Closure;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * Reads and writes the current website's tracking tools (site_integrations, RLS-scoped to the site
 * in context). Writes require settings.manage, like every site-wide settings tab, and accept only
 * what the page can send: a known tool, an id that fits it, a strategy/scope/share the tool offers.
 * A token is stored encrypted and is read back only through secret(), on the server.
 */
final readonly class SiteIntegrations
{
    /**
     * A tool's token: at least TOKEN_MIN characters, so the last four shown on the page reveal little,
     * and at most TOKEN_MAX bytes, so its ciphertext (about 1.8× plus 200) stays under the table's 8000.
     */
    public const int TOKEN_MIN = 16;

    public const int TOKEN_MAX = 2048;

    /** The plan feature a token only the server copy uses needs (with the website's `server_side` switch). */
    public const string FEATURE_SERVER_SIDE = 'tracking.server_side';

    public function __construct(private SecretBox $box) {}

    /** @return array<string, SiteIntegration> the website's tools by key (one query; the ciphertext stays in the table) */
    public function all(): array
    {
        /** @var array<string, SiteIntegration> */
        return SiteIntegration::query()
            ->select(['id', 'site_id', 'provider', 'enabled', 'public_id', 'secret_last4', 'load_strategy', 'tag_scope', 'sample_rate'])
            ->orderBy('provider')
            ->get()
            ->keyBy('provider')
            ->all();
    }

    /**
     * Saves one tool. $publicId null keeps no id; $secret null keeps the stored token, '' removes it.
     * Switching a tool on with no strategy/scope/share given starts it at the recommended ones.
     */
    public function save(
        string $provider,
        bool $enabled,
        ?string $publicId,
        #[\SensitiveParameter] ?string $secret = null,
        ?string $loadStrategy = null,
        ?string $tagScope = null,
        ?int $sampleRate = null,
    ): SiteIntegration {
        abort_unless(Gate::allows('settings.manage'), 403);

        $tool = TrackingProviders::get($provider) ?? throw new InvalidArgumentException("Unknown tracking tool [{$provider}].");
        $publicId = $publicId === null ? null : trim($publicId);
        if ($publicId === '') {
            $publicId = null;
        }
        if ($publicId !== null && ! TrackingProviders::accepts($provider, $publicId)) {
            throw new InvalidArgumentException("The id does not fit [{$provider}].");
        }
        if ($enabled && $publicId === null) {
            throw new InvalidArgumentException("[{$provider}] cannot be switched on without its id.");
        }
        if ($secret !== null && ! $tool['secret']) {
            throw new InvalidArgumentException("[{$provider}] takes no token.");
        }
        $secret = $secret === null ? null : trim($secret);
        if ($secret !== null && $secret !== '' && (mb_strlen($secret) < self::TOKEN_MIN || strlen($secret) > self::TOKEN_MAX || preg_match('/\p{Cc}/u', $secret) !== 0)) {
            // shorter would make the last four shown on the page most of the token; longer than any tool issues
            throw new InvalidArgumentException("[{$provider}] token must be one line of ".self::TOKEN_MIN.'–'.self::TOKEN_MAX.' characters (bytes at most).');
        }
        if ($loadStrategy !== null && ! in_array($loadStrategy, TrackingProviders::strategies($provider), true)) {
            throw new InvalidArgumentException("[{$provider}] does not offer the [{$loadStrategy}] strategy.");
        }
        if ($tagScope !== null && (! TrackingProviders::scopable($provider) || ! in_array($tagScope, ['all', 'campaign'], true))) {
            throw new InvalidArgumentException("[{$provider}] does not offer the [{$tagScope}] scope.");
        }
        if ($sampleRate !== null && (! $tool['replay'] || ! in_array($sampleRate, TrackingProviders::SAMPLE_RATES, true))) {
            throw new InvalidArgumentException("[{$provider}] does not offer a {$sampleRate}% share.");
        }

        // read first, so an edit makes no failed insert; a double submit or a second tab on a new tool
        // finds the row the first one made (createOrFirst in a savepoint, no 500)
        $row = SiteIntegration::query()->firstOrCreate(['provider' => $provider]);
        $row->enabled = $enabled;
        $row->public_id = $publicId;
        if ($secret !== null) {
            $row->secret_enc = $secret === '' ? null : $this->box->encrypt($secret);
            $row->secret_last4 = $secret === '' ? null : mb_substr($secret, -4);
        }
        if ($enabled) {
            $row->load_strategy = $loadStrategy ?? $row->load_strategy ?? TrackingProviders::recommendedStrategy($provider);
            $row->tag_scope = $tagScope ?? $row->tag_scope ?? TrackingProviders::recommendedScope($provider);
            $row->sample_rate = $sampleRate ?? $row->sample_rate ?? ($tool['replay'] ? TrackingProviders::SAMPLE_RATE_RECOMMENDED : null);
        } else {
            // switched off: the page forgets the overrides, so switching on again starts from the recommended ones
            $row->load_strategy = $row->tag_scope = null;
            $row->sample_rate = null;
        }
        $row->save();

        return $row;
    }

    /**
     * The tools whose stored token can still be decrypted (one query): the page says «saved» only for
     * those, and asks again for one the key no longer opens.
     *
     * @return array<string, true>
     */
    public function readableSecrets(): array
    {
        $readable = [];
        foreach (SiteIntegration::query()->whereNotNull('secret_enc')->pluck('secret_enc', 'provider') as $provider => $stored) {
            if (is_string($stored) && $this->box->decrypt($stored) !== '') {
                $readable[(string) $provider] = true;
            }
        }

        return $readable;
    }

    /**
     * The switched-on tools among $providers that have an id, each with its plain token (null when none
     * is stored or it can no longer be decrypted), for a send from the server: one query, in the
     * website in context, and the tokens stay in the caller's memory only.
     *
     * @param  list<string>  $providers
     * @return array<string, array{public_id: string, token: string|null}>
     */
    public function serverCredentials(array $providers): array
    {
        $tools = [];
        $rows = SiteIntegration::query()
            ->select(['id', 'provider', 'public_id', 'secret_enc'])
            ->where('enabled', true)
            ->whereIn('provider', $providers)
            ->whereNotNull('public_id')
            ->orderBy('provider')
            ->get();
        foreach ($rows as $row) {
            $plain = is_string($row->secret_enc) ? $this->box->decrypt($row->secret_enc) : '';
            $tools[$row->provider] = ['public_id' => (string) $row->public_id, 'token' => $plain === '' ? null : $plain];
        }

        return $tools;
    }

    /**
     * The tools among $providers whose token can be used from the server now: switched on, with an id
     * TrackingProviders accepts and a token that can still be read; a token only the server copy uses
     * (TrackingProviders::SERVER_SIDE_SECRETS) also needs $serverSide — the website's `server_side`
     * switch and its plan's FEATURE_SERVER_SIDE — asked only when such a tool is among them. The one
     * rule for a lead (Leads\SendLeadConversion) and for «Gửi sự kiện thử» (TestEvent).
     *
     * @param  list<string>  $providers
     * @param  Closure(): bool  $serverSide
     * @return array<string, array{public_id: string, token: string}>
     */
    public function usableCredentials(array $providers, Closure $serverSide): array
    {
        $allowed = null;
        $usable = [];
        foreach ($this->serverCredentials($providers) as $provider => $tool) {
            if ($tool['token'] === null || ! TrackingProviders::accepts($provider, $tool['public_id'])) {
                continue;
            }
            if (in_array($provider, TrackingProviders::SERVER_SIDE_SECRETS, true)) {
                $allowed ??= $serverSide();
                if (! $allowed) {
                    continue;
                }
            }
            $usable[$provider] = ['public_id' => $tool['public_id'], 'token' => $tool['token']];
        }

        return $usable;
    }

    /** The tool's plain token, or null when none is stored (or it can no longer be decrypted). */
    public function secret(string $provider): ?string
    {
        $stored = SiteIntegration::query()->where('provider', $provider)->value('secret_enc');
        $plain = is_string($stored) ? $this->box->decrypt($stored) : '';

        return $plain === '' ? null : $plain;
    }
}
