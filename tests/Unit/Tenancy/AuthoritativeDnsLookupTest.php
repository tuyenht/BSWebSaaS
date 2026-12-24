<?php

use App\Modules\Tenancy\Domains\AuthoritativeDnsLookup;
use App\Modules\Tenancy\Domains\DnsDeadline;
use App\Modules\Tenancy\Domains\DnsRecord;
use App\Modules\Tenancy\Domains\DnsReply;
use App\Modules\Tenancy\Domains\NetDnsTransport;
use NetDNS2\Packet\Request;
use Tests\Fixtures\FakeDnsServers;

/*
 * The custom-domain checks read DNS from each domain's own name servers, never a resolver's cache:
 * the walk from the zone above the registered name down referrals and aliases, taking only
 * authoritative answers. An answer with nothing in it is an empty list; a zone whose servers all
 * replied without one being in charge (lame, refusing, failing) is false for the addresses and an
 * empty list for TXT; a silent server or the time running out is "unknown" (null), which no caller
 * takes as pointing nor as failing.
 */

const VN_TLD = '45.1.0.1';
const NET_TLD = '45.1.0.2';
const COM_TLD = '45.1.0.3';
const PLATFORM = '104.21.0.10';

function adnsLookup(FakeDnsServers $servers, ?DnsDeadline $limit = null): AuthoritativeDnsLookup
{
    return new AuthoritativeDnsLookup($servers, $servers->clock(...), $limit);
}

/** @return list<string> the servers asked, in order */
function adnsAskedServers(FakeDnsServers $servers): array
{
    return array_map(static fn (array $q): string => $q['server'], $servers->asked);
}

it('follows the referral from the zone above to the domain\'s own servers and reads their answer', function (): void {
    $dns = (new FakeDnsServers)
        ->zone('vn', VN_TLD)
        ->delegate(VN_TLD, 'congty.vn', ['ns1.congty.vn' => ['45.2.0.1']])
        ->answer('45.2.0.1', 'congty.vn', 'A', FakeDnsServers::aa([['congty.vn', 'A', PLATFORM]]));

    expect(adnsLookup($dns)->addresses('CongTy.vn.'))->toBe([PLATFORM])
        ->and(collect($dns->asked)->every(fn (array $q): bool => $q['tcp'] === false))->toBeTrue()
        ->and(array_unique(adnsAskedServers($dns)))->toBe([VN_TLD, '45.2.0.1']);
});

it('starts above a two-label ending (com.vn) and walks up when that ending has no servers of its own', function (): void {
    $dns = (new FakeDnsServers)
        ->zone('vn', VN_TLD) // com.vn has no servers of its own here
        ->delegate(VN_TLD, 'shop.com.vn', ['ns1.shop.com.vn' => ['45.2.0.2']])
        ->answer('45.2.0.2', 'shop.com.vn', 'A', FakeDnsServers::aa([['shop.com.vn', 'A', PLATFORM]]));

    expect(adnsLookup($dns)->addresses('shop.com.vn'))->toBe([PLATFORM]);
});

it('follows an alias into another zone, starting again above that zone', function (): void {
    $dns = (new FakeDnsServers)
        ->zone('vn', VN_TLD)
        ->zone('net', NET_TLD)
        ->delegate(VN_TLD, 'congty.vn', ['ns1.congty.vn' => ['45.2.0.1']])
        ->answer('45.2.0.1', 'www.congty.vn', 'A', FakeDnsServers::aa([['www.congty.vn', 'CNAME', 'website.baoson.net']]))
        ->answer('45.2.0.1', 'www.congty.vn', 'AAAA', FakeDnsServers::aa([['www.congty.vn', 'CNAME', 'website.baoson.net']]))
        ->delegate(NET_TLD, 'baoson.net', ['ns1.baoson.net' => ['45.3.0.1']])
        ->answer('45.3.0.1', 'website.baoson.net', 'A', FakeDnsServers::aa([['website.baoson.net', 'A', PLATFORM]]));

    expect(adnsLookup($dns)->addresses('www.congty.vn'))->toBe([PLATFORM])
        ->and(adnsAskedServers($dns))->toContain(NET_TLD, '45.3.0.1');
});

it('never takes the alias target\'s records from the alias zone\'s server', function (): void {
    // The congty.vn server adds an address for website.baoson.net; only baoson.net's server may say.
    $dns = (new FakeDnsServers)
        ->zone('vn', VN_TLD)
        ->zone('net', NET_TLD)
        ->delegate(VN_TLD, 'congty.vn', ['ns1.congty.vn' => ['45.2.0.1']])
        ->answer('45.2.0.1', 'www.congty.vn', 'A', FakeDnsServers::aa([
            ['www.congty.vn', 'CNAME', 'website.baoson.net'],
            ['website.baoson.net', 'A', '45.66.0.66'],
        ]))
        ->delegate(NET_TLD, 'baoson.net', ['ns1.baoson.net' => ['45.3.0.1']])
        ->answer('45.3.0.1', 'website.baoson.net', 'A', FakeDnsServers::aa([['website.baoson.net', 'A', PLATFORM]]));

    expect(adnsLookup($dns)->addresses('www.congty.vn'))->toBe([PLATFORM]);
});

it('reads a flattened apex (an address at the domain itself) from servers named in another zone', function (): void {
    // Cloudflare-style: the .vn referral names servers under cloudflare.com, with no glue.
    $dns = (new FakeDnsServers)
        ->zone('vn', VN_TLD)
        ->zone('com', COM_TLD)
        ->delegate(VN_TLD, 'ckanvinh.vn', ['ada.ns.cloudflare.com' => [], 'bob.ns.cloudflare.com' => []])
        ->delegate(COM_TLD, 'cloudflare.com', ['ns3.cloudflare.com' => ['45.4.0.3']])
        ->answer('45.4.0.3', 'ada.ns.cloudflare.com', 'A', FakeDnsServers::aa([['ada.ns.cloudflare.com', 'A', '45.5.0.1']]))
        ->answer('45.5.0.1', 'ckanvinh.vn', 'A', FakeDnsServers::aa([['ckanvinh.vn', 'A', PLATFORM]]));

    expect(adnsLookup($dns)->addresses('ckanvinh.vn'))->toBe([PLATFORM]);
});

it('ignores glue for a server name outside the replying server\'s zone', function (): void {
    // A .vn server has no say over a .com name: its address for that name is not used.
    $dns = (new FakeDnsServers)
        ->zone('vn', VN_TLD)
        ->zone('com', COM_TLD)
        ->delegate(VN_TLD, 'congty.vn', ['ns.hosting.com' => ['45.66.0.66']])
        ->delegate(COM_TLD, 'hosting.com', ['ns1.hosting.com' => ['45.4.0.4']])
        ->answer('45.4.0.4', 'ns.hosting.com', 'A', FakeDnsServers::aa([['ns.hosting.com', 'A', '45.5.0.2']]))
        ->answer('45.5.0.2', 'congty.vn', 'A', FakeDnsServers::aa([['congty.vn', 'A', PLATFORM]]));

    expect(adnsLookup($dns)->addresses('congty.vn'))->toBe([PLATFORM])
        ->and(adnsAskedServers($dns))->not->toContain('45.66.0.66');
});

it('falls back to the next name server when one is dead', function (): void {
    $dns = (new FakeDnsServers)
        ->zone('vn', VN_TLD)
        ->delegate(VN_TLD, 'congty.vn', ['ns1.congty.vn' => ['45.2.0.1'], 'ns2.congty.vn' => ['45.2.0.2']])
        ->answer('45.2.0.2', 'congty.vn', 'A', FakeDnsServers::aa([['congty.vn', 'A', PLATFORM]]));
    $dns->dead = ['45.2.0.1'];

    expect(adnsLookup($dns)->addresses('congty.vn'))->toBe([PLATFORM])
        ->and(adnsAskedServers($dns))->toContain('45.2.0.1', '45.2.0.2');
});

it('answers nothing for an alias loop', function (): void {
    $dns = (new FakeDnsServers)
        ->zone('vn', VN_TLD)
        ->delegate(VN_TLD, 'congty.vn', ['ns1.congty.vn' => ['45.2.0.1']])
        ->answer('45.2.0.1', 'a.congty.vn', 'A', FakeDnsServers::aa([['a.congty.vn', 'CNAME', 'b.congty.vn']]))
        ->answer('45.2.0.1', 'b.congty.vn', 'A', FakeDnsServers::aa([['b.congty.vn', 'CNAME', 'a.congty.vn']]));

    expect(adnsLookup($dns)->addresses('a.congty.vn'))->toBe([])
        ->and(count($dns->asked))->toBeLessThan(10);
});

it('answers nothing past the step limit of aliases', function (): void {
    $dns = (new FakeDnsServers)
        ->zone('vn', VN_TLD)
        ->delegate(VN_TLD, 'congty.vn', ['ns1.congty.vn' => ['45.2.0.1']]);

    for ($i = 0; $i <= AuthoritativeDnsLookup::MAX_STEPS; $i++) {
        $dns->answer('45.2.0.1', "h{$i}.congty.vn", 'A', FakeDnsServers::aa([["h{$i}.congty.vn", 'CNAME', 'h'.($i + 1).'.congty.vn']]));
    }

    $dns->answer('45.2.0.1', 'h'.(AuthoritativeDnsLookup::MAX_STEPS + 1).'.congty.vn', 'A', FakeDnsServers::aa([['h'.(AuthoritativeDnsLookup::MAX_STEPS + 1).'.congty.vn', 'A', PLATFORM]]));

    expect(adnsLookup($dns)->addresses('h0.congty.vn'))->toBe([]);
});

it('rejects an answer without the authoritative flag: a lame server serves nothing, told apart from no records', function (): void {
    // A caching resolver (or a lame server) answering with recursion data: not the zone's word.
    $dns = (new FakeDnsServers)
        ->zone('vn', VN_TLD)
        ->delegate(VN_TLD, 'congty.vn', ['ns1.congty.vn' => ['45.2.0.1']])
        ->answer('45.2.0.1', 'congty.vn', 'A', new DnsReply(false, answers: [new DnsRecord('congty.vn', 'A', PLATFORM)]));

    expect(adnsLookup($dns)->addresses('congty.vn'))->toBeFalse();
});

it('rejects a referral that does not lead below the zone already reached: a lame server serves nothing', function (): void {
    // The domain's server points back up at the whole .vn zone: no progress, no answer.
    $dns = (new FakeDnsServers)
        ->zone('vn', VN_TLD)
        ->delegate(VN_TLD, 'congty.vn', ['ns1.congty.vn' => ['45.2.0.1']])
        ->answer('45.2.0.1', 'congty.vn', 'A', FakeDnsServers::referral('vn', ['ns.evil.vn' => ['45.66.0.66']]));

    expect(adnsLookup($dns)->addresses('congty.vn'))->toBeFalse()
        ->and(adnsAskedServers($dns))->not->toContain('45.66.0.66');
});

it('takes every server refusing, failing or answering without authority as a definite failure: lame addresses, no TXT', function (int $rcode): void {
    $dns = (new FakeDnsServers)
        ->zone('vn', VN_TLD)
        ->delegate(VN_TLD, 'congty.vn', ['ns1.congty.vn' => ['45.2.0.1'], 'ns2.congty.vn' => ['45.2.0.2']])
        ->answer('45.2.0.1', 'congty.vn', 'A', new DnsReply(true, rcode: $rcode))
        ->answer('45.2.0.2', 'congty.vn', 'A', new DnsReply(false))
        ->answer('45.2.0.1', '_site-verification.congty.vn', 'TXT', new DnsReply(true, rcode: $rcode))
        ->answer('45.2.0.2', '_site-verification.congty.vn', 'TXT', new DnsReply(false));

    expect(adnsLookup($dns)->addresses('congty.vn'))->toBeFalse()
        ->and(adnsLookup($dns)->txt('_site-verification.congty.vn'))->toBe([]);
})->with(['SERVFAIL' => 2, 'NOTIMP' => 4, 'REFUSED' => 5, 'NOTAUTH' => 9]);

it('stays unknown when one server is lame and another stays silent: the silent one might answer', function (): void {
    $dns = (new FakeDnsServers)
        ->zone('vn', VN_TLD)
        ->delegate(VN_TLD, 'congty.vn', ['ns1.congty.vn' => ['45.2.0.1'], 'ns2.congty.vn' => ['45.2.0.2']])
        ->answer('45.2.0.1', 'congty.vn', 'A', new DnsReply(true, rcode: 5));
    $dns->dead = ['45.2.0.2'];

    expect(adnsLookup($dns)->addresses('congty.vn'))->toBeNull();
});

it('never sends a question to an address that is not globally routable', function (string $address): void {
    // one address per case: only the first few of a server are ever looked at
    $dns = (new FakeDnsServers)
        ->zone('vn', VN_TLD)
        ->delegate(VN_TLD, 'congty.vn', ['ns1.congty.vn' => [$address]]);

    expect(adnsLookup($dns)->addresses('congty.vn'))->toBeNull()
        ->and(adnsAskedServers($dns))->toBe([VN_TLD]);
})->with([
    'loopback' => ['127.0.0.11'],
    'private, 10/8' => ['10.0.0.5'],
    'private, 192.168/16' => ['192.168.1.1'],
    'shared, first' => ['100.64.0.1'],
    'shared, last' => ['100.127.255.254'],
    'protocol block' => ['192.0.0.8'],
    'multicast, all hosts' => ['224.0.0.1'],
    'multicast, private groups' => ['239.1.1.1'],
    'the old 6to4 relay' => ['192.88.99.1'],
]);

it('asks again over TCP when the UDP reply is cut short', function (): void {
    $dns = (new FakeDnsServers)
        ->zone('vn', VN_TLD)
        ->delegate(VN_TLD, 'congty.vn', ['ns1.congty.vn' => ['45.2.0.1']])
        ->answer('45.2.0.1', '_site-verification.congty.vn', 'TXT', new DnsReply(true, truncated: true))
        ->answer('45.2.0.1', '_site-verification.congty.vn', 'TXT', FakeDnsServers::aa([
            ['_site-verification.congty.vn', 'TXT', 'proof-value'],
        ]), tcp: true);

    expect(adnsLookup($dns)->txt('_site-verification.congty.vn'))->toBe(['proof-value'])
        ->and(collect($dns->asked)->where('server', '45.2.0.1')->pluck('tcp')->all())->toBe([false, true]);
});

it('answers unknown when every server is dead, within the time budget', function (): void {
    $dns = (new FakeDnsServers)
        ->zone('vn', VN_TLD)
        ->delegate(VN_TLD, 'congty.vn', [
            'ns1.congty.vn' => ['45.2.0.1'], 'ns2.congty.vn' => ['45.2.0.2'],
            'ns3.congty.vn' => ['45.2.0.3'], 'ns4.congty.vn' => ['45.2.0.4'], 'ns5.congty.vn' => ['45.2.0.5'],
        ]);
    $dns->dead = ['45.2.0.1', '45.2.0.2', '45.2.0.3', '45.2.0.4', '45.2.0.5'];
    $start = $dns->now;

    expect(adnsLookup($dns)->addresses('congty.vn'))->toBeNull()
        ->and($dns->now - $start)->toBeLessThanOrEqual(AuthoritativeDnsLookup::CALL_BUDGET + 0.001)
        ->and(adnsAskedServers($dns))->not->toContain('45.2.0.5');
});

it('answers unknown when the other address family gets no reply', function (): void {
    // A lost IPv6 answer could hide an address pointing at another server.
    $dns = (new FakeDnsServers)
        ->zone('vn', VN_TLD)
        ->delegate(VN_TLD, 'congty.vn', ['ns1.congty.vn' => ['45.2.0.1']])
        ->answer('45.2.0.1', 'congty.vn', 'A', FakeDnsServers::aa([['congty.vn', 'A', PLATFORM]]));
    $dns->deadQuestions = ['congty.vn AAAA'];

    expect(adnsLookup($dns)->addresses('congty.vn'))->toBeNull();
});

it('fails the whole name, never "pointing", when the other address family gets only lame replies', function (): void {
    $dns = (new FakeDnsServers)
        ->zone('vn', VN_TLD)
        ->delegate(VN_TLD, 'congty.vn', ['ns1.congty.vn' => ['45.2.0.1']])
        ->answer('45.2.0.1', 'congty.vn', 'A', FakeDnsServers::aa([['congty.vn', 'A', PLATFORM]]))
        ->answer('45.2.0.1', 'congty.vn', 'AAAA', new DnsReply(false));

    expect(adnsLookup($dns)->addresses('congty.vn'))->toBeFalse();
});

it('returns both families, each address once and in one spelling', function (): void {
    $dns = (new FakeDnsServers)
        ->zone('vn', VN_TLD)
        ->delegate(VN_TLD, 'congty.vn', ['ns1.congty.vn' => ['45.2.0.1']])
        ->answer('45.2.0.1', 'congty.vn', 'A', FakeDnsServers::aa([['congty.vn', 'A', PLATFORM], ['congty.vn', 'A', PLATFORM]]))
        ->answer('45.2.0.1', 'congty.vn', 'AAAA', FakeDnsServers::aa([['congty.vn', 'AAAA', '2606:4700:0:0:0:0:0:1']]));

    expect(adnsLookup($dns)->addresses('congty.vn'))->toBe([PLATFORM, '2606:4700::1']);
});

it('takes an authoritative "no such name" as no records', function (): void {
    $dns = (new FakeDnsServers)
        ->zone('vn', VN_TLD)
        ->answer(VN_TLD, 'chua-dang-ky.vn', 'TXT', FakeDnsServers::aa(rcode: DnsReply::NXDOMAIN));

    expect(adnsLookup($dns)->txt('chua-dang-ky.vn'))->toBe([]);
});

it('answers nothing when no zone above has servers (the name cannot exist)', function (): void {
    $dns = new FakeDnsServers;

    expect(adnsLookup($dns)->addresses('congty.vn'))->toBe([])
        ->and($dns->asked)->toBe([]);
});

it('answers unknown when the system resolver gives no answer for the zone above', function (): void {
    $dns = (new FakeDnsServers)->zone('vn', VN_TLD);
    $dns->failingZones = ['vn'];

    expect(adnsLookup($dns)->addresses('congty.vn'))->toBeNull()
        ->and(adnsLookup($dns)->txt('congty.vn'))->toBeNull();
});

// ── What one lookup object keeps across names ───────────────────────────────────────────────

it('never keeps a failed answer for the zone above: the next name asks again and gets through', function (): void {
    $dns = (new FakeDnsServers)
        ->zone('vn', VN_TLD)
        ->delegate(VN_TLD, 'congty.vn', ['ns1.congty.vn' => ['45.2.0.1']])
        ->delegate(VN_TLD, 'khac.vn', ['ns1.khac.vn' => ['45.2.0.2']])
        ->answer('45.2.0.1', 'congty.vn', 'A', FakeDnsServers::aa([['congty.vn', 'A', PLATFORM]]))
        ->answer('45.2.0.2', 'khac.vn', 'A', FakeDnsServers::aa([['khac.vn', 'A', PLATFORM]]));
    $dns->failingZones = ['vn'];
    $lookup = adnsLookup($dns);   // one object for a whole run, as the sweeps use it

    $first = $lookup->addresses('congty.vn');
    $dns->failingZones = [];   // the resolver answers again

    expect($first)->toBeNull()
        ->and($lookup->addresses('khac.vn'))->toBe([PLATFORM])
        ->and($lookup->addresses('congty.vn'))->toBe([PLATFORM])
        ->and(collect($dns->zonesAsked)->pluck('zone')->all())->toBe(['vn', 'vn']);   // kept once found
});

it('never keeps a failed address for a name server without glue: the next name tries it again', function (): void {
    $dns = (new FakeDnsServers)
        ->zone('vn', VN_TLD)
        ->zone('com', COM_TLD)
        ->delegate(VN_TLD, 'congty.vn', ['ada.ns.cloudflare.com' => []])
        ->delegate(VN_TLD, 'khac.vn', ['ada.ns.cloudflare.com' => []])
        ->delegate(COM_TLD, 'cloudflare.com', ['ns3.cloudflare.com' => ['45.4.0.3']])
        ->answer('45.4.0.3', 'ada.ns.cloudflare.com', 'A', FakeDnsServers::aa([['ada.ns.cloudflare.com', 'A', '45.5.0.1']]))
        ->answer('45.5.0.1', 'congty.vn', 'A', FakeDnsServers::aa([['congty.vn', 'A', PLATFORM]]))
        ->answer('45.5.0.1', 'khac.vn', 'A', FakeDnsServers::aa([['khac.vn', 'A', PLATFORM]]));
    $dns->dead = ['45.4.0.3'];   // cloudflare.com's server times out for the first name
    $lookup = adnsLookup($dns);

    $first = $lookup->addresses('congty.vn');
    $dns->dead = [];

    expect($first)->toBeNull()
        ->and($lookup->addresses('khac.vn'))->toBe([PLATFORM]);
});

// ── Time ────────────────────────────────────────────────────────────────────────────────────

it('counts the system resolver step inside the call budget', function (): void {
    $dns = (new FakeDnsServers)->zone('vn', VN_TLD);
    $dns->zoneDelay = 60.0;   // the resolver never answers in time
    $start = $dns->now;

    expect(adnsLookup($dns)->addresses('congty.vn'))->toBeNull()
        ->and($dns->zonesAsked[0]['timeout'])->toBeLessThanOrEqual(AuthoritativeDnsLookup::CALL_BUDGET)
        ->and($dns->now - $start)->toBeLessThanOrEqual(AuthoritativeDnsLookup::CALL_BUDGET + 0.001);
});

it('keeps every call within the time a shared deadline leaves, and answers unknown once it is spent', function (): void {
    $dns = (new FakeDnsServers)
        ->zone('vn', VN_TLD)
        ->delegate(VN_TLD, 'congty.vn', ['ns1.congty.vn' => ['45.2.0.1'], 'ns2.congty.vn' => ['45.2.0.2'], 'ns3.congty.vn' => ['45.2.0.3']]);
    $dns->dead = ['45.2.0.1', '45.2.0.2', '45.2.0.3'];   // every question waits its whole timeout
    $limit = new DnsDeadline($dns->clock(...));
    $lookup = adnsLookup($dns, $limit);
    $start = $dns->now;

    [$first, $second, $after] = $limit->within(3.0, fn (): array => [
        $lookup->addresses('congty.vn'),
        $lookup->txt('congty.vn'),
        $dns->now,
    ]);
    $asked = count($dns->asked);

    expect($first)->toBeNull()
        ->and($second)->toBeNull()
        ->and($after - $start)->toBeLessThanOrEqual(3.0 + 0.001)
        // nothing at all is asked once the shared time is spent
        ->and($limit->within(0.0, fn (): ?array => $lookup->addresses('congty.vn')))->toBeNull()
        ->and(count($dns->asked))->toBe($asked)
        // outside within() each call has its own budget again
        ->and($limit->remaining())->toBeNull();
});

it('encodes a question with recursion off', function (): void {
    $question = NetDnsTransport::question('congty.vn', 'A');

    expect($question)->not->toBeNull();
    [$id, $packet] = $question;

    // Header: id, then the flags byte holding QR/opcode/AA/TC/RD; RD is its lowest bit.
    expect(unpack('n', substr($packet, 0, 2))[1])->toBe($id)
        ->and(ord($packet[2]) & 0x01)->toBe(0);
});

/**
 * A reply as a name server sends it, built byte by byte: compressed names, including an owner name
 * that points into the NS record's data (what servers do for glue).
 */
function adnsWireReply(int $id): string
{
    $rr = static fn (string $owner, int $type, string $data): string => $owner.pack('nnNn', $type, 1, 300, strlen($data)).$data;

    // QR + AA, recursion off; 1 question, 2 answers, 1 authority, 1 additional. The question's name
    // sits at offset 12 (pointer 0xc00c).
    $packet = pack('nnnnnn', $id, 0x8400, 1, 2, 1, 1)."\x06congty\x02vn\x00".pack('nn', 16, 1);
    $packet .= $rr("\xc0\x0c", 16, "\x06proof-\x05value");
    $packet .= $rr("\xc0\x0c", 5, "\x05OTHER\x02vn\x00");
    $nsData = strlen($packet) + 12; // past the owner pointer and the ten fixed bytes
    $packet .= $rr("\xc0\x0c", 2, "\x03ns1\xc0\x0c");

    return $packet.$rr(pack('n', 0xC000 | $nsData), 1, (string) inet_pton('45.2.0.1'));
}

it('decodes an authoritative reply to the question asked, and nothing else', function (): void {
    $id = 4242;
    $raw = adnsWireReply($id);

    $decoded = NetDnsTransport::reply($raw, $id, 'CongTy.vn', 'TXT');

    expect($decoded)->not->toBeNull()
        ->and($decoded->authoritative)->toBeTrue()
        ->and($decoded->truncated)->toBeFalse()
        ->and($decoded->answers)->toEqual([
            new DnsRecord('congty.vn', 'TXT', 'proof-value'),
            new DnsRecord('congty.vn', 'CNAME', 'other.vn'),
        ])
        ->and($decoded->authority)->toEqual([new DnsRecord('congty.vn', 'NS', 'ns1.congty.vn')])
        ->and($decoded->additional)->toEqual([new DnsRecord('ns1.congty.vn', 'A', '45.2.0.1')])
        ->and(NetDnsTransport::reply($raw, ($id + 1) % 65536, 'congty.vn', 'TXT'))->toBeNull()
        ->and(NetDnsTransport::reply($raw, $id, 'other.vn', 'TXT'))->toBeNull()
        ->and(NetDnsTransport::reply($raw, $id, 'congty.vn', 'A'))->toBeNull()
        ->and(NetDnsTransport::reply(substr($raw, 0, 40), $id, 'congty.vn', 'TXT'))->toBeNull()
        ->and(NetDnsTransport::reply('garbage', $id, 'congty.vn', 'TXT'))->toBeNull();
});

it('reads a cut-short reply as truncated', function (): void {
    $reply = new Request('congty.vn', 'TXT');
    $reply->header->qr = 1;
    $reply->header->aa = 1;
    $reply->header->tc = 1;

    $decoded = NetDnsTransport::reply($reply->get(), $reply->header->id, 'congty.vn', 'TXT');

    expect($decoded?->truncated)->toBeTrue();
});

it('asks at most four of the servers a referral names, and at most two glue addresses of each', function (): void {
    // A hostile zone names six servers with three addresses each; none of them answers.
    $ns = [];
    foreach (range(1, 6) as $n) {
        $ns["ns{$n}.congty.vn"] = ["45.2.{$n}.1", "45.2.{$n}.2", "45.2.{$n}.3"];
    }
    $dns = (new FakeDnsServers)->zone('vn', VN_TLD)->delegate(VN_TLD, 'congty.vn', $ns);

    expect(adnsLookup($dns)->addresses('congty.vn'))->toBeNull()
        ->and(array_values(array_diff(adnsAskedServers($dns), [VN_TLD])))->toBe([
            '45.2.1.1', '45.2.1.2', '45.2.2.1', '45.2.2.2', '45.2.3.1', '45.2.3.2', '45.2.4.1', '45.2.4.2',
        ]);
});

it('asks at most two of the addresses found for a server that came without glue', function (): void {
    // The referral names servers in another zone, each with five addresses; none of them answers.
    $ns = [];
    $dns = (new FakeDnsServers)->zone('vn', VN_TLD)->zone('com', COM_TLD)
        ->delegate(COM_TLD, 'hostile.com', ['ns.hostile.com' => ['45.4.0.1']]);
    foreach (range(1, 6) as $n) {
        $ns["ns{$n}.hostile.com"] = [];
        $dns->answer('45.4.0.1', "ns{$n}.hostile.com", 'A', FakeDnsServers::aa(array_map(
            fn (int $a): array => ["ns{$n}.hostile.com", 'A', "45.5.{$n}.{$a}"],
            range(1, 5),
        )));
    }
    $dns->delegate(VN_TLD, 'congty.vn', $ns);

    expect(adnsLookup($dns)->addresses('congty.vn'))->toBeNull();

    $asked = array_values(array_map(
        fn (array $q): string => $q['server'],
        array_filter($dns->asked, fn (array $q): bool => $q['name'] === 'congty.vn' && $q['server'] !== VN_TLD),
    ));

    expect($asked)->toBe(['45.5.1.1', '45.5.1.2', '45.5.2.1', '45.5.2.2', '45.5.3.1', '45.5.3.2', '45.5.4.1', '45.5.4.2']);
});
