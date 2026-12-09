<?php

use App\Modules\Theme\Rendering\VideoFacades;

/*
 * VideoFacades carries the editor's video choices from the stored frame to the click-to-load façade:
 * the frame shape (the wrapper's modifier class) and the player options in the stored address, read
 * by a strict list. The player address is always rebuilt from the video id and those options, and a
 * video the editor set to play on its own carries its muted player for the script; nothing is loaded
 * from the video host by the page itself.
 */

/** @return array{html: string, videos: int} */
function videoFacadesOf(string $html): array
{
    return app(VideoFacades::class)->render($html);
}

/** The façade box's opening tag. */
function videoFacadeBox(string $html): string
{
    expect(preg_match('~<div class="sf-video[^"]*"[^>]*>~', $html, $m))->toBe(1, $html);

    return $m[0];
}

it('renders a stored 16:9 frame exactly as before the options existed', function (): void {
    $out = videoFacadesOf('<div class="video-embed"><iframe src="https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?rel=0" loading="lazy" allowfullscreen></iframe></div>');

    expect($out['videos'])->toBe(1)
        ->and(videoFacadeBox($out['html']))->toBe('<div class="sf-video sf-video--blank" data-sf-video data-src="https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?rel=0&amp;autoplay=1" data-title="'.e(__('storefront.video_frame_youtube')).'">')
        ->and($out['html'])->not->toContain('<iframe');
});

it('gives the façade the frame shape of the wrapper', function (string $class, string $box): void {
    $out = videoFacadesOf('<div class="'.$class.'"><iframe src="https://player.vimeo.com/video/123456789"></iframe></div>');

    expect($out['videos'])->toBe(1)
        ->and(videoFacadeBox($out['html']))->toStartWith('<div class="'.$box.'" ')
        ->and($out['html'])->not->toContain('<iframe')->not->toContain('video-embed');
})->with([
    '16:9' => ['video-embed', 'sf-video sf-video--blank'],
    '4:3' => ['video-embed video-embed--4x3', 'sf-video sf-video--blank sf-video--4x3'],
    '1:1' => ['video-embed video-embed--1x1', 'sf-video sf-video--blank sf-video--1x1'],
]);

it('carries loop and a hidden bar into the player, and nothing else of the stored address', function (): void {
    $out = videoFacadesOf('<div class="video-embed"><iframe src="https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?rel=0&amp;loop=1&amp;playlist=other&amp;controls=0&amp;origin=https://evil.test&amp;enablejsapi=1&amp;cc_load_policy=1"></iframe></div>');
    $box = videoFacadeBox($out['html']);

    expect($box)->toContain('data-src="https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?rel=0&amp;autoplay=1&amp;loop=1&amp;playlist=SxwkhMy4Ywo&amp;controls=0"')
        ->not->toContain('evil.test')->not->toContain('enablejsapi')->not->toContain('cc_load_policy')->not->toContain('playlist=other')
        ->not->toContain('data-autoplay');
});

it('ignores option values other than 0 and 1', function (): void {
    $out = videoFacadesOf('<div class="video-embed"><iframe src="https://player.vimeo.com/video/123456789?autoplay=true&amp;muted=yes&amp;loop=2&amp;controls=off"></iframe></div>');

    expect(videoFacadeBox($out['html']))->toContain('data-src="https://player.vimeo.com/video/123456789?autoplay=1"')
        ->not->toContain('data-autoplay');
});

it('hands a video set to play on its own its muted player, still loading nothing itself', function (string $frame, string $muted): void {
    $out = videoFacadesOf('<p>Trước</p>'.$frame);
    $box = videoFacadeBox($out['html']);

    expect($box)->toContain('data-autoplay="'.$muted.'"')
        // a press is the visitor's own gesture: that player keeps its sound
        ->and(preg_match('~data-src="[^"]*mute~', $box))->toBe(0)
        ->and($out['html'])->not->toContain('<iframe')
        // the host's address only waits in data attributes and the fallback link: no src, no poster from it
        ->and(preg_match('~\ssrc="https://(?:www\.youtube|player\.vimeo|i\.ytimg)~', $out['html']))->toBe(0);
})->with([
    'youtube' => ['<div class="video-embed video-embed--4x3"><iframe src="https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?rel=0&amp;autoplay=1&amp;mute=1&amp;loop=1&amp;playlist=SxwkhMy4Ywo"></iframe></div>',
        'https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?rel=0&amp;autoplay=1&amp;mute=1&amp;loop=1&amp;playlist=SxwkhMy4Ywo'],
    'vimeo, a bare frame' => ['<iframe src="https://player.vimeo.com/video/123456789?autoplay=1&amp;muted=1&amp;controls=0"></iframe>',
        // stored with a hidden bar: one that starts on its own keeps it
        'https://player.vimeo.com/video/123456789?autoplay=1&amp;muted=1'],
]);

it('leaves a wrapper with a class off the list to the bare-frame path', function (): void {
    $out = videoFacadesOf('<div class="video-embed video-embed--21x9"><iframe src="https://www.youtube.com/embed/SxwkhMy4Ywo"></iframe></div>');

    expect($out['videos'])->toBe(1)
        ->and(videoFacadeBox($out['html']))->toStartWith('<div class="sf-video sf-video--blank" ')
        ->and($out['html'])->not->toContain('<iframe');
});
