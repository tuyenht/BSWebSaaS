<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Tenancy\Models\TenantProbe;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use RuntimeException;

/**
 * A Livewire screen that writes a row, queues after-commit work and registers an after-rollback cleanup,
 * then ends the way it is told: as usual, with a refusal, or with a fault in its own code or while it draws itself.
 */
final class FaultProbe extends Component
{
    public bool $broken = false;

    public function write(string $end): void
    {
        TenantProbe::create(['value' => $end]);
        MarkAfterCommitJob::dispatch($end);
        DB::afterRollBack(static fn () => Cache::put('rollback-cleanup:'.$end, true));

        match ($end) {
            'fault' => $this->broken = true,
            'validation' => throw ValidationException::withMessages(['value' => 'refused']),
            'forbidden' => abort(403),
            'missing' => abort(404),
            'type' => array_sum(self::notAList()),
            default => null,
        };
    }

    /** Refuses a try and says so, beside a row about something done and work for after the commit. */
    public function refuse(): void
    {
        MarkAfterCommitJob::dispatch('refuse');
        Audit::record('auth.login.succeeded', ['actor_label' => 'done']);
        Audit::record('auth.login.failed', ['actor_label' => 'refused', 'meta' => ['reason' => 'invalid_credentials']]);
    }

    /** What a broken caller hands to array_sum(): the TypeError is the point. */
    private static function notAList(): mixed
    {
        return 'not a list';
    }

    public function render(): string
    {
        if ($this->broken) {
            throw new RuntimeException('the screen cannot be drawn');
        }

        return '<div>drawn</div>';
    }
}
