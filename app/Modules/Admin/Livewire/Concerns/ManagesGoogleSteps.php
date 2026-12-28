<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\GoogleSteps;
use App\Modules\Shared\Support\Cast;
use Livewire\Attributes\Authorize;

/**
 * The actions of «Đưa website lên Google» (GoogleSteps, the shared partial
 * admin::partials.google-steps), for each screen that shows it. Only whoever runs the website's
 * settings sees the list, and every action checks settings.manage again. The host says the
 * outcome in its own toast (googleStepsSay).
 *
 * @phpstan-import-type GoogleList from GoogleSteps
 */
trait ManagesGoogleSteps
{
    /**
     * «Đánh dấu đã xong» / «Bỏ đánh dấu» on the tell-Google, the sitemap or the see-on-Google task. A
     * call for a task that does not show, or for the sitemap task while the sitemap is off (it has
     * neither button then), changes nothing. $shown is the address the page showed.
     */
    #[Authorize('settings.manage')]
    public function markGoogleStep(string $step, bool $done, ?string $shown = null): void
    {
        abort_unless(in_array($step, GoogleSteps::MARKABLE, true), 404);
        if ($step === 's' && ($this->googleStepsRead()['sitemap'] ?? false) !== true) {
            return;
        }
        if ($step === 'm') {
            $read = $this->googleStepsRead();
            if ($read === null || $read['state'] !== 'list' || $read['old'] === null) {
                return;
            }
        }
        app(GoogleSteps::class)->mark($step, $done, $shown);
    }

    /** «Ẩn danh sách này»: only once every main task is done (the button shows only then). */
    #[Authorize('settings.manage')]
    public function hideGoogleSteps(): void
    {
        if (($this->googleStepsRead()['all'] ?? false) !== true) {
            return;
        }
        app(GoogleSteps::class)->putAway(true);
        $this->googleStepsHidden();
        $this->googleStepsFocus('restore');
    }

    /** «Hiện lại “Đưa website lên Google”» (or «Hoàn tác» right after putting it away). */
    #[Authorize('settings.manage')]
    public function showGoogleSteps(): void
    {
        app(GoogleSteps::class)->putAway(false);
        $this->googleStepsShown();
        $this->googleStepsFocus('heading');
    }

    /** «Thử lại» when the list could not be read: the next render reads it again (the focus goes to its heading). */
    #[Authorize('settings.manage')]
    public function retryGoogleSteps(): void
    {
        $this->googleStepsFocus('heading');
    }

    /** «Sao chép» on the sitemap address: the browser copied it ($ok), or the address to copy by hand. */
    #[Authorize('settings.manage')]
    public function sitemapCopied(bool $ok): void
    {
        if ($ok) {
            $this->googleStepsSay(Cast::string(__('admin.gsteps.copied')), 'success');

            return;
        }
        $domain = $this->googleStepsRead()['domain'] ?? null;
        $this->googleStepsSay(Cast::string(__('admin.gsteps.copy_failed', ['url' => $domain !== null ? self::sitemapUrl($domain) : ''])), 'error');
    }

    /** The sitemap address of a website's primary domain. */
    public static function sitemapUrl(string $domain): string
    {
        return 'https://'.$domain.'/sitemap.xml';
    }

    /**
     * The list as this screen shows it (the settings page follows its draft switches), so the
     * actions check what the member sees.
     *
     * @return GoogleList|null
     */
    protected function googleStepsRead(): ?array
    {
        return app(GoogleSteps::class)->read();
    }

    /** Say $message in the screen's toast. */
    abstract protected function googleStepsSay(string $message, string $tone): void;

    /**
     * After an action removed the pressed button: move the focus to the list's heading
     * ('heading') or to what brings the list back ('restore').
     *
     * @param  'heading'|'restore'  $target
     */
    abstract protected function googleStepsFocus(string $target): void;

    /** The list was put away: what the screen says or does then (nothing by default). */
    protected function googleStepsHidden(): void {}

    /** The list came back: what the screen does then (nothing by default). */
    protected function googleStepsShown(): void {}
}
