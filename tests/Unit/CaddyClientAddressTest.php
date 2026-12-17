<?php

declare(strict_types=1);

/*
 * Caddy trusts CF-Connecting-Ip whenever the peer is a Cloudflare address. Only hosts proxied by our
 * own Cloudflare zone may forward that resolved address ({client_ip}); a host that resolves straight
 * to the server can be reached by anyone's Cloudflare Worker, which sets the header at will, so it must
 * forward the TCP peer ({remote_host}).
 */

function caddyfile(): string
{
    return (string) file_get_contents(dirname(__DIR__, 2).'/docker/caddy/Caddyfile');
}

/**
 * @return list<string> the body of the top-level site block whose address line is $address
 */
function caddySiteBlock(string $address): array
{
    $lines = explode("\n", caddyfile());
    $start = array_search($address.' {', $lines, true);
    expect($start)->not->toBeFalse("site block {$address} not found");

    $body = [];
    for ($i = (int) $start + 1; $i < count($lines) && $lines[$i] !== '}'; $i++) {
        $body[] = $lines[$i];
    }

    return $body;
}

it('forwards the TCP peer, not CF-Connecting-Ip, on the DNS-only console host', function (): void {
    $forwarded = array_values(array_filter(caddySiteBlock('website.baoson.net'), fn (string $l): bool => str_contains($l, 'header_up X-Forwarded-For')));

    expect($forwarded)->toHaveCount(1)
        ->and(trim($forwarded[0]))->toBe('header_up X-Forwarded-For {remote_host}');
});

it('trusts CF-Connecting-Ip on the tenant block only for the platform zone', function (): void {
    $body = implode("\n", array_filter(caddySiteBlock(':443'), fn (string $l): bool => ! str_starts_with(ltrim($l), '#')));

    expect(preg_match('/@platform_zone \{\s*host \*\.baoson\.net\s*expression `\{http\.request\.tls\.server_name\}\.endsWith\(\'\.baoson\.net\'\)`\s*\}/', $body))->toBe(1, 'the platform branch must check both Host and SNI')
        ->and(preg_match('/handle @platform_zone \{\s*reverse_proxy app:80 \{\s*header_up X-Forwarded-For \{client_ip\}/', $body))->toBe(1)
        ->and(preg_match('/handle \{\s*reverse_proxy app:80 \{\s*header_up X-Forwarded-For \{remote_host\}/', $body))->toBe(1)
        ->and(substr_count($body, '{client_ip}'))->toBe(1);
});
