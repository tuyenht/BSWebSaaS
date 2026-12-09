<?php

use App\Modules\Shared\Support\VideoEmbed;

/*
 * VideoEmbed::html — every common youtube/vimeo URL shape becomes the ONE canonical
 * responsive embed (.video-embed wrapper, youtube-nocookie, lazy, autoplay⇒muted);
 * anything else returns null so the dialog can show a friendly error.
 */

it('embeds every common youtube url shape via the nocookie domain', function (string $url): void {
    $html = VideoEmbed::html($url);

    expect($html)->not->toBeNull()
        ->and($html)->toContain('class="video-embed"')
        ->and($html)->toContain('https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?rel=0')
        ->and($html)->toContain('loading="lazy"')
        ->and($html)->toContain('allowfullscreen');
})->with([
    'https://www.youtube.com/watch?v=SxwkhMy4Ywo',
    'https://youtu.be/SxwkhMy4Ywo',
    'https://www.youtube.com/shorts/SxwkhMy4Ywo',
    'https://www.youtube.com/embed/SxwkhMy4Ywo',
    'https://m.youtube.com/watch?v=SxwkhMy4Ywo&t=42s',
]);

it('pairs autoplay with mute — browsers block audible autoplay', function (): void {
    // & is entity-encoded inside the src attribute (e()) — correct HTML.
    expect(VideoEmbed::html('https://www.youtube.com/watch?v=SxwkhMy4Ywo', autoplay: true))
        ->toContain('autoplay=1&amp;mute=1');

    expect(VideoEmbed::html('https://vimeo.com/123456789', autoplay: true))
        ->toContain('autoplay=1&amp;muted=1');
});

it('embeds vimeo urls through the player domain', function (): void {
    expect(VideoEmbed::html('https://vimeo.com/123456789'))
        ->toContain('https://player.vimeo.com/video/123456789');

    expect(VideoEmbed::html('https://player.vimeo.com/video/123456789'))
        ->toContain('https://player.vimeo.com/video/123456789');
});

it('rejects anything that is not a recognizable youtube/vimeo url', function (string $url): void {
    expect(VideoEmbed::html($url))->toBeNull();
})->with([
    'https://evil.example.com/embed/xxx',
    'https://www.youtube.com/',            // no video id
    'javascript:alert(1)',
    'not-a-url',
    'https://vimeo.com/about',             // non-numeric path
]);

it('gives the click-to-play player and the video page of a youtube url, through nocookie', function (string $url): void {
    expect(VideoEmbed::player($url))->toBe([
        'provider' => 'youtube',
        'src' => 'https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?rel=0&autoplay=1',
        'watch' => 'https://www.youtube.com/watch?v=SxwkhMy4Ywo',
    ]);
})->with([
    'https://www.youtube.com/watch?v=SxwkhMy4Ywo',
    'https://youtu.be/SxwkhMy4Ywo',
    'https://www.youtube.com/embed/SxwkhMy4Ywo?rel=0',
    'https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?rel=0&autoplay=1&mute=1',
    'https://www.youtube.com/watch?v=SxwkhMy4Ywo&t=abc',   // not whole seconds: ignored
    'https://www.youtube.com/embed/SxwkhMy4Ywo?start=0',
]);

it('keeps the second a youtube video starts at', function (string $url): void {
    expect(VideoEmbed::player($url))->toBe([
        'provider' => 'youtube',
        'src' => 'https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?rel=0&autoplay=1&start=42',
        'watch' => 'https://www.youtube.com/watch?v=SxwkhMy4Ywo&t=42s',
    ]);
})->with([
    '  https://m.youtube.com/watch?v=SxwkhMy4Ywo&t=42s  ',
    'https://www.youtube.com/embed/SxwkhMy4Ywo?start=42',
]);

it('keeps the private hash an unlisted vimeo video needs, and drops one of the wrong shape', function (): void {
    $player = ['provider' => 'vimeo', 'src' => 'https://player.vimeo.com/video/123456789?autoplay=1&h=abc123def0', 'watch' => 'https://vimeo.com/123456789/abc123def0'];

    expect(VideoEmbed::player('https://vimeo.com/123456789/abc123def0'))->toBe($player)
        ->and(VideoEmbed::player('https://player.vimeo.com/video/123456789?h=abc123def0'))->toBe($player)
        ->and(VideoEmbed::player('https://player.vimeo.com/video/123456789?h="><x'))->toBe([
            'provider' => 'vimeo', 'src' => 'https://player.vimeo.com/video/123456789?autoplay=1', 'watch' => 'https://vimeo.com/123456789',
        ]);
});

it('gives the click-to-play player and the video page of a vimeo url', function (string $url): void {
    expect(VideoEmbed::player($url))->toBe([
        'provider' => 'vimeo',
        'src' => 'https://player.vimeo.com/video/123456789?autoplay=1',
        'watch' => 'https://vimeo.com/123456789',
    ]);
})->with(['https://vimeo.com/123456789', 'https://player.vimeo.com/video/123456789?autoplay=1&muted=1']);

it('gives no player for an address it does not recognise', function (string $url): void {
    expect(VideoEmbed::player($url))->toBeNull();
})->with(['', 'https://evil.example.com/embed/xxx', 'https://www.youtube.com/', 'javascript:alert(1)', '//www.youtube.com/embed/SxwkhMy4Ywo']);

it('puts the editor\'s player options in the youtube address, looping through its own playlist', function (): void {
    expect(VideoEmbed::html('https://youtu.be/SxwkhMy4Ywo', loop: true))
        ->toContain('src="https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?rel=0&amp;loop=1&amp;playlist=SxwkhMy4Ywo"')
        ->and(VideoEmbed::html('https://youtu.be/SxwkhMy4Ywo', controls: false))
        ->toContain('src="https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?rel=0&amp;controls=0"')
        ->and(VideoEmbed::html('https://youtu.be/SxwkhMy4Ywo', autoplay: true, loop: true, controls: false))
        ->toContain('src="https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?rel=0&amp;autoplay=1&amp;mute=1&amp;loop=1&amp;playlist=SxwkhMy4Ywo"');
});

it('puts the editor\'s player options in the vimeo address', function (): void {
    expect(VideoEmbed::html('https://vimeo.com/123456789', loop: true))
        ->toContain('src="https://player.vimeo.com/video/123456789?loop=1"')
        ->and(VideoEmbed::html('https://vimeo.com/123456789', controls: false))
        ->toContain('src="https://player.vimeo.com/video/123456789?controls=0"')
        ->and(VideoEmbed::html('https://vimeo.com/123456789', autoplay: true, loop: true, controls: false))
        ->toContain('src="https://player.vimeo.com/video/123456789?autoplay=1&amp;muted=1&amp;loop=1"');
});

it('writes the frame shape as the wrapper\'s modifier class, none for 16:9', function (string $ratio, string $wrapper): void {
    expect(VideoEmbed::html('https://youtu.be/SxwkhMy4Ywo', ratio: $ratio))->toStartWith($wrapper.'<iframe ');
})->with([
    '16:9' => ['16/9', '<div class="video-embed">'],
    '4:3' => ['4/3', '<div class="video-embed video-embed--4x3">'],
    '1:1' => ['1/1', '<div class="video-embed video-embed--1x1">'],
    'unknown' => ['21/9', '<div class="video-embed">'],
]);

it('builds the same frame as before when no option is chosen', function (): void {
    expect(VideoEmbed::html('https://www.youtube.com/watch?v=SxwkhMy4Ywo'))
        ->toBe('<div class="video-embed"><iframe src="https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?rel=0" loading="lazy" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture" allowfullscreen></iframe></div>')
        ->and(VideoEmbed::html('https://vimeo.com/123456789'))
        ->toBe('<div class="video-embed"><iframe src="https://player.vimeo.com/video/123456789" loading="lazy" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture" allowfullscreen></iframe></div>');
});

it('names the host of an address it can play', function (): void {
    expect(VideoEmbed::provider(' https://youtu.be/SxwkhMy4Ywo '))->toBe('youtube')
        ->and(VideoEmbed::provider('https://vimeo.com/123456789'))->toBe('vimeo')
        ->and(VideoEmbed::provider('https://evil.example.com/embed/xxx'))->toBeNull()
        ->and(VideoEmbed::provider(''))->toBeNull();
});

it('reads only the listed player options, each only as 0 or 1', function (string $src, array $flags): void {
    expect(VideoEmbed::flags($src))->toBe($flags);
})->with([
    'none' => ['https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?rel=0', ['autoplay' => false, 'muted' => false, 'loop' => false, 'controls' => true]],
    'youtube all' => ['https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?rel=0&autoplay=1&mute=1&loop=1&playlist=SxwkhMy4Ywo&controls=0', ['autoplay' => true, 'muted' => true, 'loop' => true, 'controls' => false]],
    'vimeo muted' => ['https://player.vimeo.com/video/123456789?autoplay=1&muted=1', ['autoplay' => true, 'muted' => true, 'loop' => false, 'controls' => true]],
    'not 0 or 1' => ['https://www.youtube.com/embed/SxwkhMy4Ywo?autoplay=true&loop=yes&controls=false&mute=2', ['autoplay' => false, 'muted' => false, 'loop' => false, 'controls' => true]],
    'arrays' => ['https://www.youtube.com/embed/SxwkhMy4Ywo?autoplay[]=1&loop[x]=1', ['autoplay' => false, 'muted' => false, 'loop' => false, 'controls' => true]],
    'no query' => ['https://player.vimeo.com/video/123456789', ['autoplay' => false, 'muted' => false, 'loop' => false, 'controls' => true]],
]);

it('rebuilds the click-to-play player from the video id and the options alone', function (): void {
    $stored = 'https://www.youtube.com/embed/SxwkhMy4Ywo?rel=0&loop=1&controls=0&origin=https://evil.test&enablejsapi=1&start=42';

    expect(VideoEmbed::player($stored, VideoEmbed::flags($stored)))->toBe([
        'provider' => 'youtube',
        'src' => 'https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?rel=0&autoplay=1&loop=1&playlist=SxwkhMy4Ywo&controls=0&start=42',
        'watch' => 'https://www.youtube.com/watch?v=SxwkhMy4Ywo&t=42s',
    ]);
});

it('adds the muted player a video set to play on its own loads in view, the press keeping its sound', function (): void {
    $youtube = 'https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?rel=0&autoplay=1&mute=1';
    $vimeo = 'https://player.vimeo.com/video/123456789?autoplay=1&muted=1&loop=1&h=abc123def0';

    expect(VideoEmbed::player($youtube, VideoEmbed::flags($youtube)))->toBe([
        'provider' => 'youtube',
        'src' => 'https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?rel=0&autoplay=1',
        'watch' => 'https://www.youtube.com/watch?v=SxwkhMy4Ywo',
        'autoplay' => 'https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?rel=0&autoplay=1&mute=1',
    ])->and(VideoEmbed::player($vimeo, VideoEmbed::flags($vimeo)))->toBe([
        'provider' => 'vimeo',
        'src' => 'https://player.vimeo.com/video/123456789?autoplay=1&loop=1&h=abc123def0',
        'watch' => 'https://vimeo.com/123456789/abc123def0',
        'autoplay' => 'https://player.vimeo.com/video/123456789?autoplay=1&muted=1&loop=1&h=abc123def0',
    ]);
});

it('keeps the press unmuted when only autoplay was stored', function (): void {
    $src = 'https://www.youtube.com/embed/SxwkhMy4Ywo?autoplay=1';

    expect(VideoEmbed::player($src, VideoEmbed::flags($src)))->toMatchArray([
        'src' => 'https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?rel=0&autoplay=1',
        'autoplay' => 'https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?rel=0&autoplay=1&mute=1',
    ]);
});

it('keeps a mute chosen without autoplay on the press', function (): void {
    $src = 'https://player.vimeo.com/video/123456789?muted=1';

    expect(VideoEmbed::player($src, VideoEmbed::flags($src)))->toBe([
        'provider' => 'vimeo',
        'src' => 'https://player.vimeo.com/video/123456789?autoplay=1&muted=1',
        'watch' => 'https://vimeo.com/123456789',
    ]);
});

it('keeps the bar of a video that starts on its own, so a visitor can always pause it', function (): void {
    // chosen together in the dialog: the bar stays
    expect(VideoEmbed::html('https://youtu.be/SxwkhMy4Ywo', autoplay: true, controls: false))->not->toContain('controls=0')
        ->and(VideoEmbed::html('https://vimeo.com/123456789', autoplay: true, controls: false))->not->toContain('controls=0');

    // a frame stored with both before: both the press and the in-view player show the bar
    $youtube = VideoEmbed::player('https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo', ['autoplay' => true, 'controls' => false]);
    $vimeo = VideoEmbed::player('https://player.vimeo.com/video/123456789', ['autoplay' => true, 'controls' => false]);
    expect($youtube['src'])->not->toContain('controls=0')
        ->and($youtube['autoplay'] ?? '')->not->toContain('controls=0')->toContain('mute=1')
        ->and($vimeo['src'])->not->toContain('controls=0')
        ->and($vimeo['autoplay'] ?? '')->not->toContain('controls=0')->toContain('muted=1');

    // without autoplay the editor's choice holds
    expect(VideoEmbed::player('https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo', ['controls' => false])['src'] ?? '')->toContain('controls=0');
});

it('takes no id, second or hash that ends in a line break', function (): void {
    expect(VideoEmbed::player('https://www.youtube.com/watch?v=SxwkhMy4Ywo%0A'))->toBeNull()
        ->and(VideoEmbed::player('https://www.youtube.com/watch?v=SxwkhMy4Ywo&t=30%0A')['src'] ?? '')->not->toContain('start=')
        ->and(VideoEmbed::player('https://vimeo.com/123456789?h=abcdef12%0A')['src'] ?? '')->not->toContain('h=');
});
