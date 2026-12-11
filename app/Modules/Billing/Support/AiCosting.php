<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use JsonException;

/**
 * What the AI a custom plan includes costs the platform, and how much AI such a plan includes
 * (platform_settings, group `billing`, key `ai_costing`; billing-pricing-spec §12.2, §12.8, §13.4.8). A
 * custom plan's quote reads it for its price floor (a price under the floor is raised to it), its 60 % gross
 * margin and the AI it includes; a ready plan's price never depends on it. It has no history: a change
 * reaches the next quote. Integer values, copied from the owner's canvas (database/seeders/data/billing-catalog.json):
 *
 *  - word_micro_vnd: worst-case cost of one AI word, in millionths of a VND (1.06 ₫ = 1 060 000);
 *  - image_vnd: worst-case cost of one generated image, in VND (2 115 ₫);
 *  - fee_multiplier_bp: what the cost is multiplied by for the provider's fees, in basis points (×1.1 = 11 000);
 *  - base_words + words_per_task × tasks, base_images + images_per_task × tasks: the AI a custom plan
 *    includes when no ready plan inside it includes more (5 000 words + 1 000 per task, 5 images + 1 per task).
 *
 * Set by the seeder on a new install and by billing:fill-catalog-defaults when missing; changed by staff
 * with billing:ai-costing (Audit). Missing or unreadable: a custom plan cannot be quoted (QuoteRefused).
 */
final readonly class AiCosting
{
    public const string KEY = 'ai_costing';

    /** The advisory lock every writer of the setting takes first (pg_advisory_xact_lock of its hash). */
    public const string LOCK = 'platform_settings:billing:ai_costing';

    /**
     * Each value's name and its bounds. The bounds keep every product the cost works out within 64 bits; a
     * word or an image never costs nothing, and the fees never lower the cost (× 1.0 at least), so the floor
     * and the margin always count the AI a plan includes.
     *
     * @var array<string, array{0: int, 1: int}>
     */
    public const array BOUNDS = [
        'word_micro_vnd' => [1, 10_000_000],
        'image_vnd' => [1, 1_000_000],
        'fee_multiplier_bp' => [10_000, 30_000],
        'base_words' => [0, 1_000_000],
        'words_per_task' => [0, 1_000_000],
        'base_images' => [0, 1_000],
        'images_per_task' => [0, 1_000],
    ];

    private function __construct(
        public int $wordMicroVnd,
        public int $imageVnd,
        public int $feeMultiplierBp,
        public int $baseWords,
        public int $wordsPerTask,
        public int $baseImages,
        public int $imagesPerTask,
    ) {}

    /**
     * The setting from its seven values by name (other keys are ignored).
     *
     * @param  array<array-key, mixed>  $values
     *
     * @throws InvalidArgumentException naming the value that is missing or out of bounds
     */
    public static function fromArray(array $values): self
    {
        $value = static function (string $name) use ($values): int {
            [$min, $max] = self::BOUNDS[$name];
            $value = $values[$name] ?? null;
            if (! is_int($value) || $value < $min || $value > $max) {
                throw new InvalidArgumentException("{$name} is a whole number from {$min} to {$max}.");
            }

            return $value;
        };

        return new self($value('word_micro_vnd'), $value('image_vnd'), $value('fee_multiplier_bp'), $value('base_words'),
            $value('words_per_task'), $value('base_images'), $value('images_per_task'));
    }

    /** The setting now, or null when none is set or the stored one cannot be read (logged). */
    public static function current(): ?self
    {
        $stored = DB::table('platform_settings')->where('group_name', CatalogSettings::GROUP)->where('key', self::KEY)->value('value');
        if ($stored === null) {
            return null;
        }

        try {
            return self::fromArray(Cast::arr(is_string($stored) ? json_decode($stored, true, 4, JSON_THROW_ON_ERROR) : $stored));
        } catch (InvalidArgumentException|JsonException $e) {
            Log::warning('The stored AI costing cannot be read: custom plans are not quoted until it is set again.', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * What $words AI words and $images images cost the platform, fee included, in whole VND rounded half up
     * once («aiCost» of the canvas: round((words × 1.06 + images × 2 115) × 1.1)).
     *
     * @throws InvalidArgumentException when a figure is too large to work out in 64 bits
     */
    public function costVnd(int $words, int $images): int
    {
        if ($words < 0 || $images < 0) {
            throw new InvalidArgumentException('AI words and images are never below zero.');
        }
        $wordMicro = self::mul($words, $this->wordMicroVnd);
        $imageVnd = self::mul($images, $this->imageVnd);
        $whole = intdiv($wordMicro, 1_000_000);
        if ($imageVnd > PHP_INT_MAX - $whole) {
            throw new InvalidArgumentException('The AI cost is too large.');
        }
        $whole += $imageVnd;
        $micro = $wordMicro % 1_000_000;
        // (whole + micro / 10^6) × fee / 10^4, split so no product leaves 64 bits
        $n = self::mul($whole, $this->feeMultiplierBp);

        return intdiv($n, 10_000) + intdiv(($n % 10_000) * 1_000_000 + $micro * $this->feeMultiplierBp + 5_000_000_000, 10_000_000_000);
    }

    /**
     * The AI a custom plan of $tasks tasks includes when no ready plan inside it includes more.
     *
     * @return array{words: int, images: int}
     */
    public function allowance(int $tasks): array
    {
        return [
            'words' => $this->baseWords + self::mul($this->wordsPerTask, max(0, $tasks)),
            'images' => $this->baseImages + self::mul($this->imagesPerTask, max(0, $tasks)),
        ];
    }

    /**
     * Keeps this as the setting, in one transaction with its line of the Audit log (old and new values;
     * $actorLabel names a writer with no signed-in user, `console` from a command) and a raise of the
     * catalog version, the last row it locks. Writers queue on one
     * advisory lock taken before the setting is read, so two writers queue even while no row exists yet.
     * Returns false when it was already the setting (nothing written).
     */
    public function save(?string $actorLabel = null): bool
    {
        return DB::transaction(function () use ($actorLabel): bool {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [self::LOCK]);
            $stored = DB::table('platform_settings')->where('group_name', CatalogSettings::GROUP)->where('key', self::KEY)->lockForUpdate()->value('value');
            $before = is_string($stored) ? json_decode($stored, true) : null;
            $before = is_array($before) ? Cast::arr($before) : null;
            if ($before !== null) {
                ksort($before);
            }
            $after = $this->toArray();
            ksort($after);
            if ($before === $after) {
                return false;
            }

            DB::table('platform_settings')->upsert(
                [['group_name' => CatalogSettings::GROUP, 'key' => self::KEY, 'value' => json_encode($this->toArray(), JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]],
                ['group_name', 'key'],
                ['value', 'updated_at'],
            );
            Audit::recordOrFail('billing.ai_costing.set', [
                'site_id' => null,
                'actor_label' => $actorLabel,
                'meta' => ['before' => $before, 'after' => $after],
            ]);
            // the setting moves a custom plan's floor, so its price: a quote read across this write reads again
            CatalogSettings::bumpVersion();

            return true;
        });
    }

    /**
     * Adds this as the setting only when none is stored, on $connection (the seeder's privileged one, or the
     * app's); returns whether it was added. Never replaces a value staff set.
     */
    public function addIfMissing(?string $connection = null): bool
    {
        return DB::connection($connection)->table('platform_settings')->insertOrIgnore([
            'group_name' => CatalogSettings::GROUP, 'key' => self::KEY,
            'value' => json_encode($this->toArray(), JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
        ]) === 1;
    }

    /** @return array{word_micro_vnd: int, image_vnd: int, fee_multiplier_bp: int, base_words: int, words_per_task: int, base_images: int, images_per_task: int} */
    public function toArray(): array
    {
        return [
            'word_micro_vnd' => $this->wordMicroVnd,
            'image_vnd' => $this->imageVnd,
            'fee_multiplier_bp' => $this->feeMultiplierBp,
            'base_words' => $this->baseWords,
            'words_per_task' => $this->wordsPerTask,
            'base_images' => $this->baseImages,
            'images_per_task' => $this->imagesPerTask,
        ];
    }

    private static function mul(int $a, int $b): int
    {
        if ($a !== 0 && $b > intdiv(PHP_INT_MAX, $a)) {
            throw new InvalidArgumentException('The AI cost is too large.');
        }

        return $a * $b;
    }
}
