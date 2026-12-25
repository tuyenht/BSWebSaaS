<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Server\Tools;

use App\Modules\Import\Exceptions\ImportFault;
use App\Modules\Mcp\Enums\ToolProblem;
use App\Modules\Mcp\Exceptions\ToolRefused;
use App\Modules\Mcp\Server\WebsiteServer;
use App\Modules\Mcp\Support\CallLimits;
use App\Modules\Mcp\Support\CallLog;
use App\Modules\Mcp\Support\Connection;
use App\Modules\Mcp\Support\OldText;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Throwable;

/**
 * A tool that works in the one website of the connection that calls it. The person, the website and the scopes
 * come from the Connection on the request and from nowhere else. A tool names its fields (rules()) and gives its
 * answer (answer()); everything around that is done here: the scope that shows the tool (WebsiteServer::SCOPES),
 * the limits, the fields it does not have, the website being open now, faults, and one line in the log.
 */
abstract class WebsiteTool extends Tool
{
    /** What a website may be for a tool to run in it. Its admin takes no platform staff while it is paused either. */
    private const array OPEN = ['provisioning', 'active'];

    /** The language of a sentence for a person who chose none. */
    private const string LANGUAGE = 'vi';

    /**
     * The most characters of the list in an answer: an application refuses an answer it finds too long, and could
     * then not get past it, the place to go on from being inside. A little is left for the fields around the list.
     */
    protected const int LIST = 22_000;

    /**
     * The rules of every field the tool takes; a field that is not here is refused, and so is an empty text
     * whatever the rules say: they skip one, and it would be searched for as it stands. No value is null, or
     * the field left out.
     *
     * @return array<string, list<mixed>>
     */
    abstract protected function rules(): array;

    /**
     * Runs inside the website's context, which is closed again before the answer leaves.
     *
     * @param  array<string, mixed>  $input  only fields of rules(), valid
     * @return non-empty-array<string, mixed>
     *
     * @throws ToolRefused
     */
    abstract protected function answer(Connection $connection, array $input): array;

    /**
     * How many items of the answer came out how, for the log.
     *
     * @param  array<string, mixed>  $answer
     * @return array<string, int>
     */
    protected function counts(array $answer): array
    {
        return [];
    }

    /** Listed, and found when called, only for a connection that holds the tool's scope. */
    final public function shouldRegister(HttpRequest $http): bool
    {
        return in_array(WebsiteServer::SCOPES[$this->name()] ?? null, Connection::of($http)->scopes, true);
    }

    final public function handle(Request $request, HttpRequest $http, Tenancy $tenancy, CurrentSite $current, Entitlement $entitlement, CallLimits $limits, CallLog $log): Response|ResponseFactory
    {
        $started = hrtime(true);
        $website = Cast::string($http->route('ulid'));
        $connection = null;
        $language = self::LANGUAGE;
        $outcome = 'ok';
        $counts = [];

        try {
            $connection = Connection::of($http);
            // now, while no website is set: for a person who chose none it would read the website's languages
            $language = $connection->person->preferredLocale() ?? self::LANGUAGE;
            $limits->take($connection);
            $input = $this->input($request);
            $answer = $tenancy->enter($connection->siteId(), function () use ($entitlement, $connection, $input): array {
                if (! in_array($entitlement->siteStatus(), self::OPEN, true)) {
                    throw new ToolRefused(ToolProblem::WebsiteClosed);
                }

                return $this->answer($connection, $input);
            });
            $response = Response::structured($answer);
            $counts = $this->counts($answer);
        } catch (Throwable $thrown) {
            // a fault before the work began leaves the website set
            $current->clear();
            $refused = $thrown instanceof ToolRefused ? $thrown : new ToolRefused(ToolProblem::Fault);
            if ($refused !== $thrown) {
                // the class and place of the fault only: its own message may carry values
                report(new ImportFault($thrown, ['tool' => $this->name(), 'connection' => $connection?->grant->ulid, 'website' => $website]));
            }
            $outcome = $refused->problem->value;
            $response = $refused->response($language);
        }
        $log->write($this->name(), $connection, $website, $outcome, $counts, intdiv(hrtime(true) - $started, 1_000_000));

        return $response;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ToolRefused naming the fields the tool does not have, else those that are not valid
     */
    private function input(Request $request): array
    {
        $rules = $this->rules();
        $unknown = array_keys(array_diff_key($request->all(), $rules));
        if ($unknown !== []) {
            throw ToolRefused::fields(array_map(static fn (int|string $field): string => (string) OldText::clean((string) $field, 40), array_slice($unknown, 0, 5)));
        }

        $input = [];
        $wrong = array_keys(array_filter($request->all(), static fn (mixed $value): bool => is_string($value) && trim($value) === ''));
        try {
            $input = $request->validate($rules);
        } catch (ValidationException $invalid) {
            array_push($wrong, ...array_keys($invalid->errors()));
        }

        return $wrong === [] ? $input : throw ToolRefused::fields(array_values(array_unique(array_map(strval(...), $wrong))));
    }

    /**
     * The first of $rows, as many as an answer has room for; always one at least.
     *
     * @template TRow of array<string, mixed>
     *
     * @param  list<TRow>  $rows
     * @return list<TRow>
     */
    final protected function fitting(array $rows): array
    {
        $length = 0;
        foreach ($rows as $place => $row) {
            $length += mb_strlen(json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'UTF-8') + 1;
            if ($length > self::LIST && $place > 0) {
                return array_slice($rows, 0, $place);
            }
        }

        return $rows;
    }
}
