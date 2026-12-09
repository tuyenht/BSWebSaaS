<?php

use App\Modules\Storefront\Tracking\Webhook\LeadWebhookPayload;
use App\Modules\Storefront\Tracking\Webhook\WebhookAddress;
use App\Modules\Storefront\Tracking\Webhook\WebhookOutcome;
use App\Modules\Storefront\Tracking\Webhook\WebhookSender;
use Carbon\CarbonImmutable;

/*
 * The webhook's address («Gửi khách liên hệ sang phần mềm khác»): what may be saved, which resolved
 * addresses a send may reach, how a POST is signed, what its body holds and which answers are tried again.
 */

it('saves only a public https address with a domain name', function (string $url, ?string $problem): void {
    expect(WebhookAddress::problem($url))->toBe($problem);
})->with([
    'Zapier' => ['https://hooks.zapier.com/hooks/catch/123456/abcdef/', null],
    'Make, upper-case scheme' => ['HTTPS://hook.eu1.make.com/abc123', null],
    'a port and a query' => ['https://crm.example.vn:8443/api/leads?token=abc', null],
    'a punycode domain' => ['https://xn--bcher-kva.example/hook', null],
    'empty' => ['', 'format'],
    'http' => ['http://hooks.zapier.com/x', 'format'],
    'no scheme' => ['hooks.zapier.com/x', 'format'],
    'javascript link' => ['javascript:alert(1)', 'format'],
    'data link with blanks' => [" d\tata:text/html,x", 'format'],
    'vbscript link' => ['VBScript:msgbox', 'format'],
    'a space inside' => ['https://hooks.zapier.com/a b', 'format'],
    'a backslash' => ['https://hooks.zapier.com\\@evil.test/', 'format'],
    'a control character' => ["https://hooks.zapier.com/\x01", 'format'],
    'non-ASCII host' => ['https://bücher.example/hook', 'format'],
    'no host' => ['https:///path', 'format'],
    'a port out of range' => ['https://hooks.zapier.com:70000/', 'format'],
    'a numeric top-level domain' => ['https://hooks.zapier.123/', 'ip'],
    'user and password' => ['https://user:pass@hooks.zapier.com/x', 'userinfo'],
    'a user alone' => ['https://user@hooks.zapier.com/x', 'userinfo'],
    'an @ hiding another host' => ['https://hooks.zapier.com@169.254.169.254/', 'userinfo'],
    'too long' => ['https://hooks.zapier.com/'.str_repeat('a', 2048), 'long'],
    'IPv4 literal' => ['https://203.0.113.10/hook', 'ip'],
    'metadata address' => ['https://169.254.169.254/latest/meta-data', 'ip'],
    'IPv6 literal' => ['https://[::1]/hook', 'ip'],
    'decimal IPv4' => ['https://2130706433/hook', 'ip'],
    'hex IPv4' => ['https://0x7f.0x0.0x0.0x1/hook', 'ip'],
    'localhost' => ['https://localhost/hook', 'private'],
    'a .localhost name' => ['https://crm.localhost/hook', 'private'],
    'a .local name' => ['https://printer.local/hook', 'private'],
    'a .internal name' => ['https://metadata.google.internal/computeMetadata', 'private'],
    'a .lan name' => ['https://crm.lan/x', 'private'],
    'a .home.arpa name' => ['https://nas.home.arpa/x', 'private'],
    'a bare machine name' => ['https://crm/hook', 'private'],
]);

it('lets a send reach only public unicast addresses', function (string $ip, bool $public): void {
    expect(WebhookAddress::publicIp($ip))->toBe($public);
})->with([
    'public IPv4' => ['8.8.8.8', true],
    'public IPv4 next to a private range' => ['172.32.0.1', true],
    'public IPv6' => ['2606:4700:4700::1111', true],
    'this network 0/8' => ['0.0.0.0', false],
    'private 10/8' => ['10.1.2.3', false],
    'shared address space 100.64/10' => ['100.64.0.1', false],
    'the top of 100.64/10' => ['100.127.255.254', false],
    'loopback' => ['127.0.0.1', false],
    'link-local' => ['169.254.10.10', false],
    'cloud metadata' => ['169.254.169.254', false],
    'private 172.16/12' => ['172.31.255.255', false],
    'IETF protocol 192.0.0/24' => ['192.0.0.170', false],
    'documentation 192.0.2/24' => ['192.0.2.1', false],
    'private 192.168/16' => ['192.168.1.1', false],
    'benchmarking 198.18/15' => ['198.19.0.1', false],
    'multicast' => ['224.0.0.251', false],
    'reserved 240/4' => ['250.1.1.1', false],
    'broadcast' => ['255.255.255.255', false],
    'IPv6 loopback' => ['::1', false],
    'IPv6 unspecified' => ['::', false],
    'IPv4-mapped IPv6 of loopback' => ['::ffff:127.0.0.1', false],
    'IPv4-mapped IPv6 of a public address' => ['::ffff:8.8.8.8', false],
    'NAT64' => ['64:ff9b::a9fe:a9fe', false],
    'unique local fc00::/7' => ['fd12:3456:789a::1', false],
    'link-local fe80::/10' => ['fe80::1', false],
    'IPv6 multicast' => ['ff02::1', false],
    'Teredo' => ['2001:0:4136:e378:8000:63bf:3fff:fdd2', false],
    'IPv6 documentation' => ['2001:db8::1', false],
    '6to4' => ['2002:a9fe:a9fe::1', false],
    'not an address' => ['hooks.zapier.com', false],
]);

it('signs the timestamp and the exact body with HMAC-SHA256', function (): void {
    $key = str_repeat('ab', 32);
    $body = '{"event":"lead.created","lead_id":"01JABC"}';

    $signature = WebhookSender::signature($key, $body, 1765270000);

    expect($signature)->toBe('t=1765270000,v1='.hash_hmac('sha256', '1765270000.'.$body, $key))
        ->and($signature)->toMatch('/\At=1765270000,v1=[0-9a-f]{64}\z/')
        ->and(WebhookSender::signature($key, $body.' ', 1765270000))->not->toBe($signature)
        ->and(WebhookSender::signature($key, $body, 1765270001))->not->toBe($signature)
        ->and(WebhookSender::signature(str_repeat('cd', 32), $body, 1765270000))->not->toBe($signature);
});

it('builds the lead body from what the website holds, in UTC', function (): void {
    $body = LeadWebhookPayload::lead('01JFORMLEADULID0000000000', 'Liên hệ', ['name' => 'Khách', 'consent' => 'Tôi đồng ý'], CarbonImmutable::parse('2026-12-09 10:04:05', 'Asia/Ho_Chi_Minh'), 'a.test');

    expect(json_decode($body, true))->toBe([
        'event' => 'lead.created',
        'test' => false,
        'lead_id' => '01JFORMLEADULID0000000000',
        'form' => 'Liên hệ',
        'fields' => ['name' => 'Khách', 'consent' => 'Tôi đồng ý'],
        'created_at' => '2026-12-09T03:04:05Z',
        'site' => 'a.test',
    ])->and($body)->toContain('"Liên hệ"')
        ->and(json_decode(LeadWebhookPayload::lead('u', 'f', [], CarbonImmutable::now(), 'a.test'))->fields)->toBeInstanceOf(stdClass::class)
        ->and(json_decode(LeadWebhookPayload::test('u', CarbonImmutable::now(), 'a.test'), true)['test'])->toBeTrue();
});

it('tries again only on a timeout-like answer', function (int $status, WebhookOutcome $outcome): void {
    expect(WebhookSender::outcome($status))->toBe($outcome);
})->with([
    [200, WebhookOutcome::Delivered], [204, WebhookOutcome::Delivered],
    [301, WebhookOutcome::Refused], [400, WebhookOutcome::Refused], [401, WebhookOutcome::Refused], [404, WebhookOutcome::Refused], [410, WebhookOutcome::Refused],
    [408, WebhookOutcome::Failed], [429, WebhookOutcome::Failed], [500, WebhookOutcome::Failed], [503, WebhookOutcome::Failed],
]);
