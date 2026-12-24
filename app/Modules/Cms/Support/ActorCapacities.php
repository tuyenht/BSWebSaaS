<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Identity\Models\User;

/**
 * In what capacity somebody acts for a website (SitePersonName::byPlatform()), read from the database once per
 * person and website for the whole request: a bulk action writes a notice for every post, all by one person.
 * Bound as scoped, so what one request read never answers the next one on the same worker.
 */
final class ActorCapacities
{
    /** @var array<string, bool|null> "site:person" => what was read */
    private array $read = [];

    public function of(User $actor, int $siteId): ?bool
    {
        $key = $siteId.':'.$actor->id;
        if (! array_key_exists($key, $this->read)) {
            $this->read[$key] = SitePersonName::byPlatform(SitePersonName::standingOf($actor->id, $siteId)->value(SitePersonName::STANDING));
        }

        return $this->read[$key];
    }
}
