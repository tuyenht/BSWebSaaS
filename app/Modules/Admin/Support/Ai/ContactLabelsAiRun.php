<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Admin\Support\Locales;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlainText;
use App\Modules\Theme\Chrome\FloatingContact;

/**
 * «Dịch» on «Nút liên hệ nổi»: the hover labels of the website's default language, translated into ONE
 * other language, for the channels whose label is still blank there. Nothing is stored: the labels go into
 * the form, as the member's own typing would. The call, and how its words are held, charged and given back:
 * FormTextsAiRun, one slot per language as a job.
 *
 * Refused with nothing sent and nothing charged: AI off, nothing to translate, a label over the field's own
 * length (FloatingContact::MAX_LABEL) or more labels than a website keeps channels.
 *
 * An answer is plain text on one line, without markup. One longer than the field is not kept and not
 * charged, and its channel is named in `long`: a label cut at its 40th character would stand half said on the website,
 * and the field itself refuses a longer one rather than cutting it.
 *
 * `stop`: the next language would be refused or fail the same way, so a run of several ends here.
 *
 * The caller authorizes first. Runs in the current site's tenant context. Holds no state.
 *
 * @phpstan-type Result array{texts: array<string, string>, words: int, long: list<string>, state: array{used: int, limit: int, left: int, from_lots: int, lots_left: int}|null, message: string, stop: bool}
 */
final readonly class ContactLabelsAiRun
{
    public function __construct(private FormTextsAiRun $texts) {}

    /**
     * @param  array<string, string>  $source  the default language's labels to translate, by channel (none blank)
     * @return Result
     */
    public function run(array $source, string $from, string $to): array
    {
        if (! AiGateway::enabled(AiTask::Translate)) {
            return self::refuse(__('entries.ai.off'));
        }
        if ($source === []) {
            return self::refuse(__('admin.fc.ai_none'), stop: false);
        }
        if (count($source) > FloatingContact::MAX_CHANNELS || max(array_map(mb_strlen(...), $source)) > FloatingContact::MAX_LABEL) {
            return self::refuse(__('admin.fc.ai_too_long', ['lang' => Cast::string(Locales::label($from))]));
        }
        $long = [];
        $result = $this->texts->run($source, $from, $to, 'floating-contact:'.$to, static function (string $answer, string $channel) use (&$long): string {
            $label = PlainText::label(PlainText::withoutTags($answer));
            if (mb_strlen($label) > FloatingContact::MAX_LABEL) {
                $long[] = $channel;

                return '';
            }

            return PlainText::hasVisible($label) ? $label : '';
        });

        return match ($result['why']) {
            'done' => ['texts' => $result['texts'], 'words' => $result['words'], 'long' => $long, 'state' => $result['state'], 'message' => '', 'stop' => false],
            // every answer was too long: this language stays blank, another one may still fit. The call cost money
            // and charged nothing, so it counts toward the website's pause like any other such call
            'failed' => $long !== []
                ? ['texts' => [], 'words' => 0, 'long' => $long, 'state' => null, 'message' => '', 'stop' => false]
                : self::refuse(__('entries.ai.err_failed')),
            'short' => self::refuse($result['state'] === null || $result['state']['left'] <= 0 ? AiWordsShort::out() : AiWordsShort::tooFew(max(1, AiWordQuota::words(array_values($source))), $result['state']), $result['state']),
            'expiring' => self::refuse(__(AiWordsShort::expiringKey())),
            'held' => self::refuse(__('entries.ai.err_held')),
            'busy' => self::refuse(__('entries.ai.err_busy')),
            'paused' => self::refuse(__('admin.int.cn.ai_paused')),
        };
    }

    /**
     * @param  array{used: int, limit: int, left: int, from_lots: int, lots_left: int}|null  $state
     * @return Result
     */
    private static function refuse(mixed $message, ?array $state = null, bool $stop = true): array
    {
        return ['texts' => [], 'words' => 0, 'long' => [], 'state' => $state, 'message' => Cast::string($message), 'stop' => $stop];
    }
}
