<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Entries;

use App\Modules\Admin\Support\BlockKinds;
use App\Modules\Cms\Enums\PageKind;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Support\BlockIds;
use App\Modules\Cms\Support\DisplayDate;
use App\Modules\Cms\Support\EntryCover;
use App\Modules\Cms\Support\EntryShareImage;
use App\Modules\Media\Support\MediaRefs;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Theme\Components\HiddenBlocks;
use App\Modules\Theme\Rendering\PageFrame;
use App\Modules\Theme\Rendering\TemplateCatalog;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What differs between a live entry's pending change and what visitors see (boards 07 and 17 «So
 * sánh»): per language the seven text fields (the body as plain text; the focus keyword too, which
 * the website never shows but a publisher puts live with the rest) and the share picture, then the picture and the main
 * category, shared by every language; and the languages the change would put live for the first time
 * (still a draft). One definition for the editor and the review inbox, so «N chỗ sửa» is the same
 * number on both.
 *
 * The caller hands it what visitors see, so a list of changes answers from rows it loaded once for all
 * of them; its own only read is when the default language last changed (once a request). Stateless (Octane).
 */
final readonly class PendingChangeDiff
{
    /** The per-language text fields compared, in board order (the body comes after them). */
    private const array TEXT_FIELDS = ['title', 'slug', 'excerpt', 'focus_keyword', 'seo_title', 'seo_description'];

    /** Text fields a change saved before they existed may lack: applying it leaves them as they are, so no row. */
    private const array LATER_FIELDS = ['focus_keyword'];

    /**
     * @param  Collection<string, EntryTranslation>  $live  the entry's translations visitors may see, keyed by locale
     * @param  int|null  $livePrimary  the post's main category as stored (null for a page)
     * @param  Closure(list<int>): array<array-key, string>  $categoryNames  category id => name, for the ids asked
     * @param  list<string>  $order  the website's languages in their order
     * @param  MediaRefs  $covers  the files the covers and share pictures name by id (coverRefs, read once for a list of changes)
     * @return array{rows: list<array{code: string|null, label: string, now: string, seen: string}>, drafts: list<string>}
     */
    public function between(Entry $entry, EntryDraft $change, Collection $live, ?int $livePrimary, Closure $categoryNames, array $order, MediaRefs $covers): array
    {
        $locales = array_map(strval(...), array_keys($change->content['locales']));
        $empty = Cast::string(__('entries.chg.diff_empty'));
        $clip = static fn (?string $text): string => $text === null || trim($text) === '' ? $empty : Str::limit($text, 160);
        $lines = app(EntryBodyLines::class);
        $rows = [];
        $drafts = [];
        usort($locales, static fn (string $a, string $b): int => (array_search($a, $order, true) ?: 0) <=> (array_search($b, $order, true) ?: 0));
        // the language whose share picture applying writes (EntryShareImage::setBy): the others' copies are not
        $from = EntryShareImage::setBy($change);
        $named = is_string($change->content['shared']['share_from'] ?? null);
        foreach ($locales as $code) {
            $text = $change->content['locales'][$code];
            $seen = $live->get($code);
            if (! $seen instanceof EntryTranslation || $seen->status !== 'published') {
                $drafts[] = $code;
            }
            foreach (self::TEXT_FIELDS as $field) {
                if (in_array($field, self::LATER_FIELDS, true) && ! array_key_exists($field, $text)) {
                    continue;
                }
                $now = Cast::stringOrNull($text[$field] ?? null);
                $was = $seen instanceof EntryTranslation ? Cast::stringOrNull($seen->getAttribute($field)) : null;
                if ((string) $now !== (string) $was) {
                    $rows[] = ['code' => $code, 'label' => Cast::string(__('entries.chg.f_'.$field)), 'now' => $clip($now), 'seen' => $clip($was)];
                }
            }
            $body = $text['body'] ?? null;
            $nowBlocks = is_array($body) && is_array($body['blocks'] ?? null) ? $body['blocks'] : [];
            $wasBlocks = $seen instanceof EntryTranslation && is_array($seen->body['blocks'] ?? null) ? $seen->body['blocks'] : [];
            // which blocks are hidden from visitors is a row of its own: the body is compared, and read, without it
            $nowHidden = self::hiddenNames($nowBlocks);
            $wasHidden = self::hiddenNames($wasBlocks);
            if ($nowHidden !== $wasHidden) {
                $rows[] = ['code' => $code, 'label' => Cast::string(__('entries.chg.f_hidden')), 'now' => $clip($nowHidden), 'seen' => $clip($wasHidden)];
            }
            $nowBlocks = HiddenBlocks::unmarked($nowBlocks);
            $wasBlocks = HiddenBlocks::unmarked($wasBlocks);
            // block ids (BlockIds) are not what visitors see: a body that only gained them has not changed
            if (self::keysSorted(BlockIds::strip($nowBlocks)) !== self::keysSorted(BlockIds::strip($wasBlocks))) {
                $rows[] = ['code' => $code, 'label' => Cast::string(__('entries.chg.f_body')),
                    'now' => $clip($lines->plain($nowBlocks)), 'seen' => $clip($lines->plain($wasBlocks))];
            }
        }

        // «Ảnh chia sẻ»: the picture a shared link shows, compared by the file it names. A change that names
        // its language writes it either way; another only when it differs from that language's own.
        $setText = $from !== null ? ($change->content['locales'][$from] ?? null) : null;
        if ($from !== null && is_array($setText) && array_key_exists('og_image_id', $setText)) {
            $label = Cast::string(__('entries.ed.share.label'));
            $other = Cast::string(__('entries.chg.cover_other'));
            $picked = MediaRefs::id($setText['og_image_id']);
            // one that left the library is left empty, and is not a removal from the other languages
            $share = $covers->byId($picked) !== null ? $picked : null;
            $own = MediaRefs::id($live->get($from)?->getAttribute('og_image_id'));
            if ($named || $picked !== $own) {
                // what visitors see: with none of its own in the library, the language shows another version's
                $shown = self::seenShare($live, $from, $covers);
                if ($picked !== null && $share === null) {
                    $shown = $covers->byId($own) !== null ? $own : null;
                }
                if ($share !== $shown) {
                    $rows[] = ['code' => $from, 'label' => $label, 'now' => $share !== null ? $other : $empty, 'seen' => $shown !== null ? $other : $empty];
                }
                // the other versions' own share pictures go when it is applied
                foreach ($picked === $share ? $live : [] as $code => $seen) {
                    $theirs = MediaRefs::id($seen->getAttribute('og_image_id'));
                    if ($code !== $from && $covers->byId($theirs) !== null && $theirs !== $share) {
                        $rows[] = ['code' => $code, 'label' => $label, 'now' => $empty, 'seen' => $other];
                    }
                }
            }
        }

        $shared = $change->content['shared'] ?? [];
        // each cover as the file its cover_media_id names (from $covers; none when it names no live
        // file), else, with no id, the meta's key
        $changed = array_key_exists('meta', $shared) || EntryCover::named($shared['cover_media_id'] ?? null);
        $cover = $changed
            ? EntryCover::resolve($shared['cover_media_id'] ?? null, $shared['meta'] ?? null, $covers)
            : EntryCover::value($entry, $covers);
        $liveCover = EntryCover::value($entry, $covers);
        if ($cover !== $liveCover) {
            $rows[] = ['code' => null, 'label' => Cast::string(__('entries.chg.f_cover')),
                'now' => $cover !== '' ? Cast::string(__('entries.chg.cover_other')) : $empty, 'seen' => $liveCover !== '' ? Cast::string(__('entries.chg.cover_other')) : $empty];
        }
        if ($entry->type === 'post') {
            // «Thuộc tính bài»: the post's own look and the day it shows as published
            $template = array_key_exists('template_override', $shared) ? Cast::stringOrNull($shared['template_override']) : $entry->template_override;
            if ($template !== $entry->template_override) {
                $rows[] = ['code' => null, 'label' => Cast::string(__('entries.rev.f_tpl')), 'now' => self::templateName($template), 'seen' => self::templateName($entry->template_override)];
            }
            $day = array_key_exists('meta', $shared) ? DisplayDate::of($shared['meta']) : DisplayDate::of($entry->meta);
            $liveDay = DisplayDate::of($entry->meta);
            if ($day !== $liveDay) {
                $rows[] = ['code' => null, 'label' => Cast::string(__('entries.ed.pd_label', ['doc' => Cast::string(__('entries.ed.doc_post'))])),
                    'now' => self::dayName($day), 'seen' => self::dayName($liveDay)];
            }
        }
        // «Loại trang»: a page's kind (its layout follows it), when the change holds one; a plain page as none
        if ($entry->type === 'page' && array_key_exists('page_kind', $shared)) {
            // each side as the page shows it: the Home page stores no kind, so none reads «Trang chủ» there
            $none = PageKindNames::isHome($entry) ? PageKind::Home : PageKind::Standard;
            $kind = (is_string($shared['page_kind']) ? PageKind::tryFrom($shared['page_kind']) : null) ?? $none;
            $liveKind = $entry->page_kind ?? $none;
            if ($kind !== $liveKind) {
                $rows[] = ['code' => null, 'label' => Cast::string(__('entries.rev.f_kind')), 'now' => PageKindNames::label($kind), 'seen' => PageKindNames::label($liveKind)];
            }
        }
        // «Khung trang», in the meta: each side as the page is drawn with it
        if ($entry->type === 'page' && array_key_exists('meta', $shared)) {
            $home = PageKindNames::isHome($entry);
            $frame = PageFrame::ofMeta($shared['meta'], $home);
            $liveFrame = PageFrame::ofMeta($entry->meta, $home);
            if ($frame !== $liveFrame) {
                $rows[] = ['code' => null, 'label' => Cast::string(__('entries.fr.title')), 'now' => PageFrameNames::summary($frame), 'seen' => PageFrameNames::summary($liveFrame)];
            }
        }
        $primary = $shared['primary_category_id'] ?? null;
        if ($entry->type === 'post' && is_int($primary) && $primary !== $livePrimary) {
            $names = $categoryNames($livePrimary !== null ? [$primary, $livePrimary] : [$primary]);
            $rows[] = ['code' => null, 'label' => Cast::string(__('entries.chg.f_category')),
                'now' => $clip($names[$primary] ?? null), 'seen' => $clip($livePrimary !== null ? ($names[$livePrimary] ?? null) : null)];
        }

        return ['rows' => $rows, 'drafts' => $drafts];
    }

    /**
     * The share picture visitors see in $locale, taken as the readers take it (EntryShareImage::order): the
     * language's own, the default's, the former defaults', then the earliest version; files in the Trash
     * left out. Null when no version names a live file.
     *
     * @param  Collection<string, EntryTranslation>  $live
     */
    private static function seenShare(Collection $live, string $locale, MediaRefs $files): ?int
    {
        $locales = app(SiteLocale::class);
        $order = array_values(array_unique([$locale, $locales->default(), ...$locales->recordedDefaults()]));
        $held = $live->sortBy(static function (EntryTranslation $t) use ($order): array {
            $rank = array_search($t->locale, $order, true);

            return [$rank === false ? count($order) : $rank, $t->id];
        })->first(static fn (EntryTranslation $t): bool => $files->byId($t->getAttribute('og_image_id')) !== null);

        return MediaRefs::id($held?->getAttribute('og_image_id'));
    }

    /**
     * The files the covers of these changes and of their live entries name by id, and the share pictures
     * the changes and the entries' versions hold, in one read (none while nothing is named by id), for between().
     *
     * @param  iterable<EntryDraft>  $changes  with their entry loaded
     */
    public static function coverRefs(iterable $changes): MediaRefs
    {
        $ids = [];
        foreach ($changes as $change) {
            $ids[] = $change->content['shared']['cover_media_id'] ?? null;
            foreach ($change->content['locales'] as $text) {
                $ids[] = $text['og_image_id'] ?? null;
            }
            $entry = $change->entry;
            if ($entry instanceof Entry) {
                $ids[] = $entry->cover_media_id;
                foreach ($entry->translations as $translation) {
                    $ids[] = $translation->og_image_id;
                }
            }
        }

        return MediaRefs::rows($ids);
    }

    /**
     * The blocks of a body hidden from visitors (HiddenBlocks), each by its place and its kind («2. Biểu
     * mẫu»), or '' for none.
     *
     * @param  array<array-key, mixed>  $blocks
     */
    private static function hiddenNames(array $blocks): string
    {
        $names = [];
        foreach (array_values($blocks) as $i => $block) {
            if (is_array($block) && is_string($block['type'] ?? null) && HiddenBlocks::is($block)) {
                $names[] = ($i + 1).'. '.BlockKinds::of($block['type'])['label'];
            }
        }

        return implode(', ', $names);
    }

    /** A display day (Y-m-d) written as the website writes days, or «the real day» for none. */
    private static function dayName(string $day): string
    {
        $at = $day !== '' ? CarbonImmutable::createFromFormat('!Y-m-d', $day) : null;

        return $at instanceof CarbonImmutable
            ? SiteTime::formatDay($at, app(SiteTime::class)->dateFormat(), app()->getLocale())
            : Cast::string(__('entries.ed.pd_real'));
    }

    /** A post's template_override as «Mẫu hiển thị» names it. */
    private static function templateName(?string $template): string
    {
        return match ($template) {
            TemplateCatalog::VARIANT_HERO => Cast::string(__('entries.ed.tpl_hero', ['doc' => Cast::string(__('entries.ed.doc_post'))])),
            TemplateCatalog::VARIANT_WIDE => Cast::string(__('entries.ed.tpl_wide')),
            null, '' => Cast::string(__('entries.rev.tpl_default')),
            default => $template,
        };
    }

    /** The main category a change files its post under, when it holds one. */
    public static function targetCategory(EntryDraft $change): ?int
    {
        $primary = $change->content['shared']['primary_category_id'] ?? null;

        return is_int($primary) ? $primary : null;
    }

    private static function keysSorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map(self::keysSorted(...), $value);
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
