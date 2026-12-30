<?php

use App\Modules\Admin\Support\Mail\MailDnsRecords;
use App\Modules\Tenancy\Domains\AuthoritativeDnsLookup;
use App\Modules\Tenancy\Domains\DnsLookup;
use App\Modules\Tenancy\Domains\DnsReply;
use App\Modules\Tenancy\Domains\DnsTransport;
use App\Modules\Tenancy\Domains\Pointing;
use App\Modules\Tenancy\Domains\SystemDnsLookup;
use Tests\Fixtures\FakeDnsServers;

/*
 * Which DNS the domain checks read: the domains' own authoritative servers by default, the server's
 * resolver only when `tenancy.custom_domains.dns_mode` says `system`. Both sides of the pointing
 * check (the customer's domain and the host customers point at) go through the same lookup.
 */

it('reads DNS from the authoritative servers by default', function (): void {
    expect(config('tenancy.custom_domains.dns_mode'))->toBe('authoritative')
        ->and(app(DnsLookup::class))->toBeInstanceOf(AuthoritativeDnsLookup::class);
});

it('reads DNS through the system resolver when told to', function (): void {
    config(['tenancy.custom_domains.dns_mode' => 'system']);

    expect(app(DnsLookup::class))->toBeInstanceOf(SystemDnsLookup::class);
});

it('reads both the domain and the target host from their authoritative servers', function (): void {
    config(['tenancy.custom_domains.target' => 'website.baoson.net']);
    $dns = (new FakeDnsServers)
        ->zone('vn', '45.1.0.1')
        ->zone('net', '45.1.0.2')
        ->delegate('45.1.0.1', 'congty.vn', ['ns1.congty.vn' => ['45.2.0.1']])
        ->answer('45.2.0.1', 'congty.vn', 'A', FakeDnsServers::aa([['congty.vn', 'A', '104.21.0.10']]))
        ->answer('45.2.0.1', 'khac.congty.vn', 'A', FakeDnsServers::aa([['khac.congty.vn', 'A', '104.21.0.99']]))
        ->delegate('45.1.0.2', 'baoson.net', ['ns1.baoson.net' => ['45.3.0.1']])
        ->answer('45.3.0.1', 'website.baoson.net', 'A', FakeDnsServers::aa([['website.baoson.net', 'A', '104.21.0.10']]))
        // the .vn registry's own word: no such name
        ->answer('45.1.0.1', 'chua.vn', 'A', FakeDnsServers::aa([], DnsReply::NXDOMAIN))
        ->answer('45.1.0.1', 'chua.vn', 'AAAA', FakeDnsServers::aa([], DnsReply::NXDOMAIN));
    app()->instance(DnsTransport::class, $dns);

    $pointing = app(Pointing::class);

    expect($pointing->targetResolves())->toBeTrue()
        ->and($pointing->problem('congty.vn'))->toBeNull()
        ->and($pointing->problem('khac.congty.vn'))->toBe('points_elsewhere')
        ->and($pointing->problem('chua.vn'))->toBe('not_pointing')
        ->and(collect($dns->asked)->pluck('server')->unique()->values()->all())
        ->toContain('45.2.0.1', '45.3.0.1');

    // The domain's server stops answering: unknown, never "not pointing".
    $dns->dead = ['45.2.0.1'];

    expect(app(Pointing::class)->problem('congty.vn'))->toBe('dns_unknown');
});

it('reads the mail records (SPF, DKIM, DMARC) through the same lookup, from the authoritative servers', function (): void {
    $dns = (new FakeDnsServers)
        ->zone('vn', '45.1.0.1')
        ->delegate('45.1.0.1', 'congty.vn', ['ns1.congty.vn' => ['45.2.0.1']])
        ->answer('45.2.0.1', 'congty.vn', 'TXT', FakeDnsServers::aa([['congty.vn', 'TXT', 'v=spf1 include:sendgrid.net ~all']]))
        ->answer('45.2.0.1', 's1._domainkey.congty.vn', 'TXT', FakeDnsServers::aa([['s1._domainkey.congty.vn', 'TXT', 'v=DKIM1; k=rsa; p=MIGfMA0GCSqGSIb3DQEBAQUAA4GNADCBiQKBgQC']]))
        ->answer('45.2.0.1', '_dmarc.congty.vn', 'TXT', FakeDnsServers::aa([['_dmarc.congty.vn', 'TXT', 'v=DMARC1; p=none']]));
    app()->instance(DnsTransport::class, $dns);

    expect((new MailDnsRecords(app(DnsLookup::class)))->check('congty.vn', 'sendgrid'))->toBe([
        'spf' => ['code' => 'ok', 'host' => 'congty.vn'],
        'dkim' => ['code' => 'ok', 'host' => 's1._domainkey.congty.vn'],
        'dmarc' => ['code' => 'ok', 'host' => '_dmarc.congty.vn'],
    ])->and(collect($dns->asked)->pluck('server')->unique()->values()->all())->toContain('45.2.0.1');

    // Servers that give no answer: the records read as not found, never as a guess.
    $dns->dead = ['45.2.0.1'];

    expect((new MailDnsRecords(app(DnsLookup::class)))->check('congty.vn', 'mailgun')['spf'])->toBe(['code' => 'missing', 'host' => 'congty.vn']);
});

it('asks for the target host once more when no answer came, and never after a definite one', function (array $answers, bool $resolves, int $asked): void {
    $dns = new class($answers) implements DnsLookup
    {
        public int $asked = 0;

        /** @param list<list<string>|false|null> $answers */
        public function __construct(private readonly array $answers) {}

        public function addresses(string $host): array|false|null
        {
            return $this->answers[$this->asked++];
        }

        public function txt(string $host): ?array
        {
            return null;
        }
    };

    expect((new Pointing($dns))->targetResolves())->toBe($resolves)
        ->and($dns->asked)->toBe($asked);
})->with([
    'answered at once' => [[['104.21.0.10']], true, 1],
    'answered the second time' => [[null, ['104.21.0.10']], true, 2],
    'silent twice' => [[null, null], false, 2],
    'nothing there' => [[[]], false, 1],
    'servers that do not serve it' => [[false], false, 1],
]);
