<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domains;

use Illuminate\Database\Query\Builder;

/**
 * Which rows of `domains` are in service, in one place for everyone who sends somebody to a website:
 * SiteResolver (where its visitors are redirected), SiteDirectory (the address it is read at) and the admin's
 * website switcher. Each adds what it alone asks for: the primary one, no spelling that only redirects.
 */
final class DomainInService
{
    /** The name points here: verified, and not marked failing by the daily re-check. */
    public static function pointsHere(Builder $query, string $table = ''): Builder
    {
        $at = $table === '' ? '' : $table.'.';

        return $query->whereNotNull($at.'verified_at')->whereNull($at.'failing_since');
    }

    /** A person can be sent to it: a platform subdomain, or a customer's own domain that points here with HTTPS on. */
    public static function reachable(Builder $query, string $table = ''): Builder
    {
        $at = $table === '' ? '' : $table.'.';

        return $query->where(static fn (Builder $either): Builder => $either->where($at.'kind', 'subdomain')
            ->orWhere(static fn (Builder $own): Builder => self::pointsHere($own->where($at.'kind', 'custom')->where($at.'ssl_status', 'active'), $table)));
    }
}
