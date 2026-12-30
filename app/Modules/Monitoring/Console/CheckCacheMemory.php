<?php

declare(strict_types=1);

namespace App\Modules\Monitoring\Console;

use App\Modules\Monitoring\Support\CacheMemoryReader;
use App\Modules\Monitoring\Support\NoticeMailer;
use App\Modules\Shared\Support\Cast;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Hourly: mails the platform owner when the memory of the cache server (sign-in sessions, cache,
 * locks and queue of every website) is getting full. One mail per threshold per UTC day — a jump
 * past several thresholds sends only the highest. A full server refuses writes, so a mark that
 * cannot be written never stops the mail: the warning then repeats at most once a run. Quiet
 * without a ceiling or with the notice mailer off. Never fails: a broken check must not break the
 * scheduler.
 */
final class CheckCacheMemory extends Command
{
    private const TTL_SECONDS = 172_800;

    private const BYTES_PER_MB = 1_048_576;

    #[\Override]
    protected $signature = 'monitoring:cache-memory';

    #[\Override]
    protected $description = 'Mail the operator when the memory of the cache server is getting full';

    public function handle(CacheMemoryReader $reader, NoticeMailer $mailer): int
    {
        if (! NoticeMailer::enabled()) {
            return self::SUCCESS;
        }

        $memory = $reader->read();

        if ($memory === null) {
            Log::warning('monitoring: could not read the memory use of the cache server');

            return self::SUCCESS;
        }

        if ($memory['max'] <= 0) {
            return self::SUCCESS;
        }

        $percent = intdiv($memory['used'] * 100, $memory['max']);
        $crossed = array_values(array_filter($this->thresholds(), fn (int $t): bool => $percent >= $t));

        if ($crossed === []) {
            return self::SUCCESS;
        }

        $date = now('UTC')->format('Y-m-d');
        $highest = max($crossed);

        if (! $this->claim("sent:{$date}:{$highest}")) {
            return self::SUCCESS;
        }

        // Mark the lower ones too: a later run must not send them after the higher one.
        $written = ["sent:{$date}:{$highest}"];
        foreach ($crossed as $threshold) {
            if ($this->mark("sent:{$date}:{$threshold}")) {
                $written[] = "sent:{$date}:{$threshold}";
            }
        }

        $subject = $mailer->t('monitoring.cache_memory.subject', ['percent' => (string) $percent]);
        $body = $mailer->t('monitoring.cache_memory.body', [
            'used' => $mailer->number((int) round($memory['used'] / self::BYTES_PER_MB)),
            'max' => $mailer->number((int) round($memory['max'] / self::BYTES_PER_MB)),
            'percent' => (string) $percent,
        ]);

        try {
            $mailer->sendPlain($subject, $body);
        } catch (Throwable $e) {
            // drop the marks of this run, so the next one tries again; one of a mail that did go out stays
            Log::warning('monitoring: cache memory mail could not be sent', ['error' => $e->getMessage()]);
            foreach ($written as $suffix) {
                $this->unmark($suffix);
            }
        }

        return self::SUCCESS;
    }

    /**
     * Whether this run is the one to send. add() is atomic, so two runs at the same moment send
     * once; when the store refuses the write itself, the mail goes anyway.
     */
    private function claim(string $suffix): bool
    {
        $key = $this->key($suffix);

        try {
            // has() first: a full store still answers reads, so an earlier mark is honoured
            if (Cache::has($key)) {
                return false;
            }

            return Cache::add($key, 1, self::TTL_SECONDS) || Cache::get($key) === null;
        } catch (Throwable) {
            return true;
        }
    }

    /** Whether the mark is new: false when it was there already or could not be written. */
    private function mark(string $suffix): bool
    {
        try {
            return Cache::add($this->key($suffix), 1, self::TTL_SECONDS);
        } catch (Throwable) {
            // the store refuses writes: the mail matters more than the mark
            return false;
        }
    }

    private function unmark(string $suffix): void
    {
        try {
            Cache::forget($this->key($suffix));
        } catch (Throwable $e) {
            Log::warning('monitoring: cache memory mark could not be dropped', ['error' => $e->getMessage()]);
        }
    }

    /** @return list<int> */
    private function thresholds(): array
    {
        $configured = config('monitoring.cache_memory.thresholds');
        $values = array_values(array_filter(
            array_map(fn (mixed $v): int => Cast::int($v), is_array($configured) ? $configured : []),
            fn (int $v): bool => $v > 0,
        ));

        return $values !== [] ? $values : [75, 90];
    }

    private function key(string $suffix): string
    {
        return Cast::string(config('monitoring.key_prefix'), 'monitoring:').'cache-memory:'.$suffix;
    }
}
