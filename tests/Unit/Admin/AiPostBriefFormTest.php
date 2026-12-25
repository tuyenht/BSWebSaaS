<?php

use App\Modules\Admin\Support\Ai\AiPostBriefForm;
use App\Modules\Shared\Ai\Writing\PostBriefFault;
use App\Modules\Shared\Ai\Writing\PostBriefLimits;
use App\Modules\Shared\Ai\Writing\PostExtra;
use App\Modules\Shared\Ai\Writing\PostKind;
use App\Modules\Shared\Ai\Writing\StyleRule;

/*
 * The writing panel's form: whatever the browser sends becomes a brief the server can judge, and no text a
 * person typed is changed or lost on the way.
 */

it('starts from what each kind starts from, and every such brief is within the limits', function (PostKind $kind): void {
    $form = AiPostBriefForm::blank('Chọn thép', $kind);
    $brief = AiPostBriefForm::brief($form, 'vi');

    expect(AiPostBriefForm::read($form))->toBe([...$form, 'extras' => AiPostBriefForm::read($form)['extras']])
        ->and($brief->kind)->toBe($kind)
        ->and($brief->audience)->toBe($kind->defaultAudience())
        ->and($brief->tone)->toBe($kind->defaultTone())
        ->and($brief->length)->toBe($kind->defaultLength())
        ->and($brief->extras)->toEqualCanonicalizing($kind->defaultExtras())
        ->and($brief->rules)->toEqualCanonicalizing($kind->defaultRules())
        ->and(new PostBriefLimits()->problem($brief))->toBeNull();
})->with(PostKind::cases());

it('keeps the texts and takes the choices of another kind', function (): void {
    $form = [...AiPostBriefForm::blank('Chọn thép'), 'notes' => " ý riêng \n", 'keyword' => 'thép', 'references' => ['tài liệu'], 'audience' => 'scholar'];
    $news = AiPostBriefForm::withKind($form, PostKind::News);

    expect($news['notes'])->toBe(" ý riêng \n")
        ->and($news['topic'])->toBe('Chọn thép')
        ->and($news['references'])->toBe(['tài liệu'])
        ->and($news['audience'])->toBe('retail')
        ->and($news['extras'])->toEqualCanonicalizing(array_column(PostKind::News->defaultExtras(), 'value'));
});

it('gives anything the browser sends the form\'s shape', function (): void {
    $form = AiPostBriefForm::read([
        'topic' => ['x'], 'kind' => 'seo', 'audience' => 7, 'tone' => 'loud', 'length' => null, 'keyword' => 'a',
        'further' => ['b', 3, ['c']], 'extras' => ['cta', 'cta', 'nope', 'tldr'], 'rules' => 'cliche',
        'links' => ['x', ['title' => 'no address'], ['url' => 'https://a.vn', 'title' => 9, 'id' => 5]], 'references' => null, 'more' => 1,
    ]);

    expect($form)->toBe([
        'topic' => '', 'kind' => 'guide', 'audience' => 'retail', 'tone' => 'pro', 'length' => 'med', 'keyword' => 'a',
        'further' => ['b'], 'extras' => ['tldr', 'cta'], 'rules' => [], 'notes' => '',
        'links' => [['url' => 'https://a.vn', 'title' => '']], 'references' => [], 'samples' => null, 'site_voice' => null,
    ]);
});

it('drops a part the kind does not offer', function (): void {
    $brief = AiPostBriefForm::brief(['topic' => 'Tin', 'kind' => 'news', 'extras' => ['tbl', 'src']], 'vi');

    expect($brief->extras)->toBe([PostExtra::Sources]);
});

it('leaves a text over its limit whole, for the limit to name it', function (): void {
    $long = str_repeat('a', 301);
    $brief = AiPostBriefForm::brief(AiPostBriefForm::blank($long), 'vi');
    $problem = new PostBriefLimits()->problem($brief);

    expect($brief->topic)->toBe($long)
        ->and($problem?->field)->toBe('topic')
        ->and($problem?->fault)->toBe(PostBriefFault::TooLong);
});

it('takes a stored brief back into the form', function (): void {
    $form = [...AiPostBriefForm::blank('Chọn thép', PostKind::Blog), 'further' => ['thép hộp'], 'notes' => 'ý', 'links' => [['url' => 'https://a.vn/x', 'title' => 'A']], 'references' => ['tài liệu'], 'rules' => [StyleRule::NoHype->value]];

    // a stored brief names the posts it learned from and whether the website's notes counted: neither is open any more
    expect(AiPostBriefForm::fromStorage(AiPostBriefForm::brief($form, 'vi', 'An Vinh', ['Cơ khí'])->toStorage()))->toBe([...$form, 'samples' => [], 'site_voice' => false])
        ->and(AiPostBriefForm::fromStorage(AiPostBriefForm::brief($form, 'vi', samples: ['01JZZZZZZZZZZZZZZZZZZZZZZZ'], siteVoice: true)->toStorage()))
        ->toBe([...$form, 'samples' => ['01JZZZZZZZZZZZZZZZZZZZZZZZ'], 'site_voice' => true]);
});

it('takes the posts to learn from as ulids alone, each once and three at most, and never from the form into the brief', function (): void {
    $ulids = array_map(static fn (int $i): string => '01JZZZZZZZZZZZZZZZZZZZZZZ'.$i, range(1, 5));
    $form = AiPostBriefForm::read(['samples' => ['12', $ulids[0], $ulids[0], ['x'], "' or 1=1", ...$ulids], 'site_voice' => 'yes']);

    expect($form['samples'])->toBe(array_slice($ulids, 0, 3))
        ->and($form['site_voice'])->toBeNull()
        ->and(AiPostBriefForm::read(['samples' => 'all'])['samples'])->toBeNull()
        // what the browser names is asked of the server first: the brief holds only what its caller read again
        ->and(AiPostBriefForm::brief($form, 'vi')->samples)->toBe([]);
});

it('tells an address from a text, and takes neither a keyword nor an address twice', function (): void {
    $form = AiPostBriefForm::blank('Chọn thép');
    foreach (['  https://a.vn/x#mot ', 'https://A.vn/x', 'Xem https://b.vn nhé', '', 'javascript:alert(1)', 'https://'] as $material) {
        $form = AiPostBriefForm::withMaterial($form, $material);
    }
    foreach (['Thép hộp', ' thép HỘP ', '  '] as $keyword) {
        $form = AiPostBriefForm::withKeyword($form, $keyword);
    }

    expect(array_column($form['links'], 'url'))->toBe(['https://a.vn/x#mot', 'https://'])
        ->and($form['references'])->toBe(['Xem https://b.vn nhé', 'javascript:alert(1)'])
        ->and($form['further'])->toBe(['Thép hộp'])
        ->and(new PostBriefLimits()->problem(AiPostBriefForm::brief($form, 'vi'))?->field)->toBe('links');
});
