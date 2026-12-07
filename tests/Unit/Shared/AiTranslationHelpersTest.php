<?php

use App\Modules\Shared\Ai\TranslatedMarkup;
use App\Modules\Shared\Ai\WebLabels;

/*
 * The two pure helpers of AI translation: the platform's usual website labels (preferred wording for
 * a navigation page's title) and the guard that puts a formatted text's markup back as it was, but
 * for the values of its alt, title and aria-label attributes.
 */

it('finds the usual English label of a navigation title, whatever its case, spacing or «và»', function (): void {
    expect(WebLabels::for(['Giới thiệu', 'LIÊN HỆ', 'Nhà xưởng  và máy móc', 'Hồ sơ năng lực.', 'Giới thiệu sản phẩm mới'], 'vi', 'en'))->toBe([
        'Giới thiệu' => 'About Us',
        'LIÊN HỆ' => 'Contact',
        'Nhà xưởng  và máy móc' => 'Facilities & Equipment',
        'Hồ sơ năng lực.' => 'Company Profile',
    ])
        // a region in the code reads the language's list; a pair with no list gives no hint
        ->and(WebLabels::for(['Tuyển dụng'], 'vi', 'en-GB'))->toBe(['Tuyển dụng' => 'Careers'])
        ->and(WebLabels::for(['Tuyển dụng'], 'vi', 'ko'))->toBe([])
        ->and(WebLabels::for(['About Us'], 'en', 'vi'))->toBe([]);
});

it('matches a title typed with combining marks (a Mac keyboard)', function (): void {
    $decomposed = Normalizer::normalize('Giới thiệu', Normalizer::FORM_D);

    expect(WebLabels::for([(string) $decomposed], 'vi', 'en'))->toBe([(string) $decomposed => 'About Us']);
});

it('takes the translated alt, title and aria-label and puts every other attribute back as it was', function (): void {
    $source = '<p>Xưởng <img data-media-id="5" data-size="md" alt="Máy phay CNC"> <a href="/lien-he" title="Gọi ngay" aria-label="Liên hệ">liên hệ</a></p>';
    $answer = '<p>Workshop <img data-media-id="9" data-size="sm" alt="CNC milling machine" onerror="x()"> <a href="https://evil.test/" title=\'Call "now"\' aria-label="Contact">contact</a></p>';

    expect(TranslatedMarkup::keep($source, $answer))->toBe(
        '<p>Workshop <img data-media-id="5" data-size="md" alt="CNC milling machine"> <a href="/lien-he" title="Call &quot;now&quot;" aria-label="Contact">contact</a></p>'
    );
});

it('keeps the source value of an attribute the answer emptied or dropped', function (): void {
    expect(TranslatedMarkup::keep('<img data-media-id="5" alt="Máy phay" title="Ảnh">', '<img data-media-id="5" alt="">'))
        ->toBe('<img data-media-id="5" alt="Máy phay" title="Ảnh">');
});

it('leaves an answer whose tags are not the source\'s, and plain text, as they came', function (): void {
    expect(TranslatedMarkup::keep('<p>Một <strong>hai</strong></p>', '<p>One two</p>'))->toBe('<p>One two</p>')
        ->and(TranslatedMarkup::keep('<p>Một</p>', '<div>One</div>'))->toBe('<div>One</div>')
        ->and(TranslatedMarkup::keep('Giới thiệu', 'About Us'))->toBe('About Us')
        // a value holding what looks like another attribute is read whole
        ->and(TranslatedMarkup::keep('<img alt="a title=b" data-media-id="5">', '<img alt="x title=y" data-media-id="6">'))
        ->toBe('<img alt="x title=y" data-media-id="5">');
});
