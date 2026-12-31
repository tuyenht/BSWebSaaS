<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use RuntimeException;
use Throwable;

/**
 * A settings write refused for a reason the screen can say in plain words: `reason` is a short
 * code (image_invalid, choice_invalid, slot_invalid, section_invalid, busy, menu_gone (the phone menu's header setting no longer exists); for the block slots also
 * locale_invalid, blocks_invalid and blocks_too_many, whose plain-language text is the previous
 * exception's message); for the website's manner of writing note_invalid (entries.write_ai.voice_note_invalid),
 * note_too_long, notes_too_many, those of its source posts (posts_none, posts_too_many, post_gone, and post_short with
 * the post's title in `post`) and of learning from them (learning: one is under way; day_used), and the codes of
 * AiPostDrafts::siteRefusal() (off, site, plan); for «Bảo mật & Nâng cao» own_app (members are asked for the
 * authenticator app by someone whose own is off) and address_unknown (the admin limit switched on from a domain
 * that does not tell who asks), and of its two address lists, joined with what another tab saved since: many
 * (more than a list may hold) and changed_since (the admin limit would hold no address, not the saver's own, or leave out a row typed here);
 * `field` the slot or section it is about. busy: another save of the site's settings held the lock longer than the screen waits
 * (SettingsWrite) — nothing was written, and trying again later works.
 */
final class SettingsChangeRejected extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly string $field,
        ?Throwable $previous = null,
        public readonly string $post = '',
    ) {
        parent::__construct("{$reason}: {$field}", 0, $previous);
    }
}
