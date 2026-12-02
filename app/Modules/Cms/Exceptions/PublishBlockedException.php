<?php

declare(strict_types=1);

namespace App\Modules\Cms\Exceptions;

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
     * Refuse when the languages that would be live (PublishChecklist::bodiesOf: those live already and
     * $going, every one when null), with $change's bodies in their place when it is the change being
     * put live, hold an error.
     *
     * @param  list<string>|null  $going
     *
     * @throws self
     */
    public static function guard(Entry $entry, ?EntryDraft $change = null, ?array $going = null): void
    {
        if (! PublishChecklist::enforced()) {
            return;
        }
        $errors = app(PublishChecklist::class)->errors(PublishChecklist::bodiesOf($entry, $change, $going));
        if ($errors !== []) {
            throw new self($errors);
        }
    }
}
