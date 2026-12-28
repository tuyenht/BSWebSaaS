<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Server\Tools;

use App\Modules\Import\Exceptions\WpReadRefused;
use App\Modules\Import\WordPress\SourceHost;
use App\Modules\Import\WordPress\WpRest;
use App\Modules\Mcp\Exceptions\ToolRefused;
use App\Modules\Mcp\Support\CallNotes;
use App\Modules\Mcp\Support\Connection;
use App\Modules\Mcp\Support\OldWebsites;
use App\Modules\Mcp\Support\OpenWebsite;
use App\Modules\Shared\Support\Cast;
use Illuminate\Validation\Rule;

/**
 * A tool that reads an old website, in three steps: inside the website's context, whether the old website may
 * be read (OldWebsites::host); outside any context, the reading, for its answer may take seconds and a context
 * holds a database connection; then the answer, which enters the context again, and so has the website's state
 * judged again, only for what has to be looked up here.
 *
 * Everything read there is untrusted: it is answered only cleaned, and only under a field named `old`, except
 * numbers and codes of a fixed shape.
 *
 * @template TRead
 */
abstract class OldWebsiteTool extends WebsiteTool
{
    /** The types whose items can be read. */
    protected const array TYPES = ['page', 'post'];

    /** A language code, as an item of an import can have one. */
    protected const string LOCALE = '/\A(?=.{2,12}\z)[a-z]{2,3}(?:[-_][A-Za-z0-9]{2,8})*\z/';

    /** The longest id WordPress can give, in digits as in WpRestFields. */
    protected const int MAX_ID = 999_999_999_999_999_999;

    /**
     * Outside any website context: no query here.
     *
     * @param  array<string, mixed>  $input
     * @return TRead
     *
     * @throws WpReadRefused
     * @throws ToolRefused
     */
    abstract protected function read(WpRest $old, array $input): mixed;

    /**
     * Refuses what can be refused before the old website is looked for. Outside any context.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ToolRefused
     */
    protected function admit(Connection $connection, OpenWebsite $website, array $input): void {}

    /**
     * What stands for the reading in a call that says everything itself: nothing is asked of the old website then,
     * and its place on the platform is not taken. Null when it has to be read.
     *
     * @param  array<string, mixed>  $input
     * @return TRead|null
     *
     * @throws ToolRefused
     */
    protected function given(SourceHost $host, array $input): mixed
    {
        return null;
    }

    /**
     * What else has to be fetched because of what was read, for a tool that brings files in: the place on the
     * platform (OldWebsites) is still held, and the time counts for the rest of the website. Outside any context
     * whenever something is waited for from outside. $old is not asked again here.
     *
     * @param  TRead  $read
     * @param  int  $until  nothing is begun after this (hrtime)
     * @return TRead
     *
     * @throws ToolRefused
     */
    protected function follow(Connection $connection, OpenWebsite $website, SourceHost $host, mixed $read, int $until): mixed
    {
        return $read;
    }

    /**
     * The answer from what was read. Outside any context too, but for what it looks up through $website.
     *
     * @param  array<string, mixed>  $input
     * @param  TRead  $read
     * @param  int  $until  no long work is begun after this (hrtime)
     * @return non-empty-array<string, mixed>
     *
     * @throws ToolRefused
     */
    abstract protected function tell(Connection $connection, OpenWebsite $website, SourceHost $host, array $input, mixed $read, int $until): array;

    #[\Override]
    final protected function run(Connection $connection, array $input, OpenWebsite $website, CallNotes $notes): array
    {
        $until = hrtime(true) + OldWebsites::SECONDS * 1_000_000_000;
        $this->admit($connection, $website, $input);
        $websites = app(OldWebsites::class);
        $host = $websites->host($connection, Cast::string($input['source_host'] ?? null));
        $notes->oldHost = $host->name;
        $read = $this->given($host, $input) ?? $websites->read($connection->siteId(), $host, $notes, fn (WpRest $old): mixed => $this->follow($connection, $website, $host, $this->read($old, $input), $until));

        return $this->tell($connection, $website, $host, $input, $read, $until);
    }

    /** @return list<mixed> the host is judged further by OldWebsites::host() */
    final protected static function hostRules(): array
    {
        return ['bail', 'required', 'string', 'max:253'];
    }

    /** @return list<mixed> */
    final protected static function typeRules(bool $required): array
    {
        return ['bail', $required ? 'required' : 'nullable', 'string', Rule::in(self::TYPES)];
    }

    /** @return list<mixed> */
    final protected static function idRules(): array
    {
        return ['bail', 'required', 'integer:strict', 'min:1', 'max:'.self::MAX_ID];
    }
}
