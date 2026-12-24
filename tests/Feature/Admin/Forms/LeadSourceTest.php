<?php

use App\Modules\Admin\Livewire\Forms\Inbox;
use App\Modules\Admin\Support\Leads\LeadCsvExport;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Storefront\Tracking\Leads\LeadAttribution;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * «Khách đến từ đâu» of a contact, and the six columns it adds to the downloaded file: the ad
 * platform's name (never its click id) and the campaign tags of the page the contact was sent from
 * (lead_attributions, one row per contact).
 */

const SOURCE_EVENT_ID = '7b0c6a2e-9a51-4f4f-8f54-2f1f6f0c9d11';

/** Everything a stored row holds that the screen and the file must never carry. */
const SOURCE_SECRETS = ['GCLID-secret-123', 'FBCLID-secret-456', 'TTCLID-secret-789', SOURCE_EVENT_ID, '/bang-gia-bi-mat'];

beforeEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    DB::connection('pgsql_admin')->table('site_modules')->insert([
        ['site_id' => 1, 'module_key' => 'contacts', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
        ['site_id' => 2, 'module_key' => 'contacts', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
});

function sourceManager(): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'admin', ['forms.view', 'forms.manage']));

    return $user->fresh() ?? $user;
}

/**
 * A contact of $site, with its source row when $source is given.
 *
 * @param  array<string, mixed>|null  $source  columns of lead_attributions; last_touch as an array
 */
function sourceLead(string $name, ?array $source = null, int $site = 1): FormSubmission
{
    return app(Tenancy::class)->enter($site, function () use ($name, $source, $site): FormSubmission {
        $form = Form::query()->firstOrCreate(['key' => 'contact'], ['name' => ['vi' => 'Liên hệ'], 'status' => 'active']);
        $lead = FormSubmission::query()->create([
            'form_id' => $form->id, 'name' => $name, 'status' => 'new',
            'data' => ['name' => $name, 'message' => 'Xin báo giá'],
        ]);
        if ($source !== null) {
            LeadAttribution::query()->insert([
                'site_id' => $site, 'form_submission_id' => $lead->id, 'event_id' => SOURCE_EVENT_ID, 'consent_ads' => true,
                ...$source,
                'last_touch' => json_encode($source['last_touch'] ?? (object) [], JSON_THROW_ON_ERROR),
            ]);
        }

        return $lead;
    });
}

/** @return array<string, mixed> an ad click with every campaign tag */
function sourceAd(string $clickColumn = 'gclid'): array
{
    $ids = ['gclid' => 'GCLID-secret-123', 'fbclid' => 'FBCLID-secret-456', 'ttclid' => 'TTCLID-secret-789'];

    return [$clickColumn => $ids[$clickColumn], 'last_touch' => [
        'utm_campaign' => 'khuyen-mai-may-cnc-thang-12', 'utm_source' => 'google', 'utm_medium' => 'cpc',
        'utm_term' => 'máy phay cnc', 'utm_content' => 'banner-a', 'path' => '/bang-gia-bi-mat',
    ]];
}

/** Each of $values is absent: one expectation per value (a negated toContain of several passes when one is missing). */
function sourceAbsent(string $text, string ...$values): void
{
    foreach ($values as $value) {
        expect($text)->not->toContain($value);
    }
}

/** The page of the inbox with $lead open. */
function sourcePage(User $user, ?FormSubmission $lead = null): string
{
    return app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($user)
        ->test(Inbox::class, $lead === null ? [] : ['ulid' => $lead->ulid])->html());
}

/** The «Khách đến từ đâu» section of a page. */
function sourceSection(string $html): string
{
    expect(preg_match('#<section[^>]*aria-labelledby="kl-src-h".*?</section>#s', $html, $found))->toBe(1);

    return $found[0];
}

/** @return list<string> the words of the section, one per element, in order */
function sourceWords(string $html): array
{
    $text = preg_replace('/<!--.*?-->/s', '', sourceSection($html));
    $text = preg_replace('/<[^>]+>/', "\n", (string) $text);

    return array_values(array_filter(array_map(trim(...), explode("\n", html_entity_decode((string) $text, ENT_QUOTES))), fn (string $line): bool => $line !== ''));
}

/** @return list<list<string>> the downloaded file's lines, split into cells */
function sourceCsv(User $user, string &$raw = '', string $search = ''): array
{
    $out = fopen('php://memory', 'w+b');
    app(LeadCsvExport::class)->write(1, ['tab' => 'all', 'search' => $search, 'forms' => [], 'when' => '', 'from' => '', 'to' => ''], 'vi', $out);
    rewind($out);
    $raw = mb_convert_encoding(substr((string) stream_get_contents($out), 2), 'UTF-8', 'UTF-16LE');
    $handle = fopen('php://memory', 'r+');
    fwrite($handle, $raw);
    rewind($handle);
    $rows = [];
    while (($row = fgetcsv($handle, null, "\t", '"', '')) !== false) {
        $rows[] = array_map(strval(...), $row);
    }

    return $rows;
}

it('says which platform\'s ad and which campaign, right under the time it was sent', function (): void {
    app()->setLocale('vi');
    $html = sourcePage(sourceManager(), sourceLead('Khách quảng cáo', sourceAd()));

    expect(sourceWords($html))->toBe([
        'Khách đến từ đâu',
        'Quảng cáo', 'Khách bấm từ quảng cáo Google',
        'Chiến dịch', 'khuyen-mai-may-cnc-thang-12',
        'Nguồn', 'google',
        'Cách đến', 'cpc',
        'Từ khóa', 'máy phay cnc',
        'Nội dung quảng cáo', 'banner-a',
        'Lấy từ liên kết khách bấm vào website. Tên nền tảng chỉ ghi khi khách đã đồng ý cookie quảng cáo; với Facebook, liên kết từ bài đăng thường cũng có dấu này.',
    ]);
    expect(strpos($html, 'aria-labelledby="kl-src-h"'))->toBeGreaterThan(strrpos($html, '>'.__('leads.sent_at').'</dt>'));
    sourceAbsent($html, ...SOURCE_SECRETS);
});

it('names the platform by the kind of click id it holds, calling Facebook an ad or a post', function (string $column, string $line): void {
    app()->setLocale('vi');
    $html = sourcePage(sourceManager(), sourceLead('Khách', [$column => sourceAd($column)[$column]]));

    expect(sourceWords($html))->toBe([
        'Khách đến từ đâu', 'Quảng cáo', $line,
        'Lấy từ liên kết khách bấm vào website. Tên nền tảng chỉ ghi khi khách đã đồng ý cookie quảng cáo; với Facebook, liên kết từ bài đăng thường cũng có dấu này.',
    ]);
    sourceAbsent($html, ...SOURCE_SECRETS);
})->with([
    ['gclid', 'Khách bấm từ quảng cáo Google'],
    ['fbclid', 'Khách bấm từ Facebook (quảng cáo hoặc bài đăng)'],
    ['ttclid', 'Khách bấm từ quảng cáo TikTok'],
]);

it('leaves the ad line out when only a campaign is known, and leaves empty lines out', function (): void {
    app()->setLocale('vi');
    $html = sourcePage(sourceManager(), sourceLead('Khách chiến dịch', ['last_touch' => ['utm_campaign' => 'zalo-thang-12', 'utm_source' => 'zalo', 'utm_medium' => 'social']]));

    expect(sourceWords($html))->toBe([
        'Khách đến từ đâu',
        'Chiến dịch', 'zalo-thang-12',
        'Nguồn', 'zalo',
        'Cách đến', 'social',
        'Lấy từ liên kết khách bấm vào website. Không rõ quảng cáo của nền tảng nào: liên kết không đến từ quảng cáo, hoặc khách chưa đồng ý cookie quảng cáo.',
    ]);
});

it('says nothing came with the message when there is no row, or a row with neither', function (?array $source): void {
    app()->setLocale('vi');
    $html = sourcePage(sourceManager(), sourceLead('Khách thường', $source));

    expect(sourceWords($html))->toBe([
        'Khách đến từ đâu',
        'Không có thông tin chiến dịch hay quảng cáo cho lần gửi này. Khách có thể đã vào thẳng website, bấm từ kết quả tìm kiếm hay một liên kết thường, hoặc đã sang trang khác trước khi gửi. Liên hệ cũ và liên hệ từng nằm trong Thư rác cũng không có thông tin này — đây không phải lỗi.',
    ]);
    sourceAbsent($html, '/bang-gia-bi-mat', SOURCE_EVENT_ID);
})->with([
    'no row' => [null],
    'a row with neither' => [['last_touch' => ['path' => '/bang-gia-bi-mat']]],
]);

it('shows what a stranger wrote as text, never as markup, and lets a long name break anywhere', function (): void {
    $hostile = '<script>alert(1)</script>"\'&'.str_repeat('x', 200);
    $html = sourcePage(sourceManager(), sourceLead('Khách lạ', ['last_touch' => ['utm_campaign' => $hostile]]));
    $section = sourceSection($html);

    expect($html)->not->toContain('<script>alert(1)</script>')
        ->and($section)->toContain(e($hostile))
        ->and($section)->toContain('[overflow-wrap:anywhere]');
});

it('never reads another website\'s source row', function (): void {
    app()->setLocale('vi');
    $lead = sourceLead('Khách của site A');
    // a row no code writes: another website's, pointing at this website's contact
    DB::connection('pgsql_admin')->table('lead_attributions')->insert([
        'site_id' => 2, 'form_submission_id' => $lead->id, 'event_id' => SOURCE_EVENT_ID,
        'gclid' => 'GCLID-secret-123', 'last_touch' => json_encode(['utm_campaign' => 'cua-website-khac']),
    ]);
    $manager = sourceManager();

    $html = sourcePage($manager, $lead);
    sourceAbsent($html, 'cua-website-khac', 'quảng cáo Google');
    expect(sourceSection($html))->toContain('không phải lỗi');

    $raw = '';
    sourceCsv($manager, $raw);
    expect($raw)->toContain('Khách của site A');
    sourceAbsent($raw, 'cua-website-khac', 'Google');
});

it('adds one statement to opening a contact, and none when the list is empty', function (): void {
    $manager = sourceManager();
    $count = function (?FormSubmission $lead) use ($manager): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        sourcePage($manager, $lead);
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        return count(array_filter($log, fn (array $q): bool => str_contains($q['query'], 'lead_attributions')));
    };

    expect($count(null))->toBe(0);
    $lead = sourceLead('Khách một', sourceAd());
    sourceLead('Khách hai', sourceAd('fbclid'));
    expect($count($lead))->toBe(1);
});

it('adds the six source columns at the end of the file, empty when nothing is stored', function (): void {
    app()->setLocale('vi');
    sourceLead('Khách quảng cáo', sourceAd());
    sourceLead('Khách thường');

    $raw = '';
    $rows = sourceCsv(sourceManager(), $raw);

    expect(array_slice($rows[0], 0, 9))->toBe([__('leads.csv_ref'), __('leads.csv_name'), __('leads.csv_email'), __('leads.csv_phone'), __('leads.csv_form'),
        __('leads.csv_page'), __('leads.csv_sent'), __('leads.csv_status'), __('leads.csv_answers')])
        ->and(array_slice($rows[0], 9))->toBe(['Quảng cáo', 'Chiến dịch', 'Nguồn', 'Cách đến', 'Từ khóa', 'Nội dung quảng cáo']);
    $byName = array_column(array_slice($rows, 1), null, 1);
    expect(array_slice($byName['Khách quảng cáo'], 9))->toBe(['Google', 'khuyen-mai-may-cnc-thang-12', 'google', 'cpc', 'máy phay cnc', 'banner-a'])
        ->and(array_slice($byName['Khách thường'], 9))->toBe(['', '', '', '', '', '']);
    sourceAbsent($raw, ...SOURCE_SECRETS);
});

it('calls Facebook an ad or a post in the file, in the language of the file', function (): void {
    sourceLead('Khách Facebook', sourceAd('fbclid'));
    $manager = sourceManager();

    foreach (['vi' => 'Facebook (quảng cáo hoặc bài đăng)', 'en' => 'Facebook (ad or post)'] as $locale => $cell) {
        app()->setLocale($locale);
        expect(sourceCsv($manager)[1][9])->toBe($cell);
    }
});

it('gives the columns to the leads a search gathers, too', function (): void {
    app()->setLocale('vi');
    sourceLead('Đinh Bảo Ngọc', sourceAd());
    sourceLead('Lý Thanh', sourceAd('ttclid'));
    $manager = sourceManager();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $raw = '';
    $rows = sourceCsv($manager, $raw, 'dinh');
    $log = DB::getQueryLog();
    DB::disableQueryLog();

    // the search gathered its leads first, so they were read by id
    expect(array_filter($log, fn (array $q): bool => str_contains($q['query'], 'any (array(select t.lead_id')))->toHaveCount(1)
        ->and(array_column(array_slice($rows, 1), 1))->toBe(['Đinh Bảo Ngọc'])
        ->and(array_slice($rows[1], 9))->toBe(['Google', 'khuyen-mai-may-cnc-thang-12', 'google', 'cpc', 'máy phay cnc', 'banner-a']);
});

it('asks the database for the platform\'s name, never for a click id, the event id or every column', function (): void {
    $lead = sourceLead('Khách quảng cáo', sourceAd());
    $manager = sourceManager();
    DB::flushQueryLog();
    DB::enableQueryLog();
    sourcePage($manager, $lead);
    sourceCsv($manager);
    $log = DB::getQueryLog();
    DB::disableQueryLog();

    $reads = array_values(array_filter(array_column($log, 'query'), fn (string $sql): bool => str_contains($sql, 'lead_attributions')));
    expect($reads)->toHaveCount(2); // the open contact, then the file
    foreach ($reads as $sql) {
        // a click id is only tested for being there: the database answers which platform it is of
        $rest = (string) preg_replace('/\b(gclid|fbclid|ttclid) is not null\b/', '', $sql);
        expect($sql)->toStartWith('select "form_submission_id", "last_touch", case when gclid is not null then ');
        sourceAbsent($rest, 'gclid', 'fbclid', 'ttclid', 'event_id', '*');
    }
});

it('keeps a campaign tag from running as a spreadsheet formula', function (): void {
    sourceLead('Khách lạ', ['last_touch' => [
        'utm_campaign' => '=HYPERLINK("http://evil.test","x")', 'utm_source' => '+cmd', 'utm_medium' => '@SUM(1+1)', 'utm_term' => '-2+3', 'utm_content' => '0123',
    ]]);
    sourceLead('Khách mã số', ['last_touch' => ['utm_campaign' => '120210123456789012', 'utm_source' => '＝1+1']]);

    $byName = array_column(array_slice(sourceCsv(sourceManager()), 1), null, 1);

    expect(array_slice($byName['Khách lạ'], 9))->toBe(['', '\'=HYPERLINK("http://evil.test","x")', "'+cmd", "'@SUM(1+1)", "'-2+3", '="0123"'])
        ->and(array_slice($byName['Khách mã số'], 9, 3))->toBe(['', '="120210123456789012"', "'＝1+1"]);
});

it('reads the sources of a whole chunk of the file in one statement, whatever its size', function (): void {
    $manager = sourceManager();
    $read = function () use ($manager): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        sourceCsv($manager);
        $log = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return [count($log), count(array_filter($log, fn (string $sql): bool => str_contains($sql, 'lead_attributions')))];
    };
    sourceLead('Khách 0', sourceAd());
    $read(); // the first read loads what later ones reuse
    [$one] = $read();
    foreach (range(1, 6) as $i) {
        sourceLead('Khách '.$i, $i % 2 === 0 ? sourceAd() : null);
    }

    expect($read())->toBe([$one, 1]);
});

it('has the section, the columns and the dialog\'s sentence in all four languages', function (string $locale): void {
    $strings = json_decode((string) file_get_contents(lang_path($locale.'.json')), true, flags: JSON_THROW_ON_ERROR);
    $keys = ['source_title', 'source_ad', 'source_ad_from', 'source_ad_from_facebook', 'source_facebook', 'source_campaign', 'source_source', 'source_medium',
        'source_term', 'source_content', 'source_hint_ad', 'source_hint_no_ad', 'source_none', 'export_source_columns'];

    foreach ($keys as $key) {
        expect(Str::of((string) ($strings['leads.'.$key] ?? ''))->trim()->isNotEmpty())->toBeTrue("{$locale}: leads.{$key}");
    }
    expect($strings['leads.source_ad_from'])->toContain(':platform');
})->with(['vi', 'en', 'ja', 'zh']);

it('says in the download dialog which columns the file also has', function (): void {
    app()->setLocale('vi');
    sourceLead('Khách');

    expect(sourcePage(sourceManager()))->toContain('Tệp có thêm các cột về nơi khách đến: Quảng cáo, Chiến dịch, Nguồn, Cách đến, Từ khóa, Nội dung quảng cáo. Ô trống khi lần gửi không kèm thông tin này; cột Quảng cáo ghi tên nền tảng, riêng Facebook ghi «Facebook (quảng cáo hoặc bài đăng)».');
});
