<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking;

use App\Modules\Shared\Contracts\SecretBox;
use App\Modules\Storefront\Tracking\Webhook\WebhookAddress;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Entitlement\Entitlement;
use Closure;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * Reads and writes the current website's tracking tools (site_integrations, RLS-scoped to the site
 * in context). Writes require settings.manage, like every site-wide settings tab, and accept only
 * what the page can send: a known tool, an id that fits it, a strategy/scope/share the tool offers.
 * A token is stored encrypted and is read back only through secret(), on the server.
 *
 * The webhook («Gửi khách liên hệ sang phần mềm khác») is saved and read apart (saveWebhook(),
 * webhook()): its address works like a password, so it never goes in public_id. Its secret_enc holds
 * one encrypted JSON value, {"url": the address, "key": the signing key} — one ciphertext, so the
 * address and its key can never be half-written or come from two different saves; secret_last4 holds
 * the last four characters of the address's host (the table wants a value whenever secret_enc is set;
 * the page reads none of it, it only says an address is saved, and the host is the one part of the
 * address the logs carry too), never any of the key. The key is made here, 32 random bytes as 64
 * hexadecimal characters, with every new address saved, so a receiver the website stopped sending to
 * cannot sign for the next one; it is kept while the address stays the same (the field left empty,
 * the switch flipped, the same address saved again) until the website asks for a new one
 * (renewWebhookKey()). Both writes read the row under a lock, so neither undoes the other.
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

    /**
     * The plan feature every tool needs (off on the free trial): without it no tool is switched on or
     * given a token or address here, none is printed on the website (GoogleTag, the consent banner) and
     * no lead is sent to one. What a website stored while it had the feature is kept as it is.
     */
    public const string FEATURE_INTEGRATIONS = 'tracking.integrations';

    public function __construct(private SecretBox $box) {}

    /** Whether the current website may use its tools (FEATURE_INTEGRATIONS); never without a website. */
    public static function allowed(): bool
    {
        return app(CurrentSite::class)->hasId() && app(Entitlement::class)->featureEnabled(self::FEATURE_INTEGRATIONS);
    }

    /**
     * allowed() as a column of a query that already reads the website's tools, so a page pays no query
     * for it: select it, then pass what a row holds to allowedFrom(). Only inside a website.
     *
     * @return array{0: literal-string, 1: list<int|string>} the SQL and its bindings
     */
    public static function allowedColumn(): array
    {
        [$sql, $bindings] = app(Entitlement::class)->featureValueExpression(self::FEATURE_INTEGRATIONS);
        /** @var literal-string $column built from constants only; the key and the website go in the bindings */
        $column = "({$sql}) as integrations_allowed";

        return [$column, $bindings];
    }

    /** allowed() from the column allowedColumn() added (the stored jsonb, or null for the registry default). */
    public static function allowedFrom(mixed $stored): bool
    {
        return (bool) app(Entitlement::class)->valueFrom($stored, self::FEATURE_INTEGRATIONS);
    }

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
        // without the plan's feature a tool may only be switched off or lose its token
        if (($enabled || ($secret !== null && trim($secret) !== '')) && ! self::allowed()) {
            throw new InvalidArgumentException('The website\'s plan does not include tracking tools.');
        }
        if ($provider === TrackingProviders::WEBHOOK) {
            throw new InvalidArgumentException('The webhook is saved with saveWebhook().');
        }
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

    /**
     * Saves the webhook: switched on or off, and $url, when given, as its new address (null keeps the
     * stored one). Switching it on needs an address, given or stored. A new signing key is made with
     * every address that differs from the stored one; the same address keeps its key.
     */
    public function saveWebhook(bool $enabled, #[\SensitiveParameter] ?string $url = null): SiteIntegration
    {
        abort_unless(Gate::allows('settings.manage'), 403);

        $url = $url === null ? null : trim($url);
        // without the plan's feature the webhook may only be switched off
        if (($enabled || $url !== null) && ! self::allowed()) {
            throw new InvalidArgumentException('The website\'s plan does not include tracking tools.');
        }
        if ($url !== null && WebhookAddress::problem($url) !== null) {
            throw new InvalidArgumentException('The webhook address is not one that may be saved.');
        }

        return (new SiteIntegration)->getConnection()->transaction(function () use ($enabled, $url): SiteIntegration {
            // locked until the write is done: a key renewed at the same moment is read here, or waits for this save
            $row = SiteIntegration::query()->lockForUpdate()->firstOrNew(['provider' => TrackingProviders::WEBHOOK]);
            $stored = is_string($row->secret_enc) ? $this->openWebhook($row->secret_enc) : null;
            $url ??= $stored['url'] ?? null;
            if ($enabled && $url === null) {
                throw new InvalidArgumentException('The webhook cannot be switched on without its address.');
            }
            $row->enabled = $enabled;
            $row->public_id = null;
            $row->load_strategy = $row->tag_scope = null;
            $row->sample_rate = null;
            if ($url !== null) {
                $row->secret_enc = $this->sealWebhook($url, $stored !== null && $stored['url'] === $url ? $stored['key'] : self::newWebhookKey());
                $row->secret_last4 = substr(WebhookAddress::host($url), -4);
            }
            $row->save();

            return $row;
        });
    }

    /**
     * Makes a new signing key for the stored webhook address; the address and the switch stay as they
     * are and the old key signs nothing from then on (a waiting lead reads the key when it is sent).
     * Needs the same right and plan feature as saving an address. Returns the new key's last four
     * characters, or null when no address that can still be read is stored.
     */
    public function renewWebhookKey(): ?string
    {
        abort_unless(Gate::allows('settings.manage'), 403);
        if (! self::allowed()) {
            throw new InvalidArgumentException('The website\'s plan does not include tracking tools.');
        }

        return (new SiteIntegration)->getConnection()->transaction(function (): ?string {
            $row = SiteIntegration::query()->where('provider', TrackingProviders::WEBHOOK)->lockForUpdate()->first();
            $stored = $row instanceof SiteIntegration && is_string($row->secret_enc) ? $this->openWebhook($row->secret_enc) : null;
            if ($stored === null) {
                return null;
            }
            $key = self::newWebhookKey();
            $row->secret_enc = $this->sealWebhook($stored['url'], $key);
            $row->save();

            return substr($key, -4);
        });
    }

    private static function newWebhookKey(): string
    {
        return bin2hex(random_bytes(32));
    }

    private function sealWebhook(#[\SensitiveParameter] string $url, #[\SensitiveParameter] string $key): string
    {
        return $this->box->encrypt(json_encode(['url' => $url, 'key' => $key], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * The website's webhook as stored (one query): whether it is switched on, its address and its
     * signing key; null when none is stored, or what is stored can no longer be decrypted or no longer
     * meets the address rules. For the server (the lead sender, «Gửi sự kiện thử», the page's «saved»
     * state and the key's last four characters): neither value may reach a log, a cache or a queued job.
     * The address never reaches a page; the key does only as the answer to a member with
     * settings.manage who asked to see or copy it.
     *
     * @return array{enabled: bool, url: string, key: string}|null
     */
    public function webhook(): ?array
    {
        $row = SiteIntegration::query()->select(['id', 'enabled', 'secret_enc'])->where('provider', TrackingProviders::WEBHOOK)->first();
        $stored = $row instanceof SiteIntegration && is_string($row->secret_enc) ? $this->openWebhook($row->secret_enc) : null;

        return $stored === null ? null : ['enabled' => $row->enabled === true] + $stored;
    }

    /** @return array{url: string, key: string}|null */
    private function openWebhook(string $payload): ?array
    {
        $plain = $this->box->decrypt($payload);
        $value = $plain === '' ? null : json_decode($plain, true);
        if (! is_array($value) || ! is_string($value['url'] ?? null) || ! is_string($value['key'] ?? null)
            || WebhookAddress::problem($value['url']) !== null || preg_match('/\A[0-9a-f]{64}\z/', $value['key']) !== 1) {
            return null;
        }

        return ['url' => $value['url'], 'key' => $value['key']];
    }

    /** The tool's plain token, or null when none is stored (or it can no longer be decrypted). */
    public function secret(string $provider): ?string
    {
        $stored = SiteIntegration::query()->where('provider', $provider)->value('secret_enc');
        $plain = is_string($stored) ? $this->box->decrypt($stored) : '';

        return $plain === '' ? null : $plain;
    }
}
