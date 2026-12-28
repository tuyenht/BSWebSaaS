<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai\Console;

use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use Illuminate\Support\Number;

/** One call of «Nhật ký gọi AI», as the list and its file show it. */
final readonly class AiCall
{
    /** @param  int|null  $cost  micro-USD; null for a reader who may not see what the AI costs us */
    public function __construct(
        public string $ulid,
        public CarbonImmutable $at,
        public string $site,
        public string $task,
        public string $model,
        public string $result,
        public ?string $book,
        public int $units,
        public ?int $cost,
    ) {}

    /** The job's name, as the routes tab has it. */
    public function job(): string
    {
        $job = AiConsoleData::jobOf($this->task);

        return array_key_exists($job, AiConsoleData::JOBS) ? Cast::string(__('admin.aic.job_'.$job)) : '—';
    }

    public function resultText(): string
    {
        return Cast::string(__('admin.aic.res_'.$this->result));
    }

    /** What the customer's quota gave for it. */
    public function unitsText(): string
    {
        if ($this->result === AiCallFilter::REFUSED && $this->book === 'words') {
            return Cast::string(__('admin.aic.units_out'));
        }

        return $this->units === 0 || $this->book === null
            ? '0'
            : Cast::string(__('admin.aic.units_'.$this->book, ['n' => Number::format($this->units, locale: app()->getLocale())]));
    }

    /** The support staff's column in the place of the cost: whether a fallback model answered. */
    public function fallbackText(): string
    {
        return $this->result === AiCallFilter::FALLBACK ? Cast::string(__('admin.aic.yes')) : '—';
    }
}
