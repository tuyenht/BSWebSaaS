<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Http\Middleware;

use App\Modules\Shared\Support\Cast;
use App\Modules\Storefront\Markdown\AiToolReads;
use App\Modules\Storefront\Markdown\PageFormat;
use App\Modules\Tenancy\Context\CurrentSite;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Counts a public page an AI tool read, by the kind of reading (AiToolReads). The answer is never changed, so
 * what the edge keeps is the same with it or without it.
 *
 * What to count is settled with the answer in hand and added once that answer is sent and the website's transaction
 * is closed (terminate): a store that is slow or down delays no reader and holds no database connection, and
 * keeps the worker no longer than the short limits of its connection. It leaves a line in the log, not a report:
 * the error counter would ask the same store again.
 *
 * Sits inside ConditionalGet and outside ServePageFormat: it sees the finished answer with its type, also when
 * the tool's own copy turns out to be fresh and it is sent a 304. Only a finished GET counts, and only a page, one of
 * its readings or /llms.txt: a redirect, an error, robots.txt and the sitemap do not.
 */
final readonly class CountAiToolReads
{
    /** What terminate() adds, kept on the request: another instance of this class may be asked. */
    private const string READ = 'ai_tool_read';

    public function __construct(private AiToolReads $reads, private CurrentSite $current) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethod('GET') || $response->getStatusCode() !== 200) {
            return $response;
        }
        $bot = $this->reads->bot((string) $request->userAgent());
        $kind = $bot === null ? null : self::kind($request, (string) $response->headers->get('Content-Type'));
        if ($bot !== null && $kind !== null && $this->current->hasId()) {
            $request->attributes->set(self::READ, [$this->current->id(), $bot, $kind]);
        }

        return $response;
    }

    public function terminate(Request $request): void
    {
        $read = $request->attributes->get(self::READ);
        if (! is_array($read)) {
            return;
        }
        $request->attributes->remove(self::READ);
        [$website, $bot, $kind] = $read;

        try {
            $this->reads->add(Cast::int($website), Cast::string($bot), Cast::string($kind));
        } catch (Throwable $e) {
            Log::warning('A page read by an AI tool was not counted: '.$e->getMessage());
        }
    }

    private static function kind(Request $request, string $type): ?string
    {
        return match (true) {
            // the framework names the type of a page only when it sends it
            $type === '', str_starts_with($type, 'text/html') => AiToolReads::PAGE,
            str_starts_with($type, 'text/markdown') => PageFormat::of($request),
            str_ends_with($request->getPathInfo(), PageFormat::INDEX_PATH) => AiToolReads::INDEX,
            default => null,
        };
    }
}
