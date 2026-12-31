<?php

namespace App\Modules\Shared\Support;

/**
 * Turns a pasted youtube/vimeo URL (any common shape: watch?v=, youtu.be, shorts, embed,
 * vimeo.com/id, player.vimeo) into the canonical responsive embed the rich editor inserts —
 * T5G-style "Video URL + autoplay" but standardized: a `.video-embed` wrapper styled by CSS
 * (aspect-ratio 16/9, or 4:3 / 1:1 through a modifier class; no inline layout styles),
 * youtube-nocookie, lazy iframe, autoplay always paired with mute (browsers block audible
 * autoplay), and the loop and hidden-controls options in the player address. Returns null for anything that
 * is not a recognizable youtube/vimeo URL — the caller shows a friendly error, and the
 * sanitizer's SafeIframe regexp is the server-side net behind it all.
 */
final class VideoEmbed
{
    /**
     * The frame shapes the dialog offers, each with the wrapper's modifier class (16:9 has none, so
     * the frames stored before the choice existed keep their shape).
     */
    public const array RATIOS = ['16/9' => null, '4/3' => 'video-embed--4x3', '1/1' => 'video-embed--1x1'];

    /** Every class a stored video wrapper may carry (the sanitizer keeps these and no other). */
    public const array CLASSES = ['video-embed', 'video-embed--4x3', 'video-embed--1x1'];

    /**
     * $autoplay starts the video muted (browsers block audible autoplay), $loop plays it again from
     * the start, $controls false hides the player's bar, $ratio is one of RATIOS (anything else draws 16:9),
     * $keepPlace carries the address's youtube start second or vimeo private hash into the player.
     */
    public static function html(string $url, bool $autoplay = false, bool $loop = false, bool $controls = true, string $ratio = '16/9', bool $keepPlace = false): ?string
    {
        // a video that starts on its own keeps its bar, so a visitor can always pause it
        $src = self::embedSrc(trim($url), $autoplay, $loop, $controls || $autoplay, $keepPlace);
        if ($src === null) {
            return null;
        }
        $modifier = self::RATIOS[$ratio] ?? null;

        return '<div class="video-embed'.($modifier !== null ? ' '.$modifier : '').'"><iframe src="'.e($src).'" loading="lazy" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture" allowfullscreen></iframe></div>';
    }

    /** The host of a recognised youtube/vimeo address (the dialog names it), or null. */
    public static function provider(string $url): ?string
    {
        return self::parse(trim($url))['provider'] ?? null;
    }

    /**
     * The player options stored in a frame's address, read by a strict list: autoplay, mute (youtube)
     * or muted (vimeo), loop and controls, each only when its value is exactly 0 or 1; anything else
     * keeps the default (off, and the controls shown). Nothing else of the address is ever passed on.
     *
     * @return array{autoplay: bool, muted: bool, loop: bool, controls: bool}
     */
    public static function flags(string $src): array
    {
        parse_str((string) parse_url($src, PHP_URL_QUERY), $query);
        $flag = static function (string ...$names) use ($query): ?bool {
            foreach ($names as $name) {
                $value = $query[$name] ?? null;
                if ($value === '0' || $value === '1') {
                    return $value === '1';
                }
            }

            return null;
        };

        return [
            'autoplay' => $flag('autoplay') ?? false,
            'muted' => $flag('mute', 'muted') ?? false,
            'loop' => $flag('loop') ?? false,
            'controls' => $flag('controls') ?? true,
        ];
    }

    /**
     * The click-to-load parts of a recognised video (the storefront façade): the player address the
     * script loads on the visitor's press — youtube-nocookie or the vimeo player, with autoplay so
     * that one press plays (the press is the user gesture, so sound is allowed) — and the video's
     * own page, the link a visitor without the script follows. Null for anything not recognised.
     *
     * $flags (flags() of a stored frame) carry the editor's choices: loop and a hidden bar go into
     * the player address (a mute chosen without autoplay too); autoplay adds `autoplay`, the same
     * player muted, which the script loads once the box is in view (browsers allow only a muted
     * video to start on its own), while a press still plays it with sound.
     *
     * @param  array{autoplay?: bool, muted?: bool, loop?: bool, controls?: bool}  $flags
     * @return array{provider: 'youtube'|'vimeo', src: string, watch: string, autoplay?: string}|null
     */
    public static function player(string $url, array $flags = []): ?array
    {
        $video = self::parse(trim($url));
        if ($video === null) {
            return null;
        }
        ['provider' => $provider, 'id' => $id, 'start' => $start, 'hash' => $hash] = $video;
        $loop = ($flags['loop'] ?? false) === true;
        // a video that starts on its own keeps its bar, so a visitor can always pause it
        $controls = ($flags['controls'] ?? true) !== false || ($flags['autoplay'] ?? false) === true;
        // the press is the visitor's own gesture, so it plays with sound: a stored mute is kept only
        // when it was chosen on its own, not as the pair autoplay needs
        $muted = ($flags['muted'] ?? false) === true && ($flags['autoplay'] ?? false) !== true;

        if ($provider === 'youtube') {
            // youtube repeats a single video only when it is also its own playlist
            $options = ($loop ? "&loop=1&playlist={$id}" : '').($controls ? '' : '&controls=0').($start !== null ? "&start={$start}" : '');
            $player = [
                'provider' => 'youtube',
                'src' => "https://www.youtube-nocookie.com/embed/{$id}?rel=0&autoplay=1".($muted ? '&mute=1' : '').$options,
                'watch' => "https://www.youtube.com/watch?v={$id}".($start !== null ? "&t={$start}s" : ''),
            ];
            $mutedSrc = "https://www.youtube-nocookie.com/embed/{$id}?rel=0&autoplay=1&mute=1".$options;
        } else {
            // an unlisted vimeo video plays only with its private hash
            $options = ($loop ? '&loop=1' : '').($controls ? '' : '&controls=0').($hash !== null ? "&h={$hash}" : '');
            $player = [
                'provider' => 'vimeo',
                'src' => "https://player.vimeo.com/video/{$id}?autoplay=1".($muted ? '&muted=1' : '').$options,
                'watch' => "https://vimeo.com/{$id}".($hash !== null ? "/{$hash}" : ''),
            ];
            $mutedSrc = "https://player.vimeo.com/video/{$id}?autoplay=1&muted=1".$options;
        }

        if (($flags['autoplay'] ?? false) === true) {
            $player['autoplay'] = $mutedSrc;
        }

        return $player;
    }

    private static function embedSrc(string $url, bool $autoplay, bool $loop, bool $controls, bool $keepPlace): ?string
    {
        $video = self::parse($url);
        if ($video === null) {
            return null;
        }
        ['provider' => $provider, 'id' => $id, 'start' => $start, 'hash' => $hash] = $video;

        $options = $provider === 'youtube'
            ? ['rel=0', ...($autoplay ? ['autoplay=1', 'mute=1'] : []), ...($loop ? ['loop=1', "playlist={$id}"] : []), ...($controls ? [] : ['controls=0'])]
            : [...($autoplay ? ['autoplay=1', 'muted=1'] : []), ...($loop ? ['loop=1'] : []), ...($controls ? [] : ['controls=0'])];
        if ($keepPlace && $start !== null) {
            $options[] = "start={$start}";
        }
        if ($keepPlace && $hash !== null) {
            $options[] = "h={$hash}";
        }
        $base = $provider === 'youtube' ? "https://www.youtube-nocookie.com/embed/{$id}" : "https://player.vimeo.com/video/{$id}";

        return $base.($options !== [] ? '?'.implode('&', $options) : '');
    }

    /**
     * The host and video id of a youtube/vimeo URL in any common shape, or null; plus a youtube
     * start second (`start=` or `t=`, whole seconds) and a vimeo private hash (`h=` or the path's
     * second part), each kept only when it matches its strict shape.
     *
     * @return array{provider: 'youtube'|'vimeo', id: string, start: int|null, hash: string|null}|null
     */
    private static function parse(string $url): ?array
    {
        if (! preg_match('~^https?://~i', $url)) {
            return null;
        }

        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $path = (string) parse_url($url, PHP_URL_PATH);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $youtubeId = null;
        if (in_array($host, ['www.youtube.com', 'youtube.com', 'm.youtube.com', 'www.youtube-nocookie.com'], true)) {
            if (isset($query['v']) && is_string($query['v'])) {
                $youtubeId = $query['v'];
            } elseif (preg_match('~^/(?:shorts|embed|live)/([\w-]{5,20})~', $path, $m)) {
                $youtubeId = $m[1];
            }
        } elseif ($host === 'youtu.be' && preg_match('~^/([\w-]{5,20})~', $path, $m)) {
            $youtubeId = $m[1];
        }

        if ($youtubeId !== null && preg_match('~^[\w-]{5,20}$~D', $youtubeId)) {
            $at = $query['start'] ?? $query['t'] ?? null;
            $start = is_string($at) && preg_match('~^(\d{1,6})s?$~D', $at, $s) && (int) $s[1] > 0 ? (int) $s[1] : null;

            return ['provider' => 'youtube', 'id' => $youtubeId, 'start' => $start, 'hash' => null];
        }

        $hash = isset($query['h']) && is_string($query['h']) && preg_match('~^[0-9a-f]{6,20}$~D', $query['h']) ? $query['h'] : null;

        if (in_array($host, ['vimeo.com', 'www.vimeo.com'], true) && preg_match('~^/(\d{6,12})(?:/([0-9a-f]{6,20}))?(?:$|/)~D', $path, $m)) {
            return ['provider' => 'vimeo', 'id' => $m[1], 'start' => null, 'hash' => $hash ?? (($m[2] ?? '') !== '' ? $m[2] : null)];
        }

        if ($host === 'player.vimeo.com' && preg_match('~^/video/(\d{6,12})~', $path, $m)) {
            return ['provider' => 'vimeo', 'id' => $m[1], 'start' => null, 'hash' => $hash];
        }

        return null;
    }
}
