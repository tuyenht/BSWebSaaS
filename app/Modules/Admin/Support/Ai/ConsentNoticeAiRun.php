<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Admin\Support\Locales;
use App\Modules\Admin\Support\Settings\ConsentNoticeWords;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Support\Cast;

/**
 * «Dịch từ <ngôn ngữ mặc định> (AI)» of the cookie notice (Cài đặt › Tích hợp, board c-dong-y-cookie
 * 5/5b): the editor's words of the default language, translated into ONE other language, for the parts
 * of that language that are still blank (a part the member wrote is never replaced). Nothing is
 * published: the words go into the form, as the member's own typing would.
 *
 * Refused with nothing sent and nothing charged: AI off, nothing to translate, more characters than the
 * block's fields hold (MAX_CHARS). The call itself, and how its words are held, charged and given back:
 * FormTextsAiRun, one slot per language as a job.
 *
 * The caller authorizes first. Runs in the current site's tenant context. Holds no state.
 *
 * @phpstan-type Result array{texts: array<string, string>, failed: bool, message: string, left: int|null}
 */
final readonly class ConsentNoticeAiRun
{
    /**
     * The most characters one call sends: what the block's five fields hold together (60 + 280 + 3 × 20,
     * ConsentNoticeSettings::FIELDS), so a caller that skipped their lengths still sends no more.
     */
    public const int MAX_CHARS = 400;

    public function __construct(private FormTextsAiRun $texts) {}

    /**
     * The sentence for a month with too few AI words left: only a member who may buy more
     * (AiWordsShort::mayBuy(), or the caller's own answer to it) is told to; anyone else is told whom to ask.
     */
    public static function outMessage(?bool $mayBuy = null): string
    {
        return Cast::string(__($mayBuy ?? AiWordsShort::mayBuy() ? 'admin.int.cn.ai_out' : 'admin.int.cn.ai_out_ask'));
    }

    /**
     * @param  array<string, string>  $source  the default language's words to translate, by part (none blank)
     * @return Result the translated words by part when `failed` is false and `texts` is not empty
     */
    public function run(array $source, string $from, string $to): array
    {
        if (! AiGateway::enabled(AiTask::Translate)) {
            return self::refuse(__('admin.int.cn.ai_off', ['lang' => Cast::string(Locales::label($to))]));
        }
        if ($source === []) {
            return self::refuse(__('admin.int.cn.ai_nothing', ['lang' => Cast::string(Locales::label($from))]));
        }
        if (array_sum(array_map(mb_strlen(...), $source)) > self::MAX_CHARS) {
            return self::refuse(__('admin.int.cn.ai_too_long', ['lang' => Cast::string(Locales::label($from))]));
        }
        $result = $this->texts->run($source, $from, $to, 'consent-notice:'.$to, ConsentNoticeWords::trim(...));

        return match ($result['why']) {
            'done' => ['texts' => $result['texts'], 'failed' => false, 'left' => $result['state']['left'] ?? null, 'message' => ''],
            'failed' => self::failed(),
            'short' => self::refuse(self::outMessage(), $result['state']['left'] ?? null),
            'expiring' => self::refuse(__(AiWordsShort::expiringKey())),
            'held' => self::refuse(__('entries.ai.err_held')),
            'busy' => self::refuse(__('entries.ai.err_busy')),
            'paused' => self::refuse(__('admin.int.cn.ai_paused')),
        };
    }

    /** @return Result */
    private static function failed(): array
    {
        return ['texts' => [], 'failed' => true, 'message' => Cast::string(__('admin.int.cn.ai_failed')), 'left' => null];
    }

    /** @return Result */
    private static function refuse(mixed $message, ?int $left = null): array
    {
        return ['texts' => [], 'failed' => false, 'message' => Cast::string($message), 'left' => $left];
    }
}
