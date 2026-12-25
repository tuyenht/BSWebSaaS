<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

use App\Modules\Import\Actions\ImportEntryDrafts;
use App\Modules\Import\Support\OldHtmlLimit;
use App\Modules\Import\WordPress\SourceHost;
use App\Modules\Import\WordPress\WpHtml;
use App\Modules\Import\WordPress\WpItem;

/**
 * The text of an old item as the tools take it, and the hash it is known by: import_drafts keeps that hash with the
 * draft and compare_texts holds it against the text of a later day, so both have to get it here. `notRead`: the
 * text passes a limit of OldHtml; `html` is empty then, and the hash is that of an empty text. `isEmpty`: the old
 * website gives no word and no picture of it, as for a page its theme's code makes: there is nothing to copy or compare.
 */
final readonly class OldItemText
{
    private function __construct(public string $html, public string $hash, public ?OldHtmlLimit $notRead, public bool $isEmpty) {}

    public static function of(WpItem $old, SourceHost $host): self
    {
        $read = WpHtml::of($old->html, [$host->name]);

        return new self($read->html, ImportEntryDrafts::hashOf($old->title, $read->html, $old->excerpt, $old->seoDescription), $read->notRead, $read->isEmpty);
    }
}
