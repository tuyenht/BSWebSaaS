<?php

declare(strict_types=1);

namespace App\Modules\Import\WordPress;

use App\Modules\Import\Enums\WpReadProblem;
use App\Modules\Import\Exceptions\WpReadRefused;
use App\Modules\Import\Support\SourceAddress;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Domains\DomainName;

/**
 * The host of an old website, checked: a bare public name in lower-case ASCII, with its «www.» when it was
 * given with one. Never the platform's own hosts, nor this website's: reading ourselves would make one worker
 * wait for another. Only the name is judged here; the address it leads to is checked by SafeHttp.
 */
final readonly class SourceHost
{
    /** Bytes: 253 letters of four bytes. Reading a longer name takes time that grows faster than its length. */
    private const int MAX_BYTES = 1012;

    /** @param list<string> $ownHosts */
    private function __construct(
        public string $name,
        private array $ownHosts,
    ) {}

    /**
     * @param  list<string>  $ownHosts  the host names of the website that is imported into
     *
     * @throws WpReadRefused HostInvalid, ThisWebsite
     */
    public static function of(string $raw, array $ownHosts): self
    {
        $raw = trim($raw);
        $ascii = $raw === '' || strlen($raw) > self::MAX_BYTES || ! SourceAddress::readable($raw)
            ? false
            : idn_to_ascii(mb_strtolower($raw), IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        // also turns away an address with a path, a port or a user name, one label alone and every form of an IP
        $name = $ascii === false ? null : SiteResolver::normalize($ascii);
        if ($name === null) {
            throw new WpReadRefused(WpReadProblem::HostInvalid);
        }
        // with and without «www.» are one website
        $own = array_map(SourceAddress::host(...), $ownHosts);
        if (DomainName::isReserved($name) || in_array(SourceAddress::host($name), $own, true)) {
            throw new WpReadRefused(WpReadProblem::ThisWebsite);
        }

        return new self($name, $ownHosts);
    }

    /** Another host as the old website named it, when it could be read in place of this one; else null. */
    public function other(string $raw): ?string
    {
        try {
            $other = self::of($raw, $this->ownHosts)->name;
        } catch (WpReadRefused) {
            return null;
        }

        return $other === $this->name ? null : $other;
    }
}
