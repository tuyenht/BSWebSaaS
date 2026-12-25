<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Server\Tools;

use App\Modules\Import\Exceptions\ImportFault;
use App\Modules\Mcp\Enums\ToolProblem;
use App\Modules\Mcp\Exceptions\ToolRefused;
use App\Modules\Mcp\Server\WebsiteServer;
use App\Modules\Mcp\Support\CallLimits;
use App\Modules\Mcp\Support\CallLog;
use App\Modules\Mcp\Support\CallNotes;
use App\Modules\Mcp\Support\Connection;
use App\Modules\Mcp\Support\OldText;
use App\Modules\Mcp\Support\OpenWebsite;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Throwable;

/**
 * A tool that works in the one website of the connection that calls it. The person, the website and the scopes
 * come from the Connection on the request and from nowhere else. A tool names its fields (rules()) and does its
 * work (run()); everything around that is done here: the scope that shows the tool (WebsiteServer::SCOPES), the
 * limits, the fields it does not have, faults, and one line in the log. That the website is open is checked each
 * time its context is entered (OpenWebsite).
 */
abstract class WebsiteTool extends Tool
{
    /** The language of a sentence for a person who chose none. */
    protected const string LANGUAGE = 'vi';

    /**
     * The rules of every field the tool takes; a field that is not here is refused, and so is an empty text
     * whatever the rules say: they skip one, and it would be searched for as it stands. No value is null, or
     * the field left out.
     *
     * @return array<string, list<mixed>>
     */
    abstract protected function rules(): array;

    /**
     * The work of the tool. It begins outside any website context; what it reads or looks up in the website it
     * does through $website, and nothing may be waited for from outside while that is open.
     *
     * @param  array<string, mixed>  $input  only fields of rules(), valid
     * @return non-empty-array<string, mixed>
     *
     * @throws ToolRefused
     */
    abstract protected function run(Connection $connection, array $input, OpenWebsite $website, CallNotes $notes): array;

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

    final public function handle(Request $request, HttpRequest $http, OpenWebsite $open, CurrentSite $current, CallLimits $limits, CallLog $log): Response|ResponseFactory
    {
        $started = hrtime(true);
        $website = Cast::string($http->route('ulid'));
        $connection = null;
        $language = self::LANGUAGE;
        $outcome = 'ok';
        $counts = [];
        $notes = new CallNotes;

        try {
            $connection = Connection::of($http);
            // now, while no website is set: for a person who chose none it would read the website's languages
            $language = $connection->person->preferredLocale() ?? self::LANGUAGE;
            $limits->take($connection);
            $input = $this->input($request);
            $answer = $this->run($connection, $input, $open, $notes);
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
        $log->write($this->name(), $connection, $website, $outcome, $counts, intdiv(hrtime(true) - $started, 1_000_000), $notes);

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
}
