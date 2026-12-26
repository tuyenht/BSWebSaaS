<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Models\PlatformSetting;
use App\Modules\Admin\Theme\AdminBrandColor;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlatformBrand;
use Illuminate\Support\Facades\DB;

/**
 * Writes what the platform calls itself, its support channels and its admin's look (read by Shared\Support\PlatformBrand):
 * one row that holds only the fields staff changed, so every other field keeps following the
 * server's configuration. The caller says who may write; this class cleans, checks and stores.
 */
final class PlatformBrandSettings
{
    /** Longest value per field, in characters. */
    public const array MAX = ['name' => 60, 'tagline' => 120, 'support_email' => 255, 'support_phone' => 30, 'support_zalo' => 30, 'built_by_name' => 60];

    public function __construct(private readonly PlatformSettings $settings) {}

    /**
     * The values in force, read from the database rather than the shared copy: what the form shows.
     *
     * @return array{name: string, tagline: string, support_email: string, support_phone: string, support_zalo: string}
     */
    public function values(): array
    {
        return PlatformBrand::resolve(PlatformBrand::shape($this->settings->get(PlatformBrand::GROUP, PlatformBrand::KEY)));
    }

    /**
     * values() for the admin's look; a colour the table does not hold reads as the one that is printed.
     *
     * @return array{logo: string, color: string, built_by_show: string, built_by_name: string}
     */
    public function look(): array
    {
        $look = PlatformBrand::resolveLook(PlatformBrand::shape($this->settings->get(PlatformBrand::GROUP, PlatformBrand::KEY)));
        $look['color'] = AdminBrandColor::pick($look['color'])['key'] ?? $look['color'];

        return $look;
    }

    /**
     * One line of text, as it is kept: control characters and line breaks become spaces (these values go
     * into mail subjects and sender names), outer and repeated spaces dropped; one made only of
     * characters nobody can see is blank.
     */
    public static function clean(string $value): string
    {
        $line = trim(Cast::string(preg_replace('/[\p{Cc}\p{Z}]+/u', ' ', $value)));

        return preg_match('/\A[\p{C}\p{Z}]*\z/u', $line) === 1 ? '' : $line;
    }

    /** Why a cleaned value cannot be saved, as the key of its message; null when it can. */
    public static function problem(string $field, string $value): ?string
    {
        return match (true) {
            $value === '' => null,
            mb_strlen($value) > (self::MAX[$field] ?? 0) => 'admin.gs.err_long',
            $field === 'support_email' && ! self::isEmail($value) => 'admin.gs.err.email',
            $field === 'support_phone' && ! self::isPhone($value) && ! self::isServiceNumber($value) => 'admin.sysinfo.err.phone',
            $field === 'support_zalo' && ! self::isPhone($value) => 'admin.sysinfo.err.zalo',
            default => null,
        };
    }

    /**
     * Saves the given fields (cleaned and checked by the caller) into the row as it is now, under its
     * lock, so a field someone else saved meanwhile is kept. A blank name or tagline leaves the row,
     * which puts the server's value back, and so does a blank logo; a blank channel stays in it as "not shown". One audit
     * line says who changed what; with nothing to change neither is written.
     *
     * @param  array<string, string>  $changes  field => value
     * @return bool whether anything was written
     */
    public function save(array $changes, string $action = 'platform.brand.info_changed'): bool
    {
        $changes = array_intersect_key($changes, array_flip([...PlatformBrand::FIELDS, ...PlatformBrand::LOOK]));
        // whoever calls: a logo that is not the key of an uploaded one, a colour outside the table and a switch
        // that is neither on nor off are never stored
        if (($changes['logo'] ?? '') !== '' && preg_match(PlatformBrand::LOGO_PATTERN, $changes['logo']) !== 1) {
            unset($changes['logo']);
        }
        if (isset($changes['color']) && ! isset(AdminBrandColor::table()[$changes['color']])) {
            unset($changes['color']);
        }
        if (isset($changes['built_by_show']) && ! in_array($changes['built_by_show'], ['0', '1'], true)) {
            unset($changes['built_by_show']);
        }
        if ($changes === []) {
            return false;
        }

        return (new PlatformSetting)->getConnection()->transaction(function () use ($changes, $action): bool {
            $at = ['group_name' => PlatformBrand::GROUP, 'key' => PlatformBrand::KEY];
            // The row must exist to be locked: two first saves at once then queue on it.
            $created = DB::table('platform_settings')->insertOrIgnore([...$at, 'value' => '{}', 'created_at' => now(), 'updated_at' => now()]) === 1;

            $changed = [];
            $written = $this->settings->change(PlatformBrand::GROUP, PlatformBrand::KEY, function (?array $stored) use ($changes, &$changed): ?array {
                $before = PlatformBrand::shape($stored);
                $after = $before;
                $shown = self::resolved($before);
                foreach ($changes as $field => $value) {
                    if ($value === $shown[$field]) {
                        continue;
                    }
                    if ($value === '' && ! in_array($field, PlatformBrand::CHANNELS, true)) {
                        unset($after[$field]);
                    } else {
                        $after[$field] = $value;
                    }
                }
                if ($after === $before) {
                    return null;
                }
                foreach (self::resolved($after) as $field => $value) {
                    if (($after[$field] ?? null) !== ($before[$field] ?? null)) {
                        $changed[$field] = ['from' => $shown[$field], 'to' => $value];
                    }
                }

                return $after;
            });

            if ($written === null) {
                if ($created) {
                    DB::table('platform_settings')->where($at)->delete();
                }

                return false;
            }
            Audit::recordInTransaction($action, ['actor_id' => auth()->id(), 'meta' => ['changed' => $changed]]);

            return true;
        });
    }

    /**
     * Every value in force for a stored row.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, string>
     */
    private static function resolved(array $row): array
    {
        return [...PlatformBrand::resolve($row), ...PlatformBrand::resolveLook($row)];
    }

    private static function isEmail(string $value): bool
    {
        return preg_match('/\A[^\s@]+@[^\s@]+\.[a-z]{2,}\z/i', $value) === 1 && filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
    }

    /** A Vietnamese phone number: 0 or +84, then 8 to 10 digits; spaces, dots and dashes between them. */
    private static function isPhone(string $value): bool
    {
        return preg_match('/\A(\+84|0)\d{8,10}\z/', self::digits($value)) === 1;
    }

    /** A service line: 1800 or 1900, then 4 to 6 digits. */
    private static function isServiceNumber(string $value): bool
    {
        return preg_match('/\A1[89]00\d{4,6}\z/', self::digits($value)) === 1;
    }

    /** The number without its separators; '' when anything else is written in it. */
    private static function digits(string $value): string
    {
        return preg_match('/\A\+?[\d .-]+\z/', $value) === 1 ? Cast::string(preg_replace('/[ .-]/', '', $value)) : '';
    }
}
