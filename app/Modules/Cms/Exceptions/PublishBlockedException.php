<?php

declare(strict_types=1);

namespace App\Modules\Cms\Exceptions;

use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Queries\PublishChecklist;
use App\Modules\Shared\Support\Cast;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * A page or post cannot go live (now, at a scheduled time, sent for review or approved) while its blocks
 * still hold an error of «Kiểm tra trước khi đăng» (PublishChecklist): a template's sample text or a
 * placeholder not replaced, a form, a category or a shared block that is gone. Saving it as a draft is
 * never refused. A refusal of the request (403 when nothing catches it), carrying the sentence a member
 * reads and the errors themselves for a screen that lists them.
 *
 * @phpstan-import-type Item from PublishChecklist
 */
final class PublishBlockedException extends AuthorizationException
{
    /** @param  list<Item>  $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(Cast::string(__('entries.pf.refused', ['n' => count($errors), 'first' => $errors[0]['text'] ?? ''])));
    }

    /**
     * Refuse when a language the action puts live, or one $change (the change being put live) writes,
     * holds an error. PublishChecklist::bodiesOf says which languages are read for $going and $keepsLive.
     *
     * @param  list<string>|null  $going
     *
     * @throws self
     */
    public static function guard(Entry $entry, ?EntryDraft $change = null, ?array $going = null, ?bool $keepsLive = null): void
    {
        if (! PublishChecklist::enforced()) {
            return;
        }
        self::refuseErrorsOf(PublishChecklist::bodiesOf($entry, $change, $going, $keepsLive));
    }

    /**
     * Refuse when $blocks, about to be written straight onto the website as $entry's version in $locale,
     * hold an error. A page that is not live is never refused.
     *
     * @param  array<array-key, mixed>  $blocks
     *
     * @throws self
     */
    public static function guardLive(Entry $entry, string $locale, array $blocks): void
    {
        if ($entry->status === EntryStatus::Published->value) {
            self::guardWritten($locale, $blocks);
        }
    }

    /**
     * Refuse when $blocks, about to be written onto the website in $locale, hold an error. The other
     * languages are not written, so they are not judged.
     *
     * @param  array<array-key, mixed>  $blocks
     *
     * @throws self
     */
    public static function guardWritten(string $locale, array $blocks): void
    {
        if (! PublishChecklist::enforced()) {
            return;
        }
        self::refuseErrorsOf([$locale => PublishChecklist::blocksIn(['blocks' => $blocks])]);
    }

    /**
     * Refuse when a shared block about to be published holds an error in one of its languages: all of
     * them go live, and visitors read it on every page it is placed on.
     *
     * @throws self
     */
    public static function guardShared(ContentBlock $block): void
    {
        if (! PublishChecklist::enforced()) {
            return;
        }
        $bodies = [];
        foreach ($block->translations()->orderBy('id')->get(['id', 'content_block_id', 'locale', 'body']) as $translation) {
            $bodies[$translation->locale] = PublishChecklist::blocksIn($translation->body);
        }
        self::refuseErrorsOf($bodies);
    }

    /**
     * How many errors, then the first ones, for a screen with no «Trình dựng» to open (shared blocks).
     */
    public function summary(): string
    {
        return Cast::string(__('entries.pf.dlg_title')).'. '.Cast::string(__('entries.pf.dlg_text', ['n' => count($this->errors)])).' '.($this->errors[0]['text'] ?? '');
    }

    /** @param  array<string, list<array<array-key, mixed>>>  $bodies */
    private static function refuseErrorsOf(array $bodies): void
    {
        $errors = app(PublishChecklist::class)->errors($bodies);
        if ($errors !== []) {
            throw new self($errors);
        }
    }
}
