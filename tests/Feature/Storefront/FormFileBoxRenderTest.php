<?php

declare(strict_types=1);

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Forms\Components\FormComponent;
use App\Modules\Forms\Models\Form;
use App\Modules\Shared\Support\PreviewMode;
use App\Modules\Tenancy\Context\Tenancy;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/*
 * What the server draws for a file field: the browser's own box, seen and usable as it is, and beside it, hidden,
 * the drop frame and the words resources/js/sf-lead-files.js shows. A form that requires a CV also carries the line
 * that says what its main button waits for; a form without a file field carries none of it.
 */

beforeEach(function (): void {
    seedTenancy();
    Cache::flush();
    DB::connection('pgsql_admin')->statement('truncate site_settings, platform_settings, audit_logs restart identity cascade');
    config(['services.turnstile.secret_key' => '', 'services.turnstile.site_key' => '', 'forms.file_kinds' => ['cad', 'cv', 'img'], 'forms.file_max_mb' => 10]);
    enableFormAttachments(1);
});

/** Site 1's page /tuyen-dung with the form: a name, a file field of $kind (none when null), the consent box. */
function ffbPage(?string $kind = 'cv', bool $required = true, int $max = 1): void
{
    app(Tenancy::class)->enter(1, function () use ($kind, $required, $max): void {
        $form = Form::query()->create(['key' => 'ung-tuyen', 'name' => ['vi' => 'Ứng tuyển'], 'status' => 'active', 'notify_emails' => []]);
        $form->fields()->create(['key' => 'name', 'type' => 'text', 'label' => ['vi' => 'Họ tên'], 'is_required' => true, 'sort_order' => 1]);
        if ($kind !== null) {
            $form->fields()->create(['key' => 'tep', 'type' => 'file', 'label' => ['vi' => 'Tệp'], 'is_required' => $required, 'sort_order' => 2,
                'options' => ['accept' => $kind], 'validation' => ['max_files' => $max, ...($kind === 'cv' ? ['keep_months' => 6] : [])]]);
        }
        $form->fields()->create(['key' => 'consent', 'type' => 'checkbox', 'label' => ['vi' => 'Tôi đồng ý.'], 'is_required' => true, 'sort_order' => 9]);

        $entry = Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => now()]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Tuyển dụng', 'slug' => 'tuyen-dung', 'status' => 'published',
            'body' => ['blocks' => [['type' => 'form', 'props' => ['form_key' => 'ung-tuyen']]]]]);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/tuyen-dung', 'entry_id' => $entry->id]);
    });
}

function ffbSection(string $html): Element
{
    $section = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('section.lead-form');

    return $section ?? throw new RuntimeException('The page has no form section.');
}

function ffbText(Element $in, string $selector): ?string
{
    $found = $in->querySelector($selector);

    return $found === null ? null : trim((string) preg_replace('/\s+/u', ' ', (string) $found->textContent));
}

it('draws a CV field as the browser\'s own box, with the frame and the words for the script beside it, hidden', function (): void {
    ffbPage();
    $section = ffbSection((string) $this->get('http://a.test/tuyen-dung')->assertOk()->getContent());
    $pick = $section->querySelector('.lead-form__pick');
    $input = $pick?->querySelector('input[type="file"]');

    expect($input?->getAttribute('name'))->toBe('tep[]')
        ->and($input?->getAttribute('accept'))->toBe('.pdf,.doc,.docx')
        ->and($input?->hasAttribute('required'))->toBeTrue()
        ->and($input?->hasAttribute('disabled'))->toBeFalse()
        ->and($input?->getAttribute('aria-describedby'))->toBe($input?->id.'--files')
        ->and($pick?->classList->contains('lead-form__pick--on'))->toBeFalse()
        ->and($pick?->hasAttribute('data-cv'))->toBeTrue()
        ->and($pick?->getAttribute('data-max'))->toBe('1')
        ->and($pick?->getAttribute('data-bytes'))->toBe((string) (10 * 1024 * 1024))
        ->and($pick?->getAttribute('data-wrong'))->toBe('Tệp «:name» không phải CV hợp lệ. Chỉ nhận PDF, DOC, DOCX tối đa 10 MB.')
        ->and($pick?->querySelector('.lead-form__drop')?->hasAttribute('hidden'))->toBeTrue()
        ->and($pick?->querySelector('.lead-form__drop')?->getAttribute('for'))->toBe($input?->id)
        ->and($pick?->querySelector('.lead-form__chosen')?->hasAttribute('hidden'))->toBeTrue()
        ->and(ffbText($section, '.lead-form__drop'))->toBe('Chọn tệp CV hoặc kéo thả vào đây')
        ->and(ffbText($section, '.lead-form__swap'))->toBe('Đổi tệp')
        ->and($section->querySelector('#'.$input?->id.'--wrong')?->hasAttribute('hidden'))->toBeTrue();
});

it('keeps the main button on until the script runs, and says what it waits for only where a CV is required', function (?string $kind, bool $required, bool $line): void {
    ffbPage($kind, $required);
    $section = ffbSection((string) $this->get('http://a.test/tuyen-dung')->assertOk()->getContent());
    $need = $section->querySelector('.lead-form__need');

    expect($section->querySelector('.lead-form__submit')?->hasAttribute('aria-disabled'))->toBeFalse()
        ->and($need !== null)->toBe($line);
    if ($line) {
        expect($need?->textContent)->toBe('')
            ->and($need?->hasAttribute('role'))->toBeFalse()
            ->and($need?->getAttribute('data-both'))->toBe('Chọn CV và tích ô đồng ý để gửi.');
    }
})->with([
    'a required CV' => ['cv', true, true],
    'an optional CV' => ['cv', false, false],
    'a required drawing' => ['cad', true, false],
    'no file field' => [null, false, false],
]);

it('speaks of a file, not of a CV, in a field of another kind, and takes several', function (): void {
    ffbPage('img', max: 3);
    $section = ffbSection((string) $this->get('http://a.test/tuyen-dung')->assertOk()->getContent());
    $pick = $section->querySelector('.lead-form__pick');

    expect(ffbText($section, '.lead-form__drop'))->toBe('Chọn tệp hoặc kéo thả vào đây')
        ->and($pick?->hasAttribute('data-cv'))->toBeFalse()
        ->and($pick?->getAttribute('data-max'))->toBe('3')
        ->and($pick?->querySelector('input')?->hasAttribute('multiple'))->toBeTrue()
        ->and($pick?->getAttribute('data-wrong'))->toBe('Tệp «:name» không đúng loại. Chỉ nhận JPG, JPEG, PNG tối đa 10 MB.');
});

it('draws nothing of the file box in a form without a file field', function (): void {
    ffbPage(null);

    expect($this->get('http://a.test/tuyen-dung')->assertOk()->getContent())
        ->toContain('lead-form__submit')
        ->not->toContain('lead-form__pick')
        ->not->toContain('--wrong')
        ->not->toContain('multipart/form-data');
});

it('shows the frame in the admin\'s preview, where no script runs, with the box switched off', function (): void {
    ffbPage();
    $section = ffbSection(app(Tenancy::class)->enter(1, function (): string {
        PreviewMode::enable(request());

        return (string) view('theme::sections.form', (new FormComponent)->data(['form_key' => 'ung-tuyen']));
    }));

    expect($section->querySelector('.lead-form__pick--on .lead-form__drop')?->hasAttribute('hidden'))->toBeFalse()
        ->and($section->querySelector('input[type="file"]')?->hasAttribute('disabled'))->toBeTrue()
        ->and($section->querySelector('.lead-form__need'))->toBeNull();
});

it('heads the thank-you card with the CV received, only while the sentence is the platform\'s own and every file came through', function (?string $kind, ?string $own, int $missed, string $title, bool $required = true): void {
    ffbPage($kind, required: $required);
    $html = $this->withCookie((string) config('session.cookie'), 'visitor')
        ->withSession(['form_success' => $own ?? __('forms.submit_success', locale: 'vi'), 'form_success_key' => 'ung-tuyen', 'form_files_missed' => $missed])
        ->get('http://a.test/tuyen-dung')->assertOk()->getContent();

    expect(ffbText(ffbSection((string) $html), '.lead-form__sent-title'))->toBe($title);
})->with([
    'the platform\'s sentence' => ['cv', null, 0, 'Đã nhận hồ sơ của bạn.'],
    'the website\'s own sentence' => ['cv', 'Cảm ơn anh/chị đã ứng tuyển.', 0, 'Đã gửi thành công'],
    'a file did not come through' => ['cv', null, 1, 'Đã gửi thành công'],
    'a CV that may be left out' => ['cv', null, 0, 'Đã gửi thành công', false],
    'a form with another kind of file' => ['img', null, 0, 'Đã gửi thành công'],
    'a form without a file' => [null, null, 0, 'Đã gửi thành công'],
]);
