<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Laravel\Passport\Passport;

/**
 * Whether outside applications may connect to websites right now: the switch is on and Passport's two
 * key files are readable. Both are looked at on every request, so new keys need no restart. Keeps nothing.
 */
final readonly class McpConnections
{
    private const string KEYS_MISSING = 'mcp:keys-missing-reported';

    public function available(): bool
    {
        if (config('mcp.connections.enabled') !== true) {
            return false;
        }

        foreach (['oauth-private.key', 'oauth-public.key'] as $file) {
            $path = Passport::keyPath($file);
            clearstatcache(true, $path);
            if (! is_file($path) || ! is_readable($path)) {
                $this->reportMissingKeys();

                return false;
            }
        }

        return true;
    }

    /**
     * Whether a program, not a person's browser, reads the answer at this address: its errors are JSON.
     * Every address of the module on the platform host except the consent screen.
     */
    public static function answersProgram(Request $request): bool
    {
        return $request->getHost() === config('tenancy.platform_host')
            && $request->is('mcp/*', '.well-known/oauth-*')
            && ! $request->is('mcp/oauth/authorize');
    }

    /** At most one line an hour, however many calls come in. */
    private function reportMissingKeys(): void
    {
        if (Cache::add(self::KEYS_MISSING, true, 3600)) {
            Log::critical('MCP connections are switched on but the signing keys cannot be read: every MCP address answers 404.');
        }
    }
}
