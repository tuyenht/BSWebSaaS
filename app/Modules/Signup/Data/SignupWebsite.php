<?php

declare(strict_types=1);

namespace App\Modules\Signup\Data;

use App\Modules\Shared\Support\Cast;

/**
 * Step 3 «Website đầu tiên» as checked by the form (and the retry form that starts from it): the website's
 * name, its temporary address name ({slug}.{primary base}), its kind (a site_types key) and the sample
 * design chosen, which nothing uses until the owner decides how sample designs are copied.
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
        return self::hostnameOf($this->slug);
    }

    /** The address an address name stands for. */
    public static function hostnameOf(string $slug): string
    {
        return mb_strtolower(trim($slug)).'.'.Cast::string(config('tenancy.primary_base'));
    }

    /**
     * What the progress record keeps of it for account $user (SignupProgress::queue), in the language of
     * the page it was sent from.
     *
     * @return array{name: string, slug: string, hostname: string, type: string, template: string|null, locale: string, user: int}
     */
    public function input(int $user, string $locale): array
    {
        return [
            'name' => trim($this->name),
            'slug' => mb_strtolower(trim($this->slug)),
            'hostname' => $this->hostname(),
            'type' => $this->siteType,
            'template' => $this->template,
            'locale' => $locale,
            'user' => $user,
        ];
    }
}
