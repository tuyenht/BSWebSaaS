<?php

use App\Modules\Signup\Support\EmailAddress;

/*
 * The two forms of a sign-up email: the address mail goes to (trimmed, lower case, ASCII domain) and
 * the person behind it (no +tag; Gmail's dots and its second domain folded), which the one-trial
 * rule and the sign-up limits count by.
 */

it('normalises the address mail goes to', function (string $typed, ?string $address): void {
    expect(EmailAddress::normalize($typed))->toBe($address);
})->with([
    'trim and lower case' => ["  An.Nguyen@CoKhiTanPhat.VN \u{00A0}", 'an.nguyen@cokhitanphat.vn'],
    'keeps a +tag' => ['an+shop@example.vn', 'an+shop@example.vn'],
    'keeps Gmail dots' => ['An.Nguyen@Gmail.com', 'an.nguyen@gmail.com'],
    'internationalised domain to ASCII' => ['an@bảosơn.vn', 'an@xn--bosn-ngb7665b.vn'],
    'trailing dot on the domain' => ['an@example.vn.', 'an@example.vn'],
    'no @' => ['an.example.vn', null],
    'empty name' => ['@example.vn', null],
    'no dot in the domain' => ['an@localhost', null],
    'blank' => ['   ', null],
    'non-ASCII name part' => ['ân@example.vn', null],
    'a quoted name part' => ['"victim"@gmail.com', null],
    'a quoted name part with a backslash' => ['"vic\\tim"@gmail.com', null],
    'a quoted name part with a tag' => ['"victim+a"@gmail.com', null],
    'a quoted name part with a tab' => ["\"vic\tim\"@gmail.com", null],
    'a backslash outside quotes' => ['vic\\tim@gmail.com', null],
    'two dots in a row' => ['an..nguyen@example.vn', null],
    'a leading dot' => ['.an@example.vn', null],
]);

it('folds an address to the person behind it', function (string $typed, ?string $identity): void {
    expect(EmailAddress::identity($typed))->toBe($identity);
})->with([
    'drops a +tag anywhere' => ['An+shop@Example.vn', 'an@example.vn'],
    'drops only from the first +' => ['an+a+b@example.vn', 'an@example.vn'],
    'keeps dots outside Gmail' => ['an.nguyen@example.vn', 'an.nguyen@example.vn'],
    'drops Gmail dots' => ['A.n.Nguyen@gmail.com', 'annguyen@gmail.com'],
    'googlemail is Gmail' => ['an.nguyen+x@googlemail.com', 'annguyen@gmail.com'],
    'a name that is only a tag keeps it' => ['+shop@example.vn', '+shop@example.vn'],
    'internationalised domain' => ['An+1@BảoSơn.vn', 'an@xn--bosn-ngb7665b.vn'],
    'invalid' => ['not an email', null],
    // one inbox must not pass as many people: a quoted name part is refused, not folded
    'a quoted name part' => ['"victim"@gmail.com', null],
    'a quoted name part with a backslash' => ['"vic\\tim"@gmail.com', null],
    'a quoted name part with a tag' => ['"victim+a"@gmail.com', null],
]);

it('gives the ASCII domain of an address', function (): void {
    expect(EmailAddress::domain('An@Mail.Example.VN'))->toBe('mail.example.vn')
        ->and(EmailAddress::domain('bad'))->toBeNull()
        ->and(EmailAddress::asciiDomain('Bảosơn.VN.'))->toBe('xn--bosn-ngb7665b.vn')
        ->and(EmailAddress::asciiDomain('com'))->toBeNull();
});
