<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Console;

use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Actions\SetPlanFeatures;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Exceptions\FeatureChangeRejectedException;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\PlanFeature;
use App\Modules\Tenancy\Models\SiteFeature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Sets the monthly AI words of the four sold plans to the owner's values (08/12/2026), keyed on the
 * plan key (made once from the plan's name, never changed):
 *
 *   platform:ai-words --dry-run   every plan with its value now and the value it would get, plus every
 *                                 per-website value of ai.words_monthly; changes nothing
 *   platform:ai-words             writes the four plans' values; nothing else
 *
 * Idempotent: a plan that already has its value is left alone (no write, no audit row). The run refuses
 * before writing anything when one of the four plans is missing. The four plans are written in ONE
 * transaction, all or nothing: a plan refused by its rules (a plan composed in the sales catalog takes its
 * AI from its catalog item, `plan_composed`) is reported with every other refused plan, and nothing is
 * changed — the run never stops half-way. Each plan's table is read and written under the plan row lock
 * (plans locked in id order, like every writer of several plans) through SetPlanFeatures, like
 * `platform:plan`, so the plan's other grants are kept, and each change is audited once committed. A per-website value is never touched: the feature is the customer's,
 * so the entitlement ignores it; it is only listed.
 */
final class PlatformAiWordsCommand extends Command
{
    /** Owner 08/12/2026 08:03 («Xử lý theo khuyến nghị cho tôi»): plan key => AI words a month. */
    public const array WORDS = ['mien-phi' => 5_000, 'co-ban' => 60_000, 'chuyen-nghiep' => 200_000, 'doanh-nghiep' => 450_000];

    /** Websites read per batch when listing the per-website values. */
    private const int SITE_BATCH = 500;

    #[\Override]
    protected $signature = 'platform:ai-words
        {--dry-run : List every plan\'s value and every per-website value; change nothing}';

    #[\Override]
    protected $description = 'Set the monthly AI words of the Free, Basic, Pro and Enterprise plans (owner 08/12).';

    public function handle(SetPlanFeatures $setFeatures, Tenancy $tenancy): int
    {
        $plans = Plan::query()->orderBy('sort_order')->orderBy('id')->get(['id', 'key', 'name']);
        $now = PlanFeature::query()->where('feature_key', AiWordQuota::FEATURE)->pluck('value', 'plan_id');
        $missing = array_values(array_diff(array_keys(self::WORDS), $plans->map(fn (Plan $plan): string => $plan->key)->all()));
        $changes = 0;

        $rows = [];
        foreach ($plans as $plan) {
            $value = $now->get($plan->id);
            $target = self::WORDS[$plan->key] ?? null;
            $changes += $target !== null && $value !== $target ? 1 : 0;
            $rows[] = [$plan->key, $plan->name, self::show($value), $target === null ? 'unchanged' : self::show($target)];
        }
        $this->table(['Plan', 'Name', AiWordQuota::FEATURE.' now', 'After'], $rows);

        if ((bool) $this->option('dry-run')) {
            $this->overrides($tenancy);
            foreach ($missing as $key) {
                $this->warn("Missing plan '{$key}': the run would refuse.");
            }
            $this->line("Would change: {$changes}");

            return self::SUCCESS;
        }

        if ($missing !== []) {
            $this->error('No plan has the key '.implode(', ', $missing).': nothing changed.');

            return self::FAILURE;
        }

        /** @var array<string, array<string, bool|int>> $written plan key → its table as written */
        $written = [];
        /** @var array<string, string> $refused plan key → reason */
        $refused = [];
        $targets = $plans->whereIn('key', array_keys(self::WORDS))->sortBy('id');
        DB::beginTransaction();
        try {
            foreach ($targets as $plan) {
                $target = self::WORDS[$plan->key];
                try {
                    // a savepoint per plan: a refused plan leaves nothing, and the others are still checked
                    DB::transaction(function () use ($plan, $target, $setFeatures, &$written): void {
                        // under the plan row lock, like every writer of a plan: a change made meanwhile is kept
                        Plan::query()->whereKey($plan->id)->lockForUpdate()->value('id');
                        /** @var array<string, bool|int> $grants */
                        $grants = PlanFeature::query()->where('plan_id', $plan->id)->pluck('value', 'feature_key')->all();
                        if (($grants[AiWordQuota::FEATURE] ?? null) === $target) {
                            return;
                        }
                        $grants[AiWordQuota::FEATURE] = $target;
                        $setFeatures->handle($plan, $grants);
                        $written[$plan->key] = $grants;
                    });
                } catch (FeatureChangeRejectedException $e) {
                    $refused[$plan->key] = $e->reason;
                }
            }
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        if ($refused !== []) {
            DB::rollBack();
            foreach ($refused as $key => $reason) {
                $this->error("{$key}: refused ({$reason}).");
            }
            $this->error('Nothing changed.');

            return self::FAILURE;
        }
        DB::commit();

        foreach ($written as $key => $grants) {
            Audit::record('provisioning.plan.features_changed', ['actor_label' => 'console', 'meta' => ['plan' => $key, 'features' => $grants]]);
            $this->line("{$key}: ".AiWordQuota::FEATURE.' = '.self::show(self::WORDS[$key]));
        }
        $this->info('Changed: '.count($written));

        return self::SUCCESS;
    }

    /** Lists every website's own value of the feature (read in each website's context: a tenant table). */
    private function overrides(Tenancy $tenancy): void
    {
        $rows = [];
        $after = 0;
        do {
            $ids = DB::table('sites')->where('id', '>', $after)->orderBy('id')->limit(self::SITE_BATCH)->pluck('id')->map(fn (mixed $id): int => Cast::int($id))->all();
            foreach ($ids as $siteId) {
                $value = $tenancy->enter($siteId, fn (): mixed => SiteFeature::query()->where('feature_key', AiWordQuota::FEATURE)->value('value'));
                if ($value !== null) {
                    $host = DB::table('domains')->where('site_id', $siteId)->where('is_primary', true)->value('hostname');
                    $rows[] = [(string) $siteId, is_string($host) ? $host : '—', self::show($value)];
                }
            }
            $after = $ids === [] ? $after : max($ids);
        } while (count($ids) === self::SITE_BATCH);

        if ($rows === []) {
            $this->line('Per-website values of '.AiWordQuota::FEATURE.': none.');

            return;
        }
        $this->line('Per-website values of '.AiWordQuota::FEATURE.' (ignored: the plan decides; never removed here): '.count($rows));
        $this->table(['Site', 'Host', 'Value'], $rows);
    }

    private static function show(mixed $value): string
    {
        return match (true) {
            is_int($value) => number_format($value, 0, '.', ','),
            is_bool($value) => $value ? 'on' : 'off',
            default => '— (default)',
        };
    }
}
