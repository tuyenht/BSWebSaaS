<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\DB;
use JsonException;
use Throwable;

/**
 * What the platform calls itself, how customers reach it and how its admin looks: its name, its
 * tagline, the support e-mail, phone and Zalo, the logo staff uploaded, the admin's brand colour and the
 * footer's «Phát triển bởi» line. The one reader of these values. Staff set them on the console («Cài đặt › Thông tin» and
 * «Thương hiệu trắng»); they are kept in one platform-wide row (platform_settings, group `brand`, key `config`)
 * that holds only the fields staff changed, and a field that is not there follows the server's
 * configuration (config/admin.php `brand`, config/support.php).
 *
 * A field saved blank: the name and the tagline are never blank there (blank is "back to the
 * server's value"), while a blank support channel means the channel is not shown.
 *
 * Nothing is read until a value is asked for, so a page that shows none of them (every storefront page
 * but a trial website's, whose footer names the platform) costs nothing. A trial website's pages already
 * kept at the edge show a new name at their next midnight at the latest: a rename purges no website. The row is remembered for one request or queued job (bound scoped) and shared
 * between processes in the cache, "nothing saved yet" included: used as it is for FRESH seconds, then
 * read again. A write drops the shared copy once committed (AdminServiceProvider), so FRESH only bounds
 * a read that raced the write. The copy is kept for KEEP seconds, so while the database does not answer
 * the last known values are still shown. Only the stored row is remembered, never the values
 * worked out from it. No getter throws: they are called from views and from error pages.
 */
final class PlatformBrand
{
    public const string GROUP = 'brand';

    public const string KEY = 'config';

    /** The stored fields. */
    public const array FIELDS = ['name', 'tagline', 'support_email', 'support_phone', 'support_zalo'];

    /** The stored fields of the admin's look. `logo` is a storage key, `built_by_show` is '1' or '0'. */
    public const array LOOK = ['logo', 'color', 'built_by_show', 'built_by_name'];

    /** The storage key of an uploaded logo: the platform's own folder, a fixed name and its content's hash. */
    public const string LOGO_PATTERN = '#\Asys/logo-[0-9a-f]{12}\.png\z#';

    /** The fields whose blank means "not shown"; blank in any other is "the server's value". */
    public const array CHANNELS = ['support_email', 'support_phone', 'support_zalo'];

    /** Seconds the shared copy is used without asking the database. */
    public const int FRESH = 60;

    /** Seconds the shared copy is kept as the last known row. */
    public const int KEEP = 86_400;

    /** Bump when the SHAPE of the cached value changes: the old value outlives the deploy. */
    private const string CACHE_KEY = 'platform-brand:v1';

    /** @var array<string, mixed>|null the stored row of this unit of work, null until it is needed */
    private ?array $row = null;

    /** Whether this unit of work leaves the database alone. */
    private bool $offDatabase = false;

    /** Writes of the row by this unit of work whose transaction is still open: only the database knows it then. */
    private int $openWrites = 0;

    public function __construct(private readonly Cache $cache) {}

    public function name(): string
    {
        return self::resolve($this->row())['name'];
    }

    public function tagline(): string
    {
        return self::resolve($this->row())['tagline'];
    }

    /**
     * The support e-mail people SEE (blank: not shown). Where a request for help is sent is
     * helpMailbox(), which is never blank just because the address is hidden.
     */
    public function supportEmail(): string
    {
        return self::resolve($this->row())['support_email'];
    }

    /**
     * supportEmail(), only when an address was chosen for support: blank where it would be the sender's address.
     * For a mail made by a queue worker, which may still hold there another website's own sender.
     */
    public function chosenSupportEmail(): string
    {
        return self::text($this->row(), 'support_email') ?? trim(Cast::string(config('support.mailbox')));
    }

    public function supportPhone(): string
    {
        return self::resolve($this->row())['support_phone'];
    }

    public function supportZalo(): string
    {
        return self::resolve($this->row())['support_zalo'];
    }

    /**
     * Where a website's request for help is SENT: the support e-mail staff set, else the server's
     * mailbox (hiding the e-mail must not lose the requests). Never shown to a customer.
     */
    public function helpMailbox(): string
    {
        return self::filled($this->row(), 'support_email') ?? self::resolve([])['support_email'];
    }

    /**
     * The storage key of the logo staff uploaded; null when there is none, and for a stored value that is not
     * such a key. Its address, and the server's logo in its place, are the caller's (Admin's PlatformLogo).
     */
    public function logoKey(): ?string
    {
        return self::resolveLook($this->row())['logo'] ?: null;
    }

    /** The key of the admin's brand colour; one the table does not hold is the caller's to replace (AdminBrandColor). */
    public function color(): string
    {
        return self::resolveLook($this->row())['color'];
    }

    public function showsBuiltBy(): bool
    {
        return self::resolveLook($this->row())['built_by_show'] === '1';
    }

    public function builtByName(): string
    {
        return self::resolveLook($this->row())['built_by_name'];
    }

    /**
     * From here on this unit of work asks only the cache, then the configuration: for a page drawn
     * because the database does not answer, or while it must be left alone.
     */
    public function stayOffDatabase(): void
    {
        $this->offDatabase = true;
    }

    /**
     * The row was written: read it again here, and drop the shared copy once the write is committed
     * (at once outside a transaction). Until then nothing read here is shared, so a write that is
     * rolled back leaves the shared copy as it was.
     */
    public function forget(): void
    {
        $this->row = null;
        $this->openWrites++;
        // only this write: one rolled back to a savepoint may leave an earlier one open
        DB::afterRollBack(function (): void {
            $this->row = null;
            $this->openWrites = max(0, $this->openWrites - 1);
        });
        DB::afterCommit(function (): void {
            $this->row = null;
            $this->openWrites = 0;
            try {
                $this->cache->forget(self::CACHE_KEY);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * The values a stored row gives, each field on its own: the row's, else the server's.
     *
     * @param  array<string, mixed>  $row
     * @return array{name: string, tagline: string, support_email: string, support_phone: string, support_zalo: string}
     */
    public static function resolve(array $row): array
    {
        return [
            'name' => self::filled($row, 'name') ?? Cast::string(config('admin.brand.name')),
            'tagline' => self::filled($row, 'tagline') ?? Cast::string(config('admin.brand.tagline')),
            'support_email' => self::text($row, 'support_email')
                ?? trim(Cast::string(config('support.mailbox')) ?: Cast::string(config('mail.from.address'))),
            'support_phone' => self::text($row, 'support_phone') ?? trim(Cast::string(config('support.phone'))),
            'support_zalo' => self::text($row, 'support_zalo') ?? trim(Cast::string(config('support.zalo'))),
        ];
    }

    /**
     * resolve() for the fields of the admin's look; a blank logo is the server's.
     *
     * @param  array<string, mixed>  $row
     * @return array{logo: string, color: string, built_by_show: string, built_by_name: string}
     */
    public static function resolveLook(array $row): array
    {
        $show = $row['built_by_show'] ?? null;
        $logo = $row['logo'] ?? null;

        return [
            'logo' => is_string($logo) && preg_match(self::LOGO_PATTERN, $logo) === 1 ? $logo : '',
            'color' => self::filled($row, 'color') ?? Cast::string(config('admin.brand.color')),
            'built_by_show' => $show === '1' || $show === '0' ? $show : (config('admin.brand.built_by.show') ? '1' : '0'),
            'built_by_name' => self::filled($row, 'built_by_name') ?? trim(Cast::string(config('admin.brand.built_by.name'))),
        ];
    }

    /**
     * A stored value as a row of named fields; anything else (a text, a list, nothing) is an empty row.
     *
     * @return array<string, mixed>
     */
    public static function shape(mixed $value): array
    {
        if (is_string($value)) {
            try {
                $value = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return [];
            }
        }
        $row = [];
        foreach (is_array($value) ? $value : [] as $key => $field) {
            if (is_string($key)) {
                $row[$key] = $field;
            }
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function row(): array
    {
        // while the write is open nothing is remembered either: it may still be rolled back
        return $this->openWrites > 0 ? $this->load() : $this->row ??= $this->load();
    }

    /** @return array<string, mixed> */
    private function load(): array
    {
        $kept = $this->openWrites > 0 && ! $this->offDatabase ? null : $this->kept();
        if ($kept !== null) {
            $age = now()->getTimestamp() - $kept['at'];
            if ($this->offDatabase || ($age >= 0 && $age < self::FRESH)) {
                return $kept['value'];
            }
        }
        if ($this->offDatabase) {
            return [];
        }

        try {
            $row = self::shape(DB::table('platform_settings')->where('group_name', self::GROUP)->where('key', self::KEY)->value('value'));
        } catch (Throwable $e) {
            report($e);

            return $kept['value'] ?? [];
        }
        if ($this->openWrites === 0) {
            try {
                $this->cache->put(self::CACHE_KEY, ['at' => now()->getTimestamp(), 'value' => $row], self::KEEP);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $row;
    }

    /** @return array{at: int, value: array<string, mixed>}|null the shared copy, however old */
    private function kept(): ?array
    {
        try {
            $kept = $this->cache->get(self::CACHE_KEY);
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        return is_array($kept) && is_int($kept['at'] ?? null) && is_array($kept['value'] ?? null)
            ? ['at' => $kept['at'], 'value' => self::shape($kept['value'])]
            : null;
    }

    /**
     * A field staff saved, blank included; null when the row does not hold it as a text.
     *
     * @param  array<string, mixed>  $row
     */
    private static function text(array $row, string $field): ?string
    {
        $value = $row[$field] ?? null;

        return is_string($value) ? trim($value) : null;
    }

    /** @param  array<string, mixed>  $row */
    private static function filled(array $row, string $field): ?string
    {
        $value = self::text($row, $field);

        return $value === '' ? null : $value;
    }
}
