<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Entries;

use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Js;

/**
 * «Gỡ khỏi website?» for posts in a section the website's plan does not give: once off, this plan cannot put them
 * back, so it is asked first, in the list (one row or the ticked ones) and in the editor. $offer: the
 * member is asked to take a higher plan (UpgradeInvitation::asksMember(), asked once by the screen).
 */
final class LeaveWebsiteAsk
{
    /** The question as a browser expression: a promise of true when the member goes on ($section: the section's name). */
    public static function js(string $section, bool $offer): string
    {
        $ask = self::ask($section, $offer);

        return '$bsConfirm('.Js::from(['icon' => $ask['icon'], 'title' => $ask['title'], 'text' => $ask['text'], 'confirm' => $ask['ok'], 'cancel' => $ask['cancel']]).')';
    }

    /** What going off the website means here, for a dialog of its own (a workflow move that asks for a reason). */
    public static function text(string $section, bool $offer): string
    {
        return UpgradeInvitation::words('entries.ro_off_text', $offer, ['section' => $section]);
    }

    /** @return array{title: string, text: string, ok: string, icon: string, cancel: string} */
    public static function ask(string $section, bool $offer, int $posts = 1): array
    {
        return [
            'title' => Cast::string($posts === 1 ? __('entries.ro_off_title') : __('entries.ro_off_bulk_title', ['count' => $posts])),
            'text' => $posts === 1 ? self::text($section, $offer) : UpgradeInvitation::words('entries.ro_off_bulk_text', $offer, ['section' => $section]),
            'ok' => Cast::string(__('entries.ro_off_ok')),
            'icon' => 'warning',
            'cancel' => Cast::string(__('entries.ro_off_keep')),
        ];
    }
}
