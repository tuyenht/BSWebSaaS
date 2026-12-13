<?php

declare(strict_types=1);

namespace App\Modules\Signup\Data;

use App\Modules\Shared\Support\Cast;

/**
 * Step 3 «Website đầu tiên» as checked by the form: the website's name, its temporary address name
 * ({slug}.{primary base}), its kind (a site_types key) and the sample design chosen, which nothing uses
 * until the owner decides how sample designs are copied.
 */
final readonly class SignupWebsite
{
    public function __construct(
        public string $name,
        public string $slug,
        public string $siteType,
        public ?string $template = null,
    ) {}

    /** The website's first address: the address name under the platform's primary base. */
    public function hostname(): string
    {
        return mb_strtolower(trim($this->slug)).'.'.Cast::string(config('tenancy.primary_base'));
    }
}
