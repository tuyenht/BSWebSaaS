<?php

declare(strict_types=1);

namespace App\Modules\Admin\Console;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Shared\Ai\WritingGuide;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Sets the platform's house writing guide for AI translation (WritingGuide) from a Markdown file on the
 * server, or clears it with --clear; with neither, shows the guide set. The file must be a readable .md
 * or .txt file of UTF-8 text holding no NUL byte, of at most WritingGuide::MAX_CHARS characters, else
 * nothing is written and the command says why; a leading UTF-8 byte-order mark is dropped.
 * The same text again writes nothing. A change is written in one transaction with its line of the Audit
 * log, named `console`, holding the versions and the length, never the text.
 */
final class SetWritingGuide extends Command
{
    public const string AUDIT_SET = 'platform.ai.writing_guide.set';

    public const string AUDIT_CLEARED = 'platform.ai.writing_guide.cleared';

    #[\Override]
    protected $signature = 'ai:writing-guide
        {file? : The Markdown file on the server that holds the guide}
        {--clear : Remove the guide: AI translation then works without one}';

    #[\Override]
    protected $description = 'Set the house writing guide that steers the wording of AI translation, clear it, or show the one set';

    public function handle(): int
    {
        $file = $this->argument('file');
        if ($this->option('clear') === true) {
            if (is_string($file) && $file !== '') {
                $this->error('Give either a file or --clear, not both. Nothing was changed.');

                return self::FAILURE;
            }

            return $this->clear();
        }
        if (! is_string($file) || $file === '') {
            $guide = WritingGuide::stored();
            if ($guide === null) {
                $this->warn('No writing guide is set: AI translation works without one.');
            } else {
                $this->info("Writing guide set: version {$guide->version}, ".number_format(mb_strlen($guide->text)).' characters.');
            }

            return self::SUCCESS;
        }

        return $this->set($file);
    }

    private function set(string $file): int
    {
        if (! in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), ['md', 'txt'], true)) {
            $this->error('The guide must be a .md or .txt file. Nothing was changed.');

            return self::FAILURE;
        }
        $size = is_file($file) && is_readable($file) ? filesize($file) : false;
        if ($size === false) {
            $this->error("The file {$file} cannot be read. Nothing was changed.");

            return self::FAILURE;
        }
        // Four bytes a character at most: a larger file cannot be under the character cap.
        if ($size > WritingGuide::MAX_CHARS * 4) {
            $this->error('The file is too large; the most is '.number_format(WritingGuide::MAX_CHARS).' characters. Nothing was changed.');

            return self::FAILURE;
        }
        $text = file_get_contents($file);
        if ($text === false) {
            $this->error("The file {$file} cannot be read. Nothing was changed.");

            return self::FAILURE;
        }
        if (str_starts_with($text, "\u{FEFF}")) {
            $text = substr($text, 3);
        }
        // the encoding first: a UTF-16 file holds NUL bytes too, and its fix is to save it as UTF-8
        if (! mb_check_encoding($text, 'UTF-8')) {
            $this->error('The file is not UTF-8 text. Save it as UTF-8 and run the command again. Nothing was changed.');

            return self::FAILURE;
        }
        if (str_contains($text, "\0")) {
            $this->error('The file holds a NUL byte, so it is not plain text. Nothing was changed.');

            return self::FAILURE;
        }
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        if ($text === '') {
            $this->error('The file is empty. Nothing was changed.');

            return self::FAILURE;
        }
        $chars = mb_strlen($text);
        if ($chars > WritingGuide::MAX_CHARS) {
            $this->error('The guide has '.number_format($chars).' characters; the most is '.number_format(WritingGuide::MAX_CHARS).'. Shorten it and run the command again. Nothing was changed.');

            return self::FAILURE;
        }

        $version = WritingGuide::versionOf($text, now());
        $written = DB::transaction(function () use ($text, $chars, $version): ?string {
            $before = $this->lockedCurrent();
            if ($before !== null && $before->text === $text) {
                return null;
            }
            DB::table('platform_settings')->upsert(
                [[
                    'group_name' => WritingGuide::GROUP,
                    'key' => WritingGuide::KEY,
                    'value' => json_encode(['text' => $text, 'version' => $version, 'chars' => $chars], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]],
                ['group_name', 'key'],
                ['value', 'updated_at'],
            );
            Audit::recordOrFail(self::AUDIT_SET, [
                'site_id' => null,
                'actor_label' => 'console',
                'meta' => ['before' => $before?->version, 'after' => $version, 'chars' => $chars],
            ]);

            return $version;
        });

        if ($written === null) {
            $this->info('The same guide is already set. Nothing was changed.');

            return self::SUCCESS;
        }
        $this->info("Writing guide set: version {$written}, ".number_format($chars).' characters.');

        return self::SUCCESS;
    }

    private function clear(): int
    {
        $cleared = DB::transaction(function (): ?string {
            $before = $this->lockedCurrent();
            $deleted = DB::table('platform_settings')->where('group_name', WritingGuide::GROUP)->where('key', WritingGuide::KEY)->delete();
            if ($deleted === 0) {
                return null;
            }
            Audit::recordOrFail(self::AUDIT_CLEARED, [
                'site_id' => null,
                'actor_label' => 'console',
                'meta' => ['before' => $before?->version],
            ]);

            return $before->version ?? '';
        });

        if ($cleared === null) {
            $this->info('No writing guide is set. Nothing was changed.');

            return self::SUCCESS;
        }
        $this->info('Writing guide cleared'.($cleared !== '' ? " (it was version {$cleared})" : '').': AI translation now works without one.');

        return self::SUCCESS;
    }

    /**
     * The guide set now, read under a lock held until the transaction ends: writers queue on an advisory
     * lock taken first (a row lock locks nothing while no row exists), and on the row's lock too.
     */
    private function lockedCurrent(): ?WritingGuide
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['platform_settings:'.WritingGuide::GROUP.':'.WritingGuide::KEY]);

        return WritingGuide::fromValue(
            DB::table('platform_settings')->where('group_name', WritingGuide::GROUP)->where('key', WritingGuide::KEY)->lockForUpdate()->value('value'),
        );
    }
}
