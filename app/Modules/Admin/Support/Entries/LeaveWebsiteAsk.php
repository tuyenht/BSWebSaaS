<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Entries;

use Illuminate\Support\Js;

/**
 * «Gỡ khỏi website?» for a post in a section the website's plan does not give: once off, this plan cannot put it
 * back, so it is asked first, in the list and in the editor.
 */
final class LeaveWebsiteAsk
{
    /** The question as a browser expression: a promise of true when the member goes on ($section: the section's name). */
    public static function js(string $section): string
    {
        return '$bsConfirm('.Js::from([
            'icon' => 'warning',
            'title' => __('entries.ro_off_title'),
            'text' => __('entries.ro_off_text', ['section' => $section]),
            'confirm' => __('entries.ro_off_ok'),
            'cancel' => __('entries.ro_off_keep'),
        ]).')';
    }
}
