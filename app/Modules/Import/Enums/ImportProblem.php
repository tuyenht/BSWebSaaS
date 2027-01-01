<?php

declare(strict_types=1);

namespace App\Modules\Import\Enums;

/**
 * Why an item was not written, as a caller that is a program acts on it; the sentence beside it is for the
 * person. An item written has none, every other item exactly one. The values are part of the answer
 * other programs read: add one, never rename one.
 */
enum ImportProblem: string
{
    /** Imported before, or not needed because a live page of this website answers there. */
    case AlreadyHere = 'already_here';

    /** Imported before, and the old website says something else now; what is here is kept. */
    case SourceChanged = 'source_changed';

    /** What it became, or what it would be added to, is in the Trash here. */
    case DraftInTrash = 'draft_in_trash';

    /** What it became, or what it would be added to, was deleted here. */
    case DraftDeleted = 'draft_deleted';

    /** Its parent page was not imported, or is no longer a page here. */
    case ParentMissing = 'parent_missing';

    /** The item it is another language of was not imported. */
    case TranslationMissing = 'translation_missing';

    /** The page or post already has a text in this language that is not this item's: a person decides which one stays. */
    case LanguageMismatch = 'language_mismatch';

    /** The website does not have this language, or has it switched off. */
    case LanguageOff = 'language_off';

    /** The page or post is, or was, on the website, or waits for review: no language is added by an import. */
    case EntryLive = 'entry_live';

    /** The text holds codes of the old page builder. */
    case LeftoverCodes = 'leftover_codes';

    /** The post's category is missing or is not one of this website's. */
    case CategoryInvalid = 'category_invalid';

    /** Pictures of its text, or its cover, are not in the library here yet. */
    case PicturesMissing = 'pictures_missing';

    /** Something in the item itself is not right; the sentence says what. */
    case FieldsInvalid = 'fields_invalid';

    /** The website's plan has no room for it, or does not give the section it would go into. */
    case PlanFull = 'plan_full';

    /** The library file it became, or the very same file, is in the Trash here. */
    case FileInTrash = 'file_in_trash';

    /** The file is not a picture of a type the library takes. */
    case TypeRefused = 'type_refused';

    /** The file is larger than the library takes. */
    case TooLarge = 'too_large';

    /** The old website no longer has this file. */
    case NotFound = 'not_found';

    /** The file could not be downloaded; it may work later. */
    case FetchFailed = 'fetch_failed';

    /** The website has no room for more files. */
    case StorageFull = 'storage_full';

    /** The member may not write this here. */
    case Forbidden = 'forbidden';

    /** The website was closed, so nothing more is written. */
    case WebsiteClosed = 'website_closed';

    /**
     * The import stopped before this item's turn. The same call goes on from here, with pictures only while
     * the report's `goesOn` is true.
     */
    case NotReached = 'not_reached';

    /** The database connection dropped while this item, or one before it in the same call, was written. */
    case ConnectionLost = 'connection_lost';

    /** A problem on our side, logged, or a category that was still being moved; the same call may work later. */
    case Fault = 'fault';
}
