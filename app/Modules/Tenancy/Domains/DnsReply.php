<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domains;

/**
 * A DNS reply from one name server, as the authoritative lookup reads it: the AA and TC flags, the
 * response code and the three record sections.
 */
final readonly class DnsReply
{
    public const int NOERROR = 0;

    public const int NXDOMAIN = 3;

    /**
     * @param  list<DnsRecord>  $answers
     * @param  list<DnsRecord>  $authority
     * @param  list<DnsRecord>  $additional
     */
    public function __construct(
        public bool $authoritative,
        public bool $truncated = false,
        public int $rcode = self::NOERROR,
        public array $answers = [],
        public array $authority = [],
        public array $additional = [],
    ) {}
}
