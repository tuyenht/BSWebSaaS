<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support;

use App\Modules\Storefront\Http\Middleware\StorefrontSession;
use App\Modules\Theme\Rendering\PageRenderer;
use Symfony\Component\HttpFoundation\Response;

/**
 * The "wait a moment" page of a visitor who searches too fast (the search page and a news list's own box):
 * the site's header and footer around one plain sentence and the way back, a 429 that nothing keeps.
 */
final readonly class SearchBusyPage
{
    public function __construct(private PageRenderer $renderer) {}

    /** @param array<string, mixed> $chrome the page chrome (PageChrome) */
    public function respond(array $chrome, string $back, int $wait): Response
    {
        $extra = $chrome;
        $extra['hreflang'] = [];
        $extra['robots'] = 'noindex';
        $extra['notice'] = [
            'icon' => 'pause',
            'code' => null,
            'heading' => __('storefront.search.busy_heading'),
            'text' => __('storefront.search.busy_text'),
            'actions' => [['href' => $back, 'icon' => null, 'kind' => null, 'label' => __('storefront.search.busy_back')]],
        ];
        $response = response($this->renderer->renderNotice(__('storefront.search.busy_heading'), $extra), 429);
        $response->headers->set('Retry-After', (string) max(1, $wait));
        $response->headers->set('Cache-Control', StorefrontSession::PRIVATE);

        return $response;
    }
}
