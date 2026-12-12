<?php

declare(strict_types=1);

namespace App\Modules\Signup\Support;

use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Tenancy\Support\EmailAddress;

/**
 * Whether an email belongs to a throw-away (disposable) mail service, which sign-up refuses.
 *
 * Two lists: the pinned snapshot of the CC0 disposable-email-domains project (Data/, its source
 * commit and hash below, refreshed only by a pull request), and the domains staff add in
 * platform_settings (group `signup`, key `disposable_domains`, value {"domains": ["…"]}). A domain
 * matches when it, or any parent domain of it, is on either list: x.y.mailinator.com matches
 * mailinator.com. A bare top-level name is never matched.
 */
final class DisposableEmail
{
    public const string SNAPSHOT_COMMIT = 'b1f44bca6fa9770956651a68d6f55b8f05d1c45a';

    public const string SNAPSHOT_SHA256 = '24c56d590a66d26d31210c65c1ba91a0fcde04834a0e3c067fe2d8aac869a5df';

    public const string SETTINGS_GROUP = 'signup';

    public const string SETTINGS_KEY = 'disposable_domains';

    public function __construct(private readonly PlatformSettings $settings) {}

    /** Whether the address (or a bare domain) is on a disposable service; false for no valid address. */
    public function matches(string $emailOrDomain): bool
    {
        $domain = str_contains($emailOrDomain, '@')
            ? EmailAddress::domain($emailOrDomain)
            : EmailAddress::asciiDomain($emailOrDomain);
        if ($domain === null) {
            return false;
        }

        $snapshot = self::snapshot();
        $staff = null;
        foreach (self::selfAndParents($domain) as $candidate) {
            if (isset($snapshot[$candidate])) {
                return true;
            }
            $staff ??= $this->staffDomains();
            if (isset($staff[$candidate])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The pinned snapshot, one key per domain. Read from the file on each call: opcache keeps the
     * array in shared memory, so nothing is held per worker.
     *
     * @return array<string, true>
     */
    public static function snapshot(): array
    {
        $domains = require __DIR__.'/../Data/disposable-email-domains.php';

        /** @var array<string, true> */
        return is_array($domains) ? $domains : [];
    }

    /**
     * The domain and each parent with at least two labels: a.b.example.com → a.b.example.com,
     * b.example.com, example.com.
     *
     * @return list<string>
     */
    private static function selfAndParents(string $domain): array
    {
        $labels = explode('.', $domain);
        $out = [];
        for ($i = 0; $i <= count($labels) - 2; $i++) {
            $out[] = implode('.', array_slice($labels, $i));
        }

        return $out;
    }

    /** @return array<string, true> */
    private function staffDomains(): array
    {
        $row = $this->settings->get(self::SETTINGS_GROUP, self::SETTINGS_KEY);
        $listed = is_array($row) && is_array($row['domains'] ?? null) ? $row['domains'] : [];

        $out = [];
        foreach ($listed as $entry) {
            $domain = is_string($entry) ? EmailAddress::asciiDomain(ltrim(trim($entry), '@.')) : null;
            if ($domain !== null) {
                $out[$domain] = true;
            }
        }

        return $out;
    }
}
