<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Server\Tools;

use App\Modules\Import\Support\ImportedItems;
use App\Modules\Import\Support\ImportTargets;
use App\Modules\Mcp\Support\AnswerLength;
use App\Modules\Mcp\Support\CallLimits;
use App\Modules\Mcp\Support\Connection;
use App\Modules\Mcp\Support\OldText;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/** What old items can become on this website, what the person may add there, and the room its plan leaves. */
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
final class GetWebsite extends OwnWebsiteTool
{
    #[\Override]
    protected string $name = 'get_website';

    #[\Override]
    protected string $title = 'This website';

    #[\Override]
    protected string $description = 'This website: name, host names, languages, post categories (200 at most, fewer when their names are long; more = there are others), what this person may add now (may; nothing while the website is still being set up), the room the plan leaves (room; null = no limit) and the limits of these tools. Call it first.';

    /** The most characters given of the website's name, which its own members write. */
    private const int NAME = 200;

    public function __construct(private readonly ImportTargets $targets) {}

    #[\Override]
    protected function rules(): array
    {
        return [];
    }

    #[\Override]
    protected function answer(Connection $connection, array $input): array
    {
        $targets = $this->targets->for($connection->person);
        $answer = [
            ...$targets,
            'name' => OldText::clean($targets['name'], self::NAME),
            'categories' => [],
            'limits' => [
                'calls_a_minute_per_person' => CallLimits::PER_PERSON,
                'calls_a_minute_per_website' => CallLimits::PER_WEBSITE,
                'imported_items_a_page' => ImportedItems::PER_PAGE,
            ],
        ];
        $answer['categories'] = AnswerLength::fitting($targets['categories'], $answer);
        $answer['more'] = $targets['more'] || count($answer['categories']) < count($targets['categories']);

        return $answer;
    }
}
