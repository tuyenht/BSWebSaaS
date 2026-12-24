<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Context;

use PDOException;
use RuntimeException;
use Throwable;

/**
 * One website's work failed in a sweep (Tenancy::eachSite), as it may be logged: which website, what
 * kind of fault, its SQLSTATE and where. Never the fault's own message, nor the fault as the previous
 * exception: a failed query's message carries the values of its rows. The exception stands at the line
 * of ours that failed, so an error counter tells the faults of two commands apart. A fault that shows
 * only once the work has ended (undone by the database, a transaction left open, a lost connection it
 * went on from) has no such line: it stands in Tenancy, the same for every command.
 */
final class SiteWorkFailed extends RuntimeException
{
    public readonly ?string $sqlState;

    /** @var class-string|null the class of the fault, null when the database had undone the work */
    public readonly ?string $causeClass;

    /** @param  Throwable|null  $cause  null when the work ended well but the database had undone it */
    public function __construct(public readonly int $siteId, ?Throwable $cause = null)
    {
        $this->sqlState = self::state($cause);
        $this->causeClass = $cause === null ? null : $cause::class;
        $place = self::place($cause);

        parent::__construct($cause === null
            ? "The work for website {$siteId} was undone: one of its statements had failed and it went on."
            : sprintf(
                'The work for website %d failed: %s%s at %s',
                $siteId,
                $cause::class,
                $this->sqlState === null ? '' : " [{$this->sqlState}]",
                $place === null ? basename($cause->getFile()).':'.$cause->getLine() : substr($place[0], strlen(base_path()) + 1).':'.$place[1],
            ));

        if ($place !== null) {
            [$this->file, $this->line] = $place;
        }
    }

    /** @return array{site_id: int} read by Laravel's exception handler */
    public function context(): array
    {
        return ['site_id' => $this->siteId];
    }

    private static function state(?Throwable $cause): ?string
    {
        for ($at = $cause; $at !== null; $at = $at->getPrevious()) {
            $state = $at instanceof PDOException ? ($at->errorInfo[0] ?? $at->getCode()) : null;
            if (is_string($state) && preg_match('/\A[0-9A-Z]{5}\z/', $state) === 1) {
                return $state;
            }
        }

        return null;
    }

    /**
     * The nearest line of our own code, the connection class every statement passes left out.
     *
     * @return array{string, int}|null
     */
    private static function place(?Throwable $cause): ?array
    {
        if ($cause === null) {
            return null;
        }

        $base = base_path().'/';
        foreach ([['file' => $cause->getFile(), 'line' => $cause->getLine()], ...$cause->getTrace()] as $frame) {
            $file = $frame['file'] ?? '';
            if (str_starts_with($file, $base) && ! str_starts_with($file, $base.'vendor/') && ! str_contains($file, '/Tenancy/Database/')) {
                return [$file, $frame['line'] ?? 0];
            }
        }

        return null;
    }
}
