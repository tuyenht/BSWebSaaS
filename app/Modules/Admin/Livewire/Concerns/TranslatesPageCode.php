<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\Builder\PageCode;
use App\Modules\Admin\Support\EntryProseBody;
use App\Modules\Admin\Support\Locales;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Support\BlockIds;
use App\Modules\Cms\Support\BlockLayoutTranslation;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Theme\Components\ComponentRegistry;
use App\Modules\Theme\Components\HiddenBlocks;
use App\Modules\Theme\Components\SchemaImages;
use App\Modules\Theme\Components\SectionText;
use Carbon\CarbonImmutable;
use Livewire\Attributes\Renderless;

/**
 * «Mã trang (chữ để dịch)» of the full-screen builder (board 27, owner 03/12/2026): the text of this
 * language version as lines to copy to an outside AI tool (PageCode::export), and its answer pasted
 * back, checked first (checkPageCode: what it would do, in plain words) and then put into the unsaved
 * form (applyPageCode; the member saves as usual).
 *
 * The answer's header names the version it was copied from (`nguồn XX`; none, or a language the site
 * does not write in: this version). Three ways:
 * - same: copied from this version → its text is replaced in place, by block id;
 * - create: another version, and this one has nothing yet → built from that version's SAVED layout
 *   (BlockLayoutTranslation::applyTranslations: fresh ids, `src` = the source block's id, category
 *   names in this language reported);
 * - update: another version, and this one has blocks → only the text of blocks made from the same
 *   source block (`src`) changes; the layout stays.
 * A pasted id counts only when it names a segment of the source's own text; the rest are stray lines.
 *
 * Every method asks authorizeEditing() first (EntryPolicy update of this entry) and takes the pasted
 * text only as a string within PageCode's caps. Reads run in the current site's tenant context: the
 * source version is this entry's, and another site's category is never named. Used by the content
 * editor only (Entries\Editor), whose properties and private methods it reads.
 */
trait TranslatesPageCode
{
    /**
     * What the drawer shows on opening: the export text and its counts, and the blocks as stored data
     * for «Dữ liệu khối (kỹ thuật)» — null when a prop holds a picture or video by its number (§2.4:
     * no raw ids), and the tab is not offered.
     *
     * @return array{text: string, blocks: int, segments: int, data: string|null}
     */
    #[Renderless]
    public function pageCode(): array
    {
        $this->authorizeEditing();
        $blocks = $this->codeBlocks();
        $at = CarbonImmutable::now()->setTimezone(app(SiteTime::class)->zone());
        $export = app(PageCode::class)->export($blocks, $this->title, $this->locale, $at);

        return $export + ['data' => $this->codeData($blocks)];
    }

    /**
     * What a paste would do, without doing it: `tone` ok | warn | error, the report's lines, and
     * whether it may be applied.
     *
     * @return array{ok: bool, tone: string, lines: list<string>}
     */
    #[Renderless]
    public function checkPageCode(mixed $text): array
    {
        $this->authorizeEditing();
        $plan = $this->codePlan($text);

        return ['ok' => $plan['ok'], 'tone' => $plan['tone'], 'lines' => $plan['lines']];
    }

    /**
     * «Áp dụng vào bản …»: the paste goes into the unsaved form (nothing is saved) and the builder says
     * so; a paste with an error changes nothing.
     *
     * @return array{ok: bool, tone: string, lines: list<string>}
     */
    public function applyPageCode(mixed $text): array
    {
        $this->authorizeEditing();
        $plan = $this->codePlan($text);
        $result = ['ok' => $plan['ok'], 'tone' => $plan['tone'], 'lines' => $plan['lines']];
        if (! $plan['ok'] || $plan['blocks'] === null) {
            return $result;
        }

        $this->showUpgradeAgain();
        $wasProse = $this->prose;
        $blocks = $plan['blocks'];
        if ($plan['mode'] === 'create') {
            /** @var list<array{type: string, props: array<string, mixed>}> $blocks each block keeps its type and props */
            $this->openBody($blocks, whole: false);
        } elseif ($this->prose) {
            // the document's text changed in place (and a text-only page's band): the writing area shows it
            $doc = $this->proseHead !== null ? 1 : 0;
            if ($doc === 1 && ($blocks[0]['type'] ?? null) === EntryProseBody::HEAD_TYPE) {
                /** @var array<string, mixed> $head */
                $head = $blocks[0];
                $this->proseHead = $head;
            }
            $html = Cast::arr($blocks[$doc]['props'] ?? null)['html'] ?? null;
            $this->bodyHtml = is_string($html) ? $html : $this->bodyHtml;
        } else {
            /** @var list<array<string, mixed>> $blocks */
            $this->blocks = $blocks;
        }
        $this->lookSplit = [];
        $this->closePickSearch();
        $this->resetErrorBag(['blocks', 'bodyHtml']);
        if ($this->prose) {
            $this->dispatch('admin-editor-set-html', target: 'bodyHtml', html: $this->bodyHtml);
            if (! $wasProse) {
                $this->js("document.dispatchEvent(new Event('bs-rich-editors-remount'))");
            }
        }
        $this->dispatch('bs-toast', text: Cast::string(__('entries.code.applied', ['lang' => Locales::label($this->locale)])));

        return $result;
    }

    /**
     * This version's blocks as the export reads them, each with its id: the layout, or the written
     * body as its one formatted-text block (none when blank), after a text-only page's band.
     *
     * @return list<array<string, mixed>>
     */
    private function codeBlocks(): array
    {
        return $this->prose ? $this->proseLayout() : $this->blocks;
    }

    /**
     * The blocks as stored data ({type, props}, and `disabled` on a hidden one; pretty JSON), or null when a picture or video prop
     * names its file by number.
     *
     * @param  list<array<string, mixed>>  $blocks
     */
    private function codeData(array $blocks): ?string
    {
        $registry = app(ComponentRegistry::class);
        $data = [];
        foreach ($blocks as $block) {
            $type = Cast::string($block['type'] ?? null);
            $props = Cast::arr($block['props'] ?? null);
            if ($registry->has($type) && SchemaImages::ids($props, $registry->schemaFor($type)) !== []) {
                return null;
            }
            $data[] = ['type' => $type, 'props' => $props] + HiddenBlocks::keyOf($block);
        }
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $json === false ? null : $json;
    }

    /**
     * What a paste does: the mode, the blocks the form would take (null with an error), and the report.
     *
     * @return array{ok: bool, tone: string, lines: list<string>, mode: string, blocks: list<array<string, mixed>>|null}
     */
    private function codePlan(mixed $text): array
    {
        $refuse = static fn (string $why): array => ['ok' => false, 'tone' => 'error', 'lines' => [$why], 'mode' => '', 'blocks' => null];
        if (! is_string($text) || trim($text) === '') {
            return ['ok' => false, 'tone' => 'idle', 'lines' => [], 'mode' => '', 'blocks' => null];
        }
        $parsed = PageCode::parse($text);
        if ($parsed['error'] === PageCode::ERR_TOO_BIG) {
            return $refuse(Cast::string(__('entries.code.err_big', ['kb' => intdiv(PageCode::MAX_BYTES, 1024), 'lines' => number_format(PageCode::MAX_LINES, 0, ',', '.')])));
        }
        if ($parsed['error'] !== null) {
            return $refuse(Cast::string(__('entries.code.err_none')));
        }

        $here = $this->locale;
        $from = $parsed['source'];
        $from = $from !== null && in_array($from, app(SiteLocale::class)->enabled(), true) ? $from : $here;
        $hereLabel = Locales::label($here);
        $fromLabel = Locales::label($from);
        $translation = app(BlockLayoutTranslation::class);
        $current = $this->codeBlocks();

        if ($from === $here) {
            $mode = 'same';
            $source = $current;
        } else {
            $source = $this->codeSource($from);
            if ($source === []) {
                return $refuse(Cast::string(__('entries.code.err_source', ['lang' => $fromLabel])));
            }
            $mode = BlockLayoutTranslation::refusal(['blocks' => $current]) === null ? 'create' : 'update';
        }

        // the pasted lines that name a segment of the source's own text; a one-line field takes one line
        $types = array_column($translation->segments(['blocks' => $source]), 'type', 'id');
        $byId = [];
        $strayIds = 0;
        foreach ($parsed['lines'] as $id => $line) {
            $id = (string) $id;
            if (! isset($types[$id])) {
                $strayIds++;

                continue;
            }
            if ($line !== '') {
                $byId[$id] = $types[$id] === 'text' ? trim((string) preg_replace('/\s*\n\s*/u', ' ', $line)) : $line;
            }
        }
        if ($byId === []) {
            return $refuse(Cast::string(__('entries.code.err_page')));
        }
        $total = count($types);
        $matched = count($byId);
        $stray = $strayIds + $parsed['stray'];
        $sourceIds = array_values(array_filter(array_map(static fn (array $b): ?string => BlockIds::valid($b['id'] ?? null), $source), is_string(...)));

        $cats = [];
        $catMiss = [];
        if ($mode === 'create') {
            $out = $translation->applyTranslations(['blocks' => $source], $byId, $from, $here);
            /** @var list<array<string, mixed>> $blocks */
            $blocks = $out['body']['blocks'];
            $cats = $out['report']['cats'];
            $catMiss = $out['report']['catMiss'];
            $head = __('entries.code.r_create', ['to' => $hereLabel, 'from' => $fromLabel, 'n' => count($blocks)]);
        } else {
            $bySource = $mode === 'update';
            $targets = $current;
            // a written body made from a written source has no `src` (its document is stored without
            // one): it is the same document
            $doc = $this->prose && $this->proseHead !== null ? 1 : 0;
            $sourceDoc = ($source[0]['type'] ?? null) === EntryProseBody::HEAD_TYPE ? 1 : 0;
            if ($bySource && $this->prose && isset($targets[$doc]) && count($source) === $sourceDoc + 1
                && ($source[$sourceDoc]['type'] ?? null) === EntryProseBody::TYPE && isset($sourceIds[$sourceDoc])) {
                $targets[$doc]['src'] = $sourceIds[$sourceDoc];
            }
            $out = $translation->replaceText($targets, $byId, $bySource, $sourceIds);
            if ($out['matched'] === 0) {
                return $refuse(Cast::string(__('entries.code.err_page')));
            }
            /** @var list<array<string, mixed>> $blocks */
            $blocks = array_values($out['blocks']);
            if ($this->prose && isset($blocks[$doc])) {
                unset($blocks[$doc]['src']);
            }
            $head = $bySource
                ? __('entries.code.r_update', ['k' => $out['matched'], 'n' => count($targets), 'to' => $hereLabel])
                : __('entries.code.r_same', ['to' => $hereLabel]);
        }

        $line = Cast::string($head).Cast::string(__('entries.code.r_match', ['a' => $matched, 'b' => $total]));
        if ($total > $matched) {
            $line .= Cast::string(__('entries.code.r_missing', ['c' => $total - $matched]));
        }
        if ($stray > 0) {
            $line .= Cast::string(__('entries.code.r_stray', ['d' => $stray]));
        }
        if ($cats !== []) {
            $line .= Cast::string(__('entries.code.r_cats', ['list' => implode(', ', array_map(static fn (array $c): string => $c[0].' → '.$c[1], $cats))]));
        }
        $lines = [$line];
        if ($catMiss !== []) {
            $lines[] = Cast::string(__('entries.code.r_cat_miss', ['lang' => $hereLabel, 'list' => implode(', ', $catMiss)]));
        }
        $warn = $total > $matched || $stray > 0 || $catMiss !== [];

        return ['ok' => true, 'tone' => $warn ? 'warn' : 'ok', 'lines' => $lines, 'mode' => $mode, 'blocks' => $blocks];
    }

    /**
     * The SAVED blocks of this entry's version in $locale, each with its id (one saved without one gets
     * the id its editor gave it on opening: BlockIds by place) and its text as that editor copies it (one
     * kept as plain paragraphs is the same text formatted). One query; empty when there is none.
     *
     * @return list<array<string, mixed>>
     */
    private function codeSource(string $locale): array
    {
        if ($this->ulid === null) {
            return [];
        }
        $body = EntryTranslation::query()
            ->whereIn('entry_id', Entry::query()->select('id')->where('ulid', $this->ulid))
            ->where('locale', $locale)
            ->value('body');
        $blocks = [];
        foreach (Cast::arr(is_array($body) ? ($body['blocks'] ?? null) : null) as $block) {
            if (is_array($block) && is_string($block['type'] ?? null)) {
                /** @var array<string, mixed> $block */
                $blocks[] = $block;
            }
        }

        /** @var list<array<string, mixed>> $assigned */
        $assigned = BlockIds::assign(SectionText::settleAll($blocks), BlockIds::seed($this->ulid, $locale));

        return $assigned;
    }
}
