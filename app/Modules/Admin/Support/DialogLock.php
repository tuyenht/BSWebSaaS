<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

/**
 * How a dialog lets the page behind it scroll again: the part of its Alpine data the shared dialogs
 * (<x-bs-admin::modal>, <x-bs-admin::confirm-dialog>) have in common. Only once no `[data-bs-modal]` on the
 * page has a true `open`, so a dialog closed over another one, or replaced by one, leaves the page locked;
 * also when the host takes a dialog out of the page while it is open.
 */
final class DialogLock
{
    /**
     * Printed on every dialog, so it is short; backticks, as a quote in an attribute costs five more bytes.
     */
    public const string RELEASE = 'unlock() { requestAnimationFrame(() => { if (! [...document.querySelectorAll(`[data-bs-modal]`)].some((m) => Alpine.$data(m).open)) { document.body.style.overflow = ``; } }); },'
        .' destroy() { if (this.open) { this.unlock(); } }';
}
