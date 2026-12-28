<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

/** Who a post is written for: the writing panel's closed list. */
enum PostAudience: string
{
    case Retail = 'retail';
    case Business = 'biz';
    case Expert = 'tech';
    case Student = 'student';
    case Scholar = 'scholar';

    /** The audience as the instructions name it. */
    public function guidance(): string
    {
        return match ($this) {
            self::Retail => 'ordinary customers: avoid jargon, use everyday examples',
            self::Business => 'businesses: talk about cost, operation and upkeep',
            self::Expert => 'people of the trade: technical terms and specifications are welcome',
            self::Student => 'pupils and students: short sentences, explain a term the first time it is used',
            self::Scholar => 'scholars and researchers: standard terms, no advertising, every claim tied to the material given',
        };
    }
}
