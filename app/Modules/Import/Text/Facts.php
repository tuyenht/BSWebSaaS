<?php

declare(strict_types=1);

namespace App\Modules\Import\Text;

use App\Modules\Import\Support\SourceAddress;
use App\Modules\Shared\Support\Cast;
use Normalizer;

/**
 * The things in a text that must not be lost or made up: numbers with their unit, phone numbers, e-mail
 * addresses, codes such as «ISO 9001», and where its links lead. Each is one line (`phone: 0901234567`),
 * in one spelling, so that «0901.234.567» and «0901 234 567» are the same fact.
 */
final readonly class Facts
{
    private const string EMAIL = '/(?<![A-Za-z0-9._%+\-])[A-Za-z0-9._%+\-]{1,64}+@[A-Za-z0-9\-]{1,63}+(?:\.[A-Za-z0-9\-]{1,63}+)++/';

    /** A run of digits with at most one separator or bracket between two of them; phone() decides. */
    private const string PHONE = '/(?<![\p{L}\p{N}_.,\/\-])(?:\(\+|\+|\()?+\d(?:(?:[ .\-]|\) ?| ?\()?+\d)*+/u';

    private const string CODE = '/(?<![A-Za-z0-9À-ỹ])(?:[A-Z]{2,10}+(?:[ \-\/][A-Z]{1,4}+)?+[ \-]?+[A-Z]?+|[A-Z])\d{1,8}+(?:[:.\-][A-Z0-9]{1,8}+)*+(?![A-Za-z0-9])/u';

    private const string NUMBER = '/(\d{1,3}+(?:[. ]\d{3}(?!\d))++(?:,\d++)?+|\d++(?:[.,]\d++)*+)'
        .'(?: ?(%|‰|円|元|年|(?:₫|đồng|đ|VNĐ|vnđ|VND|USD|triệu|tỷ|tỉ|nghìn|ngàn|kWh|kW|kVA|W|HP|V|A|mAh|Hz|kHz|MHz|GHz'
        .'|mm|cm|km|m²|m2|m³|m3|m|µm|μm|inch|kg|mg|g|tấn|lít|ml|l|L|°C|°F|℃|bar|MPa|kPa|Pa|psi|rpm|dB'
        .'|năm|tháng|tuần|ngày|giờ|phút|giây)(?![\p{L}\p{N}])))?+/u';

    private const array DONG = ['đồng', 'đ', 'VNĐ', 'vnđ', 'VND'];

    /**
     * @param  list<string>  $ownHosts  hosts of the old website: a link to one of them is its path alone
     * @return list<string> each fact once
     */
    public static function of(PlainBlocks $text, array $ownHosts = []): array
    {
        $facts = [];
        $rest = implode("\n", array_column($text->blocks, 'text'));

        $rest = self::take(self::EMAIL, $rest, static function (array $m) use (&$facts): bool {
            $facts['email: '.strtolower($m[0])] = true;

            return true;
        });
        $rest = self::take(self::PHONE, $rest, static function (array $m) use (&$facts): bool {
            $phone = self::phone($m[0]);
            if ($phone !== null) {
                $facts['phone: '.$phone] = true;
            }

            return $phone !== null;
        });
        $rest = self::take(self::CODE, $rest, static function (array $m) use (&$facts): bool {
            // a currency before an amount is not a code
            if (preg_match('/\A(?:VND|USD|EUR|JPY|CNY)[ \-]?\d/', $m[0]) === 1) {
                return false;
            }
            $facts['code: '.str_replace(' ', '', (string) preg_replace('/(?<=[A-Z])-(?=\d)/', '', $m[0]))] = true;

            return true;
        });
        self::take(self::NUMBER, $rest, static function (array $m) use (&$facts): bool {
            $unit = $m[2] ?? '';
            $facts['number: '.str_replace(' ', '.', $m[1]).(in_array($unit, self::DONG, true) ? '₫' : $unit)] = true;

            return true;
        });

        foreach ($text->links as $href) {
            $link = self::link(trim($href), $ownHosts);
            if ($link !== null) {
                $facts[$link] = true;
            }
        }

        return array_keys($facts);
    }

    /**
     * Records each match and blanks those taken, so that the next pattern does not read them again.
     *
     * @param  callable(array<int|string, string>): bool  $taken
     */
    private static function take(string $pattern, string $text, callable $taken): string
    {
        return preg_replace_callback($pattern, static fn (array $m): string => $taken($m) ? ' | ' : $m[0], $text) ?? $text;
    }

    /** The digits of a phone number (+84 written as 0); null when the run of digits is something else. */
    private static function phone(string $raw): ?string
    {
        // a date, or a small decimal
        if (preg_match('/\A(?:\d{1,2}[.\-]\d{1,2}[.\-]\d{4}|0\.\d+)\z/', $raw) === 1) {
            return null;
        }
        $international = str_starts_with(ltrim($raw, '('), '+');
        $digits = (string) preg_replace('/\D++/', '', $international ? str_replace('(0)', '', $raw) : $raw);
        $length = strlen($digits);
        $service = ($length === 8 || $length === 10) && preg_match('/\A1[89]00/', $digits) === 1;
        if ($length < 8 || $length > 15 || ! ($international || $service || $digits[0] === '0')) {
            return null;
        }
        if (! $international) {
            return $digits;
        }

        return str_starts_with($digits, '84') ? '0'.substr($digits, 2) : '+'.$digits;
    }

    /** @param list<string> $ownHosts */
    private static function link(string $href, array $ownHosts): ?string
    {
        if ($href === '' || str_starts_with($href, '#') || stripos($href, 'javascript:') === 0) {
            return null;
        }
        if (stripos($href, 'tel:') === 0) {
            $number = rawurldecode(substr($href, 4));

            return 'phone: '.(self::phone($number) ?? $number);
        }
        if (stripos($href, 'mailto:') === 0) {
            return 'email: '.strtolower(rawurldecode(explode('?', substr($href, 7))[0]));
        }
        $target = SourceAddress::pathOn($href, $ownHosts)
            ?? (string) preg_replace('~\A(?:https?:)?//(?:www\.)?~i', '', $href);
        $target = Cast::string(Normalizer::normalize(mb_scrub(rawurldecode($target), 'UTF-8'), Normalizer::FORM_C));
        $target = rtrim($target, '/');

        return 'link: '.($target === '' ? '/' : $target);
    }
}
