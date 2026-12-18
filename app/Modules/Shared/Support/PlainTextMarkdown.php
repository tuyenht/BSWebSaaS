<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

use Illuminate\Mail\Markdown;
use Illuminate\Support\HtmlString;

/**
 * The mail renderer with a plain-text part free of Markdown marks (MailPlainText). Only the text part
 * differs from the framework's: the HTML part is rendered by the parent, unchanged.
 */
final class PlainTextMarkdown extends Markdown
{
    /**
     * @param  string  $view
     * @param  array<array-key, mixed>  $data
     */
    #[\Override]
    public function renderText($view, array $data = [])
    {
        return new HtmlString(MailPlainText::fromMarkdown((string) parent::renderText($view, $data)));
    }
}
