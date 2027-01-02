import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/css/admin-account.css', 'resources/css/admin-builder.css', 'resources/css/admin-website-look.css', 'resources/css/storefront.css', 'resources/css/sf-hero.css', 'resources/css/sf-slider.css', 'resources/css/sf-hero-side.css', 'resources/css/sf-about.css', 'resources/css/sf-cta.css', 'resources/css/sf-decor.css', 'resources/css/sf-cards.css', 'resources/css/sf-lists.css', 'resources/css/sf-catlist.css', 'resources/css/sf-blocks.css', 'resources/css/sf-columns.css', 'resources/css/sf-rail.css', 'resources/css/sf-prose.css', 'resources/css/sf-post.css', 'resources/css/sf-product.css', 'resources/css/sf-form.css', 'resources/css/sf-media.css', 'resources/css/sf-stats.css', 'resources/css/sf-floating.css', 'resources/css/sf-chat.css', 'resources/css/sf-404.css', 'resources/css/sf-search.css', 'resources/css/sf-consent.css', 'resources/css/sf-footer-links.css', 'resources/css/sf-frame.css', 'resources/css/sf-trial.css', 'resources/css/sf-rows.css', 'resources/css/sf-builder-bridge.css', 'resources/css/signup.css', 'resources/css/price-page.css', 'resources/js/app.js', 'resources/js/storefront.js', 'resources/js/sf-slider.js', 'resources/js/sf-hero-side.js', 'resources/js/sections.js', 'resources/js/sf-video.js', 'resources/js/sf-stats.js', 'resources/js/sf-bgvideo.js', 'resources/js/sf-gallery.js', 'resources/js/sf-tabs.js', 'resources/js/sf-branch-map.js', 'resources/js/sf-footer-rot.js', 'resources/js/sf-viewer.js', 'resources/js/sf-toc.js', 'resources/js/sf-post.js', 'resources/js/sf-turnstile.js', 'resources/js/sf-lead-form.js', 'resources/js/sf-map.js', 'resources/js/sf-view.js', 'resources/js/sf-legal.js', 'resources/js/sf-fc-copy.js', 'resources/js/sf-search-suggest.js', 'resources/js/sf-consent.js', 'resources/js/sf-ad-pixels.js', 'resources/js/sf-chat.js', 'resources/js/sf-builder-bridge.js', 'resources/js/sf-chrome-bridge.js', 'resources/js/signup.js', 'resources/js/price-page.js'],
            refresh: true,
        }),
        tailwindcss(),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
