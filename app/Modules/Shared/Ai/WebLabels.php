<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

use Normalizer;

/**
 * The platform's list of usual website labels: what a navigation page called «Giới thiệu» is called
 * on a website in another language ("About Us", not "Introduction"). TextTranslationAgent passes the
 * labels matching a navigation page's title to the AI as PREFERRED wording, never forced: the AI may
 * still choose otherwise when the page is about something else, and the editor can change the result.
 *
 * Generic web words only (no brand, no tenant), keyed by source and target language. A title matches
 * when it is the label as a whole, ignoring case, spacing, a final full stop or colon, and «và» written
 * as «&». A pair that is not listed simply gets no hint: the prompt's rule still asks for the usual
 * label of the target language. Pure functions; no state.
 */
final class WebLabels
{
    /** @var array<string, array<string, array<string, string>>> source language → target language → label (as key()) → usual label */
    private const array LABELS = [
        'vi' => [
            'en' => [
                'trang chủ' => 'Home',
                'giới thiệu' => 'About Us',
                'giới thiệu công ty' => 'About Us',
                'về chúng tôi' => 'About Us',
                'liên hệ' => 'Contact',
                'liên hệ với chúng tôi' => 'Contact Us',
                'tuyển dụng' => 'Careers',
                'cơ hội nghề nghiệp' => 'Careers',
                'hồ sơ năng lực' => 'Company Profile',
                'hồ sơ năng lực & tài liệu' => 'Company Profile & Downloads',
                'hồ sơ công ty' => 'Company Profile',
                'năng lực' => 'Capabilities',
                'năng lực sản xuất' => 'Manufacturing Capabilities',
                'nhà xưởng & máy móc' => 'Facilities & Equipment',
                'nhà xưởng & thiết bị' => 'Facilities & Equipment',
                'chứng chỉ & thành tựu' => 'Certifications & Awards',
                'chính sách bảo mật' => 'Privacy Policy',
                'chính sách quyền riêng tư' => 'Privacy Policy',
                'điều khoản sử dụng' => 'Terms of Use',
                'chính sách đổi trả' => 'Returns Policy',
                'chính sách vận chuyển' => 'Shipping Policy',
                'chính sách bảo hành' => 'Warranty Policy',
                'hướng dẫn mua hàng' => 'How to Order',
                'câu hỏi thường gặp' => 'FAQ',
                'sản phẩm' => 'Products',
                'dịch vụ' => 'Services',
                'dự án' => 'Projects',
                'dự án tiêu biểu' => 'Featured Projects',
                'tin tức' => 'News',
                'tin tức & sự kiện' => 'News & Events',
                'đối tác' => 'Partners',
                'khách hàng' => 'Clients',
                'khách hàng & đối tác' => 'Clients & Partners',
                'thư viện ảnh' => 'Gallery',
                'tầm nhìn & sứ mệnh' => 'Vision & Mission',
                'lịch sử phát triển' => 'Our History',
                'đội ngũ' => 'Our Team',
                'ban lãnh đạo' => 'Leadership',
                'cảm ơn' => 'Thank You',
                'cảm ơn bạn' => 'Thank You',
                'tải tài liệu' => 'Downloads',
            ],
        ],
    ];

    /**
     * The usual labels in $to for those of $titles that are a listed label in $from, by title.
     *
     * @param  list<string>  $titles
     * @return array<string, string>
     */
    public static function for(array $titles, string $from, string $to): array
    {
        $labels = self::LABELS[self::language($from)][self::language($to)] ?? [];
        $found = [];
        foreach ($titles as $title) {
            $label = $labels[self::key($title)] ?? null;
            if ($label !== null) {
                $found[$title] = $label;
            }
        }

        return $found;
    }

    /** A title as the list writes it: composed letters, lower case, «và» as «&», one space, no final «.» or «:». */
    public static function key(string $title): string
    {
        $composed = Normalizer::normalize($title, Normalizer::FORM_C);
        $text = mb_strtolower(is_string($composed) ? $composed : $title);
        $text = (string) preg_replace('/\s+/u', ' ', $text);
        $text = (string) preg_replace('/ (và|and) /u', ' & ', $text);

        return trim(rtrim(trim($text), '.:'));
    }

    /** The language of a code without its region or script (`en` for `en-US`). */
    private static function language(string $code): string
    {
        return strtolower(explode('-', str_replace('_', '-', $code))[0]);
    }
}
