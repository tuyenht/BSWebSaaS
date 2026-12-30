<?php

namespace Tests\Tools\AdminPreview;

use App\Modules\Identity\Models\User;
use Closure;

/** What one group of admin preview screens hands to the groups after it. */
final class Preview
{
    public string $platform;

    public User $top;

    public User $operator;

    public string $auditHtml;

    public string $siteUlid;

    public Closure $withSnapshot;

    public Closure $swap;

    public string $filed;

    public function __construct(public readonly string $dir, public readonly User $owner) {}

    /** A group file is loaded once: some declare a function, and PHP refuses a second declaration. */
    public static function group(string $name): Closure
    {
        static $loaded = [];

        return $loaded[$name] ??= require __DIR__."/{$name}.php";
    }
}
