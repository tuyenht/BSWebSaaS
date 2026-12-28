<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Cms\Support\SitePersonName;
use App\Modules\Rbac\Registry\PermissionRegistry;

/**
 * The lines of a «Người tạo» filter, one for each way the website names people (SitePersonName): a member by
 * themself, under their public code; the platform's staff together (STAFF); everybody else together (LEFT).
 * The reader's own line is always their own. Whether two rows are by the same support account, or by the same
 * person who left, is not told.
 */
final class PersonLines
{
    public const string STAFF = 'staff';

    public const string LEFT = 'left';

    public const array GROUPS = [self::STAFF, self::LEFT];

    /** @param  mixed  $standing  what SitePersonName::standing() answered; null for a member, who has a line of their own */
    public static function group(mixed $standing): ?string
    {
        return match (SitePersonName::byPlatform($standing)) {
            true => self::STAFF,
            false => null,
            null => self::LEFT,
        };
    }

    /**
     * Whether a person's rows are under one of the chosen lines.
     *
     * @param  list<string>  $chosen
     */
    public static function covers(array $chosen, string $ulid, mixed $standing): bool
    {
        return in_array($ulid, $chosen, true) || in_array(self::group($standing), $chosen, true);
    }

    /**
     * The chosen values as lines. The code of one person of a group (a link kept from when each had a line)
     * is read as the group's line: it opens, and does not tell that person's rows from the others'. The
     * reader's own code, and a value that is nobody's here, stay as they are.
     *
     * @param  list<string>  $chosen
     * @param  array<string, mixed>  $standings  ulid => standing of the people known here
     * @return list<string>
     */
    public static function settle(array $chosen, array $standings, string $me): array
    {
        return array_values(array_unique(array_map(
            static fn (string $value): string => $value === $me || ! array_key_exists($value, $standings) ? $value : (self::group($standings[$value]) ?? $value),
            $chosen,
        )));
    }

    /**
     * The lines of $people: the reader first when they are among them, the others by name, each with the rows
     * of everybody under it. A group nobody but the reader is in shows only once chosen (their own line says
     * the same); a chosen group is there even with nobody in it, so that what is chosen has its words.
     *
     * @param  list<array{ulid: string, standing: mixed, name: string, count: int}>  $people  `name` as the website reads it
     * @param  list<string>  $chosen
     * @return list<array{value: string, name: string, count: int}>
     */
    public static function fold(array $people, string $me, array $chosen): array
    {
        $lines = [];
        $own = null;
        $shown = array_fill_keys(array_intersect(self::GROUPS, $chosen), true);
        foreach (array_keys($shown) as $group) {
            $lines[$group] = ['value' => $group, 'name' => self::nameOf($group), 'count' => 0];
        }
        foreach ($people as $person) {
            $group = self::group($person['standing']);
            if ($person['ulid'] === $me) {
                $own = ['value' => $me, 'name' => $person['name'], 'count' => $person['count']];
            }
            if ($group === null) {
                if ($person['ulid'] !== $me) {
                    $lines[$person['ulid']] = ['value' => $person['ulid'], 'name' => $person['name'], 'count' => $person['count']];
                }

                continue;
            }
            $lines[$group] ??= ['value' => $group, 'name' => self::nameOf($group), 'count' => 0];
            $lines[$group]['count'] += $person['count'];
            if ($person['ulid'] !== $me) {
                $shown[$group] = true;
            }
        }
        $lines = array_filter($lines, static fn (array $line): bool => ! in_array($line['value'], self::GROUPS, true) || isset($shown[$line['value']]));
        usort($lines, static fn (array $a, array $b): int => [mb_strtolower($a['name']), $a['value']] <=> [mb_strtolower($b['name']), $b['value']]);

        return $own === null ? $lines : [$own, ...$lines];
    }

    private static function nameOf(string $group): string
    {
        return SitePersonName::say($group === self::STAFF ? PermissionRegistry::PLATFORM_TEAM_ID : null, '') ?? SitePersonName::left();
    }
}
