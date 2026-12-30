<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Markdown;

use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Facades\Redis;
use Redis as PhpRedis;
use RuntimeException;

/**
 * How often AI tools read the public websites, counted per calendar month in Valkey: `ai_reads:{Ym}` holds a
 * field `{bot}:{kind}` summed over every website, `ai_reads:{Ym}:sites` a field `{website id}:{kind}` for the
 * readings made for them (an ordinary page is counted in the sums only, so this hash holds three fields a
 * website at most). Numbers only: no address, no browser string, no page.
 *
 * A bot is what the request calls itself, one of the names in `seo.ai_crawlers`; anybody can use such a name.
 * Only what reaches the application is counted: a copy the edge serves by itself is not.
 */
final readonly class AiToolReads
{
    /** The page's own HTML, as visitors get it. */
    public const string PAGE = 'page';

    /** Every kind: the HTML page, its two readings (PageFormat) and the website's index. */
    public const array KINDS = [self::PAGE, PageFormat::MARKDOWN, PageFormat::LLMS, self::INDEX];

    /** /llms.txt, in any language. */
    public const string INDEX = 'index';

    /** The same store as the default connection, given up on after a fraction of a second (config/database.php). */
    private const string CONNECTION = 'counts';

    /** Days the sums are kept after the last read of their month: a year can be compared with the one before. */
    public const int KEEP_DAYS = 400;

    /** Days the numbers per website are kept, which grow with the number of websites. */
    public const int KEEP_DAYS_PER_WEBSITE = 120;

    /** The bot a browser string names, as `seo.ai_crawlers` spells it; null for everybody else. */
    public function bot(string $userAgent): ?string
    {
        if ($userAgent === '') {
            return null;
        }
        foreach ([...Cast::strings(config('seo.ai_crawlers.crawlers')), ...Cast::strings(config('seo.ai_crawlers.user_triggered'))] as $name) {
            if ($name !== '' && stripos($userAgent, $name) !== false) {
                return $name;
            }
        }

        return null;
    }

    /** Adds one read, in one round trip. Throws when the store does not answer. */
    public function add(int $website, string $bot, string $kind): void
    {
        $connection = Redis::connection(self::CONNECTION);
        if (! $connection instanceof PhpRedisConnection) { // @phpstan-ignore instanceof.alwaysTrue (REDIS_CLIENT can change it at runtime)
            throw new RuntimeException('The counts of AI tools need the phpredis client.');
        }
        $month = 'ai_reads:'.$this->month();
        $connection->pipeline(static function (PhpRedis $pipe) use ($month, $website, $bot, $kind): void {
            $pipe->hIncrBy($month, $bot.':'.$kind, 1);
            $pipe->expire($month, self::KEEP_DAYS * 86400);
            if ($kind !== self::PAGE) {
                $pipe->hIncrBy($month.':sites', $website.':'.$kind, 1);
                $pipe->expire($month.':sites', self::KEEP_DAYS_PER_WEBSITE * 86400);
            }
        });
    }

    /**
     * One month over every website: bot → kind → number.
     *
     * @return array<array-key, array<string, int>>
     */
    public function byBot(string $month): array
    {
        return self::table(Redis::hgetall('ai_reads:'.$month));
    }

    /**
     * One month per website: website id → kind → number, HTML pages left out.
     *
     * @return array<array-key, array<string, int>>
     */
    public function byWebsite(string $month): array
    {
        return self::table(Redis::hgetall('ai_reads:'.$month.':sites'));
    }

    /** The calendar month $monthsAgo months back (`202612`), in the operator's time zone. */
    public function month(int $monthsAgo = 0): string
    {
        return CarbonImmutable::now(Cast::string(config('monitoring.timezone')) ?: 'UTC')->startOfMonth()->subMonths($monthsAgo)->format('Ym');
    }

    /** @return array<array-key, array<string, int>> */
    private static function table(mixed $hash): array
    {
        $rows = [];
        foreach (Cast::arr($hash) as $field => $count) {
            [$row, $kind] = [...explode(':', (string) $field, 2), ''];
            $rows[$row][$kind] = Cast::int($count);
        }

        return $rows;
    }
}
