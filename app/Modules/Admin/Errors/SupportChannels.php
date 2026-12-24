<?php

declare(strict_types=1);

namespace App\Modules\Admin\Errors;

use App\Modules\Shared\Support\PlatformBrand;

/**
 * How a member reaches the platform's support desk (the error pages, the dashboard's help card, the
 * guide): phone, Zalo and email, each only when it has a value (PlatformBrand: what staff set on the
 * console, else config/support.php). A page drawn while the database is down still lists them: the
 * reader then answers from its last known values (AdminErrorPages tells it to stay off the database).
 */
final class SupportChannels
{
    /**
     * @return array{phone: string, zalo: string, email: string, tel: string, zaloHref: string, mailto: string}
     */
    public static function all(): array
    {
        $brand = app(PlatformBrand::class);
        $phone = $brand->supportPhone();
        $zalo = $brand->supportZalo();
        $email = $brand->supportEmail();
        $digits = static fn (string $value): string => (string) preg_replace('/[^0-9+]/', '', $value);

        return [
            'phone' => $phone,
            'zalo' => $zalo,
            'email' => filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : '',
            'tel' => $phone !== '' ? 'tel:'.$digits($phone) : '',
            'zaloHref' => $zalo !== '' ? 'https://zalo.me/'.ltrim($digits($zalo), '+') : '',
            'mailto' => filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? 'mailto:'.$email : '',
        ];
    }

    /**
     * Whether there is any way to reach the support desk: without one, nothing sends a member there.
     *
     * @param  array{tel: string, zaloHref: string, mailto: string}  $channels  all()
     */
    public static function any(array $channels): bool
    {
        return $channels['tel'] !== '' || $channels['zaloHref'] !== '' || $channels['mailto'] !== '';
    }

    /**
     * The channels as links, in the design's order: call, Zalo, email.
     *
     * @return list<array{icon: string, label: string, href: string}>
     */
    public static function links(): array
    {
        $s = self::all();
        $links = [];
        if ($s['tel'] !== '') {
            $links[] = ['icon' => 'ri-phone', 'label' => __('errors.call', ['phone' => $s['phone']]), 'href' => $s['tel']];
        }
        if ($s['zaloHref'] !== '') {
            $links[] = ['icon' => 'ri-chat-3', 'label' => __('errors.zalo', ['zalo' => $s['zalo']]), 'href' => $s['zaloHref']];
        }
        if ($s['mailto'] !== '') {
            $links[] = ['icon' => 'ri-mail', 'label' => $s['email'], 'href' => $s['mailto']];
        }

        return $links;
    }
}
