<?php

declare(strict_types=1);

namespace App\Modules\Theme\Chrome\Rows;

/**
 * The ready-made headers and footers, as rows. They name no website: a menu or a form is the nth of the
 * website's own (`nth`), a button opens its contact page, and TemplateFitter leaves out what the
 * website does not have. An item is written as its kind alone when it has nothing of its own to say.
 * `pair` is the footer that goes with a header. A row with `for` is there for that one item, and goes
 * with it. The words are starting words the website then owns, in the languages written here.
 *
 * @phpstan-type TemplateItem string|array<string, mixed>
 * @phpstan-type TemplateRow array{bg: string, cells: list<list<TemplateItem>>, dev?: string, h?: string, sticky?: bool, over?: bool, w?: string, for?: string}
 * @phpstan-type HeaderTemplate array{pair: string, rows: list<TemplateRow>, phone: list<list<TemplateItem>>, drawer: list<TemplateItem>}
 * @phpstan-type FooterTemplate array{rows: list<TemplateRow>}
 */
final class RowTemplates
{
    private const array QUOTE = ['t' => 'btn', 'text' => ['vi' => 'Nhận báo giá', 'en' => 'Get a quote']];

    private const array BOOK = ['t' => 'btn', 'sty' => 'pill', 'text' => ['vi' => 'Đặt lịch', 'en' => 'Book now']];

    private const array RESERVE = ['t' => 'btn', 'sty' => 'line', 'text' => ['vi' => 'Đặt bàn', 'en' => 'Reserve']];

    private const array APPOINTMENT = ['t' => 'btn', 'text' => ['vi' => 'Đặt khám', 'en' => 'Appointment']];

    private const array CONTACT_US = ['t' => 'btn', 'text' => ['vi' => 'Liên hệ với chúng tôi', 'en' => 'Contact us']];

    private const array INVITE = ['t' => 'text', 'text' => ['vi' => 'Cần báo giá hoặc muốn ghé thăm?', 'en' => 'Need a quote or want to visit us?']];

    private const array NEWS = ['t' => 'text', 'text' => ['vi' => 'Nhận tin mới qua email', 'en' => 'Get our news by email']];

    private const array CONTACT_TITLE = ['t' => 'title', 'text' => ['vi' => 'Liên hệ', 'en' => 'Contact']];

    private const array FOLLOW_TITLE = ['t' => 'title', 'text' => ['vi' => 'Kết nối', 'en' => 'Follow us']];

    private const array ALL_PHONES = ['t' => 'phone', 'pick' => 'all'];

    private const array BIG_LOGO = ['t' => 'logo', 'sz' => 'l'];

    private const array MENU_1 = ['t' => 'menu', 'nth' => 0];

    private const array MENU_2 = ['t' => 'menu', 'nth' => 1];

    /** @return array<string, HeaderTemplate> by a stable key, in the order they are offered */
    public static function headers(): array
    {
        return [
            'company' => [
                'pair' => 'branches_first',
                'rows' => [
                    ['bg' => 'soft', 'dev' => 'desk', 'cells' => [['address', 'email'], [], ['phone', 'lang']]],
                    ['bg' => 'light', 'sticky' => true, 'cells' => [['logo'], [], ['nav', 'search', self::QUOTE]]],
                ],
                'phone' => [['burger'], ['logo'], ['phone']],
                'drawer' => [self::QUOTE, 'address', 'email', 'lang'],
            ],
            'international' => [
                'pair' => 'branch_lines',
                'rows' => [
                    ['bg' => 'dark', 'dev' => 'desk', 'h' => 's', 'cells' => [['hours'], [], ['phone', 'lang']]],
                    ['bg' => 'light', 'sticky' => true, 'h' => 'l', 'cells' => [['logo'], [], [self::nav('caps'), 'search', self::QUOTE]]],
                ],
                'phone' => [['burger'], ['logo'], ['lang']],
                'drawer' => [self::QUOTE, self::ALL_PHONES, 'email', 'social', 'lang'],
            ],
            'shop' => [
                'pair' => 'shop',
                'rows' => [
                    ['bg' => 'soft', 'dev' => 'desk', 'cells' => [['address'], [], ['social', 'lang']]],
                    ['bg' => 'light', 'cells' => [['logo'], ['sbox'], ['phone', 'cart']]],
                    ['bg' => 'brand', 'sticky' => true, 'h' => 's', 'cells' => [['nav'], [], []]],
                ],
                'phone' => [['burger'], ['logo'], ['search', 'cart']],
                'drawer' => ['phone', 'social', 'lang'],
            ],
            'shop_categories' => [
                'pair' => 'shop_trust',
                'rows' => [
                    ['bg' => 'brand', 'cells' => [['logo'], [['t' => 'sbox', 'cat' => true]], [['t' => 'phone', 'sty' => 'two'], ['t' => 'cart', 'sty' => 'total']]]],
                    ['bg' => 'light', 'sticky' => true, 'h' => 's', 'cells' => [['nav'], [], ['lang']]],
                ],
                'phone' => [['burger'], ['logo'], ['search', 'cart']],
                'drawer' => [self::ALL_PHONES, 'social', 'lang'],
            ],
            'phone_numbers' => [
                'pair' => 'branch_lines',
                'rows' => [
                    ['bg' => 'light', 'cells' => [['logo'], [], [self::ALL_PHONES, 'lang']]],
                    ['bg' => 'brand', 'sticky' => true, 'h' => 's', 'cells' => [[['t' => 'nav', 'sty' => 'sep', 'home' => true]], [], ['search']]],
                ],
                'phone' => [['burger'], ['logo'], ['phone']],
                'drawer' => [self::ALL_PHONES, 'email', 'lang'],
            ],
            'booking' => [
                'pair' => 'map',
                'rows' => [
                    ['bg' => 'light', 'sticky' => true, 'cells' => [['logo'], [self::nav('pill')], ['phone', 'lang', self::BOOK]]],
                ],
                'phone' => [['burger'], ['logo'], [self::BOOK]],
                'drawer' => ['phone', 'hours', 'social', 'lang'],
            ],
            'restaurant_hotel' => [
                'pair' => 'centred',
                'rows' => [
                    ['bg' => 'light', 'cells' => [['phone'], [self::BIG_LOGO], ['lang', self::RESERVE]]],
                    ['bg' => 'light', 'sticky' => true, 'h' => 's', 'cells' => [[], [self::nav('under')], []]],
                ],
                'phone' => [['burger'], ['logo'], ['phone']],
                'drawer' => [self::RESERVE, 'hours', 'address', 'social', 'lang'],
            ],
            'clinic' => [
                'pair' => 'branches_first',
                'rows' => [
                    ['bg' => 'soft', 'dev' => 'desk', 'cells' => [['hours'], [], ['address']]],
                    ['bg' => 'light', 'cells' => [['logo'], [], ['phone', self::APPOINTMENT]]],
                    ['bg' => 'brand', 'sticky' => true, 'cells' => [['nav'], [], ['search', 'lang']]],
                ],
                'phone' => [['burger'], ['logo'], [self::APPOINTMENT]],
                'drawer' => ['phone', 'hours', 'address', 'lang'],
            ],
            'school' => [
                'pair' => 'map',
                'rows' => [
                    ['bg' => 'light', 'cells' => [[self::BIG_LOGO], [], ['sbox', 'lang']]],
                    ['bg' => 'dark', 'sticky' => true, 'cells' => [[self::nav('pill')], [], []]],
                ],
                'phone' => [['burger'], ['logo'], ['search']],
                'drawer' => ['phone', 'email', 'lang'],
            ],
            'news' => [
                'pair' => 'company',
                'rows' => [
                    ['bg' => 'dark', 'dev' => 'desk', 'h' => 's', 'cells' => [['social'], [], ['search', 'lang']]],
                    ['bg' => 'light', 'cells' => [[self::BIG_LOGO], [], [['t' => 'img', 'sz' => 'l']]]],
                    ['bg' => 'brand', 'sticky' => true, 'h' => 's', 'cells' => [[self::nav('caps')], [], []]],
                ],
                'phone' => [['burger'], ['logo'], ['search']],
                'drawer' => ['email', 'social', 'lang'],
            ],
            'over_picture' => [
                'pair' => 'shop',
                'rows' => [
                    ['bg' => 'light', 'sticky' => true, 'over' => true, 'h' => 'l', 'cells' => [[self::nav('caps')], [self::BIG_LOGO], ['search', 'lang', 'cart']]],
                ],
                'phone' => [['burger'], ['logo'], ['search', 'cart']],
                'drawer' => ['phone', 'social', 'lang'],
            ],
            'minimal' => [
                'pair' => 'minimal',
                'rows' => [
                    ['bg' => 'light', 'sticky' => true, 'cells' => [['logo'], [], [self::nav('under'), 'lang']]],
                ],
                'phone' => [['burger'], ['logo'], []],
                'drawer' => ['phone', 'social', 'lang'],
            ],
        ];
    }

    /** @return array<string, FooterTemplate> by a stable key, in the order they are offered */
    public static function footers(): array
    {
        return [
            'branches_first' => ['rows' => [
                ['bg' => 'soft', 'cells' => [[['t' => 'branch', 'pick' => 'all']]]],
                ['bg' => 'dark', 'w' => 'first', 'cells' => [['logo', 'about', self::CONTACT_TITLE, 'contact'], [self::MENU_1], [self::MENU_2], ['hours', 'social']]],
            ]],
            'invitation' => ['rows' => [
                ['bg' => 'brand', 'cells' => [[self::INVITE], [self::CONTACT_US]]],
                ['bg' => 'dark', 'w' => 'first', 'cells' => [['logo', 'about', 'social'], [self::MENU_1], [self::MENU_2], [self::CONTACT_TITLE, 'phone', 'email', 'hours']]],
            ]],
            'branch_lines' => ['rows' => [
                ['bg' => 'light', 'w' => 'first', 'cells' => [['logo', 'about'], [self::MENU_1], [self::MENU_2], [self::FOLLOW_TITLE, 'social', 'email']]],
                ['bg' => 'brand', 'h' => 's', 'cells' => [[['t' => 'branch', 'pick' => 'all', 'sty' => 'line']]]],
            ]],
            'company' => ['rows' => [
                ['bg' => 'dark', 'w' => 'first', 'cells' => [['logo', 'about'], [self::MENU_2], [self::CONTACT_TITLE, 'contact', 'social']]],
            ]],
            'shop' => ['rows' => [
                ['bg' => 'brand', 'h' => 's', 'for' => 'form', 'cells' => [[self::NEWS], [['t' => 'form', 'nth' => 0]]]],
                ['bg' => 'soft', 'cells' => [['logo', 'contact'], [self::MENU_1], [self::MENU_2], ['social']]],
            ]],
            'shop_trust' => ['rows' => [
                ['bg' => 'soft', 'w' => 'first', 'cells' => [
                    ['logo', ['t' => 'contact', 'show' => ['name', 'no', 'address', 'email']]],
                    [self::MENU_1],
                    [self::MENU_2],
                    [self::CONTACT_TITLE, self::ALL_PHONES, 'hours'],
                    [self::FOLLOW_TITLE, 'social', 'app', 'bct'],
                ]],
                ['bg' => 'light', 'h' => 's', 'cells' => [[['t' => 'img', 'sz' => 's']], [['t' => 'img', 'sz' => 's']]]],
            ]],
            'map' => ['rows' => [
                ['bg' => 'soft', 'cells' => [['logo', 'contact', 'hours'], ['map']]],
            ]],
            'certificates' => ['rows' => [
                ['bg' => 'light', 'h' => 's', 'cells' => [['img']]],
                ['bg' => 'brand', 'w' => 'first', 'cells' => [['logo', 'contact'], [self::MENU_1], [self::MENU_2]]],
            ]],
            'centred' => ['rows' => [
                ['bg' => 'light', 'cells' => [['logo', 'about', 'social']]],
            ]],
            'minimal' => ['rows' => [
                ['bg' => 'dark', 'h' => 's', 'cells' => [['logo'], ['phone'], ['social']]],
            ]],
        ];
    }

    /** @return array{t: string, sty: string} */
    private static function nav(string $style): array
    {
        return ['t' => 'nav', 'sty' => $style];
    }
}
