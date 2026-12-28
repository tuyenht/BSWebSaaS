<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Enums;

/**
 * Why a tool refused a whole call: the word the application reads, and what it should do about it. Every reason
 * an old website could not be read for (WpReadProblem) is here under the same word.
 */
enum ToolProblem: string
{
    case Busy = 'busy';
    case FieldsInvalid = 'fields_invalid';
    case WebsiteClosed = 'website_closed';
    case Fault = 'fault';
    case Forbidden = 'forbidden';
    case SourceHostInvalid = 'source_host_invalid';
    case SourceIsThisWebsite = 'source_is_this_website';
    case SourceMoved = 'source_moved';

    /** It moved to a place that is not named, for it cannot be read in place of this one. */
    case SourceMovedAway = 'source_moved_away';
    case OldSiteUnreachable = 'old_site_unreachable';
    case OldSiteRefused = 'old_site_refused';
    case OldSiteBusy = 'old_site_busy';
    case AnswerUnreadable = 'answer_unreadable';
    case AnswerTooBig = 'answer_too_big';
    case OutOfTime = 'out_of_time';
    case OldItemGone = 'old_item_gone';

    /** The old website shows the item, but its text there holds no word and no picture. */
    case NoOldText = 'no_old_text';

    /** The word in the answer. */
    public function code(): string
    {
        return $this === self::SourceMovedAway ? self::SourceMoved->value : $this->value;
    }

    /** For the model, in English. Each may hold the same :words as the sentence for the person (mcp.tool.*). */
    public function next(): string
    {
        return match ($this) {
            self::Busy => 'wait :seconds seconds, then send the same call again.',
            self::FieldsInvalid => 'correct these fields, or leave out those without a value, and call again. Leave cursor out to start from the first page.',
            self::WebsiteClosed, self::Forbidden, self::SourceMovedAway => 'stop and tell the person.',
            self::Fault => 'send the same call again later; after three times, stop and tell the person.',
            self::SourceHostInvalid => 'ask the person for the address of the old website; send only its host name, such as www.example.com, without https://, port or path.',
            self::SourceIsThisWebsite => 'ask the person for the address of the old website; a website that runs here cannot be read as one.',
            self::SourceMoved => 'tell the person this name and ask whether it is their old website; call again with it as source_host only after they say yes.',
            self::OldSiteUnreachable, self::OutOfTime => 'send the same call again after a minute; after three times, stop and tell the person.',
            self::OldSiteRefused => 'stop and tell the person: either that website does not run on WordPress, and then these tools cannot read it, or whoever looks after it has to open its public WordPress REST API to visitors.',
            self::OldSiteBusy => 'wait some minutes, then send the same call again; after three times, stop and tell the person.',
            self::AnswerUnreadable, self::AnswerTooBig => 'do not send the same call again; go on with other items and tell the person which one was left out.',
            self::OldItemGone => 'check old_id and type with list_old_items; if they are right, tell the person.',
            self::NoOldText => 'read what visitors see on the page, show it to the person, then send it as html for the same old_id. html "" makes an empty page on purpose, such as one that only stands above others.',
        };
    }
}
