<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Shared\Ai\TranslationContext;

/**
 * One item an editor fills a language version of with AI, part by part (AiTranslationRun): a post or
 * page (Entries\EntryAiItem), a product (Catalog\ProductAiItem). It says what its saved
 * source version sends, how full each stored version is, and how a version is written; the run does
 * the rest (the plan, the size limits, the pause and busy guards, holding and charging the words, the
 * short fields, the report and the «AI vừa dịch — chưa kiểm» mark) the same way for every kind.
 *
 * Every read and write runs in the current site's tenant context.
 *
 * @phpstan-type Segment array{id: string, type: string, text: string}
 * @phpstan-type Saved array{fields: array<string, string>, body: array<array-key, mixed>, segments: list<Segment>}
 * @phpstan-type Written array{head: string, left: int, tail: list<string>, cut?: int}
 */
interface AiTranslatable
{
    /**
     * The short fields sent beside the body, by their stored name, in the order they are sent, each
     * with the most characters its column keeps (a longer translation is cut, AiTranslationRun::fit).
     *
     * @return array<string, int>
     */
    public function fields(): array;

    /**
     * The short fields that keep their line breaks (a text written on several lines, as the editor
     * stores it); every other one is written on one line.
     *
     * @return list<string>
     */
    public function lines(): array;

    /**
     * The saved version in $from: its short fields that hold text (by stored name), its body and the
     * body's texts (segments, each with its own id); null when there is nothing to send (no version, or
     * its main field empty).
     *
     * @return Saved|null
     */
    public function saved(string $from): ?array;

    /**
     * How many of its translatable fields each stored version fills, by language, read from the
     * database at each call.
     *
     * @return array<string, int>
     *
     * @phpstan-impure
     */
    public function filled(): array;

    /** The name of the lock one part into $to holds: one part per item and language at a time. */
    public function partKey(string $to): string;

    /**
     * What the AI is told about the texts.
     *
     * @param  array<string, string>  $fields  the short fields sent, by stored name
     * @param  list<string>  $texts  the list sent, in order
     */
    public function context(string $from, string $to, array $fields, array $texts): TranslationContext;

    /**
     * Whether the answer to one of the body's texts can be written: one with nothing left once the
     * item's own clean-up has run (formatted text of tags alone) cannot. Such an answer counts as one
     * that never came back: the text stays in the source language and its words are not charged.
     *
     * @param  Segment  $segment
     */
    public function writable(array $segment, string $answer): bool;

    /** Lock the item's row, as every writer of it does, before its version is checked and written. */
    public function lock(): void;

    /**
     * Why the empty versions in $codes may not be written now (a sentence in the current locale), or null.
     * Read before the AI is called and again under the item's lock (lock()) before a version is written.
     *
     * @param  list<string>  $codes
     */
    public function writeRefusal(array $codes): ?string;

    /**
     * Why the version in $to, which holds text, cannot be translated again now (a lang key), or null.
     * Read before the AI is called and again under the item's lock (lock()) before it is written.
     */
    public function replaceRefusal(string $to): ?string;

    /**
     * A fingerprint of the version in $to as stored now, everything a save of it changes (its text,
     * and where the item keeps an unpublished one, that too, each with its time): «Dịch lại bản X»
     * runs only while it is still the one the member confirmed (AiTranslationRun::plan returns it,
     * run() compares it before the AI is called and again under the item's lock).
     *
     * @phpstan-impure
     */
    public function version(string $to): string;

    /**
     * Write the version in $to from the answers: $values are the short fields to store (null: nothing
     * in the source), $byId the body's translated texts by segment id. $replace: the version holds
     * text, and the member confirmed it is replaced (it is then written as their own save of it would
     * be, its link kept); else it holds nothing yet. Returns the report's first line, how many body
     * texts stayed in the source language, the lines that close the report, and how many body texts were
     * shortened when words('cut') says it for them too. A replaced version is
     * written even when nothing in it changes, so its fingerprint (version()) moves on. Throws
     * AiWriteRefused when the version cannot take it for a reason the member can act on.
     *
     * @param  Saved  $saved
     * @param  array<string, string|null>  $values
     * @param  array<string, string>  $byId
     * @return Written
     */
    public function write(string $from, string $to, array $saved, array $values, array $byId, int $fieldsDone, bool $replace = false): array;

    /**
     * The words of what differs by kind, as a lang key: `source` (nothing to send, :lang), `long` (too
     * many words, :words :max), `size` (too many characters, :max), `cut` (short fields cut, :count :max),
     * `short` (fewer AI words left than the run needs, as who may not buy reads it, :short: the shared
     * sentence; '': the shared sentence alone).
     */
    public function words(string $what): string;

    /** The cache key of the «AI vừa dịch — chưa kiểm» mark of the version in $locale. */
    public function markKey(int $siteId, string $locale): string;
}
