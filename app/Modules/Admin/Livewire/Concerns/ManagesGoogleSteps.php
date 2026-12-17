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
 */
trait ManagesGoogleSteps
{
    /** «Đánh dấu đã xong» / «Bỏ đánh dấu» on the sitemap or the see-on-Google task. */
    #[Authorize('settings.manage')]
    public function markGoogleStep(string $step, bool $done): void
    {
        abort_unless(in_array($step, GoogleSteps::MARKABLE, true), 404);
        app(GoogleSteps::class)->mark($step, $done);
    }

    /** «Ẩn danh sách này»: only once the three main tasks are done (the button shows only then). */
    #[Authorize('settings.manage')]
    public function hideGoogleSteps(): void
    {
        $steps = app(GoogleSteps::class);
        if (($steps->read()['all'] ?? false) !== true) {
            return;
        }
        $steps->putAway(true);
        $this->googleStepsHidden();
    }

    /** «Hiện lại “Đưa website lên Google”» (or «Hoàn tác» right after putting it away). */
    #[Authorize('settings.manage')]
    public function showGoogleSteps(): void
    {
        app(GoogleSteps::class)->putAway(false);
        $this->googleStepsShown();
    }

    /** «Thử lại» when the list could not be read: the next render reads it again. */
    #[Authorize('settings.manage')]
    public function retryGoogleSteps(): void {}

    /** «Sao chép» on the sitemap address: the browser copied it ($ok), or the address to copy by hand. */
    #[Authorize('settings.manage')]
    public function sitemapCopied(bool $ok): void
    {
        if ($ok) {
            $this->googleStepsSay(Cast::string(__('admin.gsteps.copied')), 'success');

            return;
        }
        $domain = app(GoogleSteps::class)->read()['domain'] ?? null;
        $this->googleStepsSay(Cast::string(__('admin.gsteps.copy_failed', ['url' => $domain !== null ? self::sitemapUrl($domain) : ''])), 'error');
    }

    /** The sitemap address of a website's primary domain. */
    public static function sitemapUrl(string $domain): string
    {
        return 'https://'.$domain.'/sitemap.xml';
    }

    /** Say $message in the screen's toast. */
    abstract protected function googleStepsSay(string $message, string $tone): void;

    /** The list was put away: what the screen says or does then (nothing by default). */
    protected function googleStepsHidden(): void {}

    /** The list came back: what the screen does then (nothing by default). */
    protected function googleStepsShown(): void {}
}
