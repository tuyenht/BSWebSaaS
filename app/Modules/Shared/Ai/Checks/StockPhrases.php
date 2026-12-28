<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Checks;

use App\Modules\Shared\Ai\Content\TranslationRules;

/** Phrases that say nothing and mark a text as written by a machine, by language. In small letters. */
final class StockPhrases
{
    private const array PHRASES = [
        'vi' => [
            'trong thời đại ngày nay', 'trong thời đại hiện nay', 'trong thời đại công nghệ', 'trong thời đại số', 'trong thế giới hiện đại',
            'trong bối cảnh hiện nay', 'trong cuộc sống hiện đại', 'không thể phủ nhận', 'giải pháp toàn diện', 'giải pháp hoàn hảo', 'hơn bao giờ hết',
            'đóng vai trò vô cùng quan trọng', 'đóng vai trò then chốt', 'hãy cùng khám phá', 'hãy cùng tìm hiểu', 'mở ra kỷ nguyên mới',
            'nâng tầm trải nghiệm', 'đưa lên một tầm cao mới', 'không chỉ dừng lại ở đó', 'điều quan trọng cần lưu ý là',
        ],
        'en' => [
            "in today's world", "in today's modern world", "in today's fast-paced world", "in today's digital age", 'in the ever-evolving',
            'it cannot be denied', 'a comprehensive solution', 'it is important to note that', "it's important to note that", 'it is worth noting that',
            "it's worth noting that", 'delve into', 'plays a crucial role', 'plays a vital role', 'plays a pivotal role', 'look no further',
            'unlock the power of', 'unlock the potential of', 'to the next level', 'game-changer', 'more than ever before', "let's explore",
        ],
    ];

    /** @return list<string> none for a language with no list */
    public static function in(string $language): array
    {
        return self::PHRASES[TranslationRules::base($language)] ?? [];
    }
}
