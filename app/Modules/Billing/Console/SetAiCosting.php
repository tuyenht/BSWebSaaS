<?php

declare(strict_types=1);

namespace App\Modules\Billing\Console;

use App\Modules\Billing\Support\AiCosting;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Sets what the AI of a custom plan costs the platform and how much AI such a plan includes (AiCosting;
 * staff, until the owner draws a screen for it). The seven options are given together, as whole numbers,
 * and replace the setting; a value out of its bounds refuses the whole command, nothing written. Before a
 * change is written the command prints the values and asks to go on; --yes answers for a script, and with
 * --no-interaction and no --yes nothing is written. A change is written with its line of the Audit log,
 * named `console`; the same values again write nothing. With no option, prints the setting.
 */
final class SetAiCosting extends Command
{
    /** Option name → setting key. */
    private const array OPTIONS = [
        'word-micro-vnd' => 'word_micro_vnd',
        'image-vnd' => 'image_vnd',
        'fee-bp' => 'fee_multiplier_bp',
        'base-words' => 'base_words',
        'words-per-task' => 'words_per_task',
        'base-images' => 'base_images',
        'images-per-task' => 'images_per_task',
    ];

    #[\Override]
    protected $signature = 'billing:ai-costing
        {--word-micro-vnd= : Cost of one AI word, in millionths of a VND (1.06 VND = 1060000)}
        {--image-vnd= : Cost of one generated image, in VND}
        {--fee-bp= : What the cost is multiplied by for fees, in basis points (x1.1 = 11000)}
        {--base-words= : AI words a custom plan includes before its tasks}
        {--words-per-task= : AI words a custom plan includes for each task}
        {--base-images= : Images a custom plan includes before its tasks}
        {--images-per-task= : Images a custom plan includes for each task}
        {--yes : Save without asking (scripts); the values are still printed first}';

    #[\Override]
    protected $description = 'Set the AI costing that prices custom plans, or show the one set';

    public function handle(): int
    {
        $given = [];
        foreach (self::OPTIONS as $option => $key) {
            $value = $this->option($option);
            if ($value !== null) {
                $given[$key] = $value;
            }
        }

        if ($given === []) {
            $current = AiCosting::current();
            if ($current === null) {
                $this->warn('No AI costing is set: custom plans cannot be quoted.');

                return self::SUCCESS;
            }
            $this->show('AI costing set', $current);

            return self::SUCCESS;
        }

        if (count($given) !== count(self::OPTIONS)) {
            $this->error('Give all seven options together. Nothing was changed.');

            return self::FAILURE;
        }

        $values = [];
        foreach ($given as $key => $value) {
            if (preg_match('/^\d{1,9}$/', $value) !== 1) {
                $this->error("{$key} is a whole number. Nothing was changed.");

                return self::FAILURE;
            }
            $values[$key] = (int) $value;
        }

        try {
            $costing = AiCosting::fromArray($values);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage().' Nothing was changed.');

            return self::FAILURE;
        }

        if (AiCosting::current()?->toArray() === $costing->toArray()) {
            $this->show('AI costing unchanged', $costing);

            return self::SUCCESS;
        }

        $this->show('AI costing to save', $costing);
        if ($this->option('yes') !== true && ! $this->confirm('Is every value above right? Save this AI costing', false)) {
            $this->warn('Nothing was changed.');

            return self::FAILURE;
        }

        $this->show($costing->save('console') ? 'AI costing saved' : 'AI costing unchanged', $costing);

        return self::SUCCESS;
    }

    private function show(string $title, AiCosting $costing): void
    {
        $this->info($title.':');
        $this->line('  Word: '.number_format($costing->wordMicroVnd / 1_000_000, 6, '.', '').' VND');
        $this->line("  Image: {$costing->imageVnd} VND");
        $this->line('  Fees: x'.number_format($costing->feeMultiplierBp / 10_000, 4, '.', ''));
        $this->line("  Words included: {$costing->baseWords} + {$costing->wordsPerTask} per task");
        $this->line("  Images included: {$costing->baseImages} + {$costing->imagesPerTask} per task");
    }
}
