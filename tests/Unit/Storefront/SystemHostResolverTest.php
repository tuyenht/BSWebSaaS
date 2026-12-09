<?php

use App\Modules\Storefront\Tracking\Webhook\SystemHostResolver;

/*
 * The webhook's host lookup asks for IPv6 only when IPv4 gave no address, so a host with an IPv4
 * address costs one lookup (SystemHostResolver::firstAnswer(), which resolve() calls with the system lookups).
 */

it('does not ask for IPv6 when IPv4 answers', function (): void {
    $asked = [];

    $addresses = SystemHostResolver::firstAnswer(
        function () use (&$asked): array {
            $asked[] = 'A';

            return ['93.184.216.34', '93.184.216.35', '93.184.216.34'];
        },
        function () use (&$asked): array {
            $asked[] = 'AAAA';

            return ['2606:2800:220:1::1'];
        },
    );

    expect($asked)->toBe(['A'])
        ->and($addresses)->toBe(['93.184.216.34', '93.184.216.35']);
});

it('asks for IPv6 when IPv4 gives no address, and gives nothing when neither does', function (): void {
    $asked = [];
    // a plain closure: an arrow function would capture $asked by value, hiding the lookups from this test
    $lookups = function (array $v4, array $v6) use (&$asked): array {
        return [
            function () use (&$asked, $v4): array {
                $asked[] = 'A';

                return $v4;
            },
            function () use (&$asked, $v6): array {
                $asked[] = 'AAAA';

                return $v6;
            },
        ];
    };

    expect(SystemHostResolver::firstAnswer(...$lookups([], ['2606:2800:220:1::1'])))->toBe(['2606:2800:220:1::1'])
        ->and(SystemHostResolver::firstAnswer(...$lookups([], [])))->toBe([])
        ->and($asked)->toBe(['A', 'AAAA', 'A', 'AAAA']);
});
