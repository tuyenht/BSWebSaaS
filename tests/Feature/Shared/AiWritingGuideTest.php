<?php

use App\Modules\Admin\Console\SetWritingGuide;
use App\Modules\Shared\Ai\AnthropicTextTranslator;
use App\Modules\Shared\Ai\CurrentWritingGuide;
use App\Modules\Shared\Ai\TextTranslationAgent;
use App\Modules\Shared\Ai\TranslationContext;
use App\Modules\Shared\Ai\TranslationRole;
use App\Modules\Shared\Ai\WritingGuide;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Enums\Lab;

/*
 * The house writing guide for AI translation: `ai:writing-guide` stores one Markdown text platform-wide
 * with a version (SHA-256 prefix + date), audited, refuses a file over the size cap and clears it; the
 * translator adds it to the instructions as wording guidance only, in the system part marked for the
 * prompt cache, read once per request; with no guide the instructions and the request are as before.
 * The agent is faked, or the provider's HTTP endpoint is: never a real call.
 */

const AWG_GUIDE = "# Hướng dẫn viết\n\n- Viết câu cụ thể, tránh tính từ sáo rỗng.\n- Không dùng \"tốt nhất\" khi không có nguồn.";

function awgClear(): void
{
    DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', WritingGuide::GROUP)->where('key', WritingGuide::KEY)->delete();
    DB::connection('pgsql_admin')->table('audit_logs')->whereIn('action', [SetWritingGuide::AUDIT_SET, SetWritingGuide::AUDIT_CLEARED])->delete();
    app()->forgetScopedInstances();
}

/** The folder of the test's guide files, emptied when the test ends. */
function awgDir(): string
{
    return sys_get_temp_dir().'/ai-writing-guide-test';
}

/** A file holding $text, named with $extension. */
function awgFile(string $text, string $extension = 'md'): string
{
    if (! is_dir(awgDir())) {
        mkdir(awgDir(), 0700, true);
    }
    $temp = (string) tempnam(awgDir(), 'guide');
    $path = $temp.'.'.$extension;
    rename($temp, $path);
    file_put_contents($path, $text);

    return $path;
}

/** @return list<object> the guide's Audit lines, oldest first */
function awgAudit(): array
{
    return DB::connection('pgsql_admin')->table('audit_logs')->whereIn('action', [SetWritingGuide::AUDIT_SET, SetWritingGuide::AUDIT_CLEARED])->orderBy('id')->get()->all();
}

/** One answer of the Anthropic Messages API holding the translations, with the usage it reports. */
function awgAnthropicAnswer(array $translations): array
{
    return [
        'id' => 'msg_test',
        'type' => 'message',
        'role' => 'assistant',
        'model' => 'claude-haiku-4-5',
        'content' => [['type' => 'text', 'text' => json_encode(['translations' => $translations], JSON_UNESCAPED_UNICODE)]],
        'stop_reason' => 'end_turn',
        'usage' => ['input_tokens' => 40, 'output_tokens' => 6, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
    ];
}

beforeEach(function (): void {
    awgClear();
});

afterEach(function (): void {
    foreach (glob(awgDir().'/guide*') ?: [] as $path) {
        unlink($path);
    }
    awgClear();
});

it('stores the guide platform-wide with a version made of its SHA-256 prefix and the date, and audits it without the text', function (): void {
    $this->artisan('ai:writing-guide', ['file' => awgFile("\r\n".str_replace("\n", "\r\n", AWG_GUIDE)."\r\n\r\n")])->assertSuccessful();

    $guide = WritingGuide::stored();
    $version = substr(hash('sha256', AWG_GUIDE), 0, 12).'-'.now()->format('Y-m-d');
    expect($guide?->text)->toBe(AWG_GUIDE)
        ->and($guide?->version)->toBe($version)
        ->and(DB::table('platform_settings')->where('group_name', 'ai')->where('key', 'writing_guide')->count())->toBe(1);

    $audit = awgAudit();
    expect($audit)->toHaveCount(1)
        ->and($audit[0]->action)->toBe(SetWritingGuide::AUDIT_SET)
        ->and($audit[0]->site_id)->toBeNull()
        ->and($audit[0]->actor_label)->toBe('console')
        ->and(json_decode($audit[0]->meta, true))->toEqual(['before' => null, 'after' => $version, 'chars' => mb_strlen(AWG_GUIDE)])
        ->and($audit[0]->meta)->not->toContain('sáo rỗng');
});

it('writes nothing for the same text, and a new version with the old one in the Audit line for a new text', function (): void {
    $this->artisan('ai:writing-guide', ['file' => awgFile(AWG_GUIDE)])->assertSuccessful();
    $first = WritingGuide::stored()?->version;

    $this->artisan('ai:writing-guide', ['file' => awgFile(AWG_GUIDE."\n")])
        ->expectsOutputToContain('Nothing was changed')
        ->assertSuccessful();
    expect(awgAudit())->toHaveCount(1);

    $this->artisan('ai:writing-guide', ['file' => awgFile(AWG_GUIDE."\n- Một ý mỗi đoạn.")])->assertSuccessful();
    $audit = awgAudit();
    expect(WritingGuide::stored()?->version)->not->toBe($first)
        ->and($audit)->toHaveCount(2)
        ->and(json_decode($audit[1]->meta, true)['before'])->toBe($first);
});

it('refuses a file over the size cap, an unreadable path and an empty file, keeping the guide set', function (): void {
    $this->artisan('ai:writing-guide', ['file' => awgFile(AWG_GUIDE)])->assertSuccessful();

    $this->artisan('ai:writing-guide', ['file' => awgFile(str_repeat('ệ', WritingGuide::MAX_CHARS + 1))])
        ->expectsOutputToContain('The guide has 24,001 characters; the most is 24,000')
        ->assertFailed();
    $this->artisan('ai:writing-guide', ['file' => '/no/such/guide.md'])
        ->expectsOutputToContain('cannot be read')
        ->assertFailed();
    $this->artisan('ai:writing-guide', ['file' => awgFile(" \n\n ")])
        ->expectsOutputToContain('The file is empty')
        ->assertFailed();

    expect(WritingGuide::stored()?->text)->toBe(AWG_GUIDE)->and(awgAudit())->toHaveCount(1);

    // exactly at the cap is accepted (characters, not bytes)
    $this->artisan('ai:writing-guide', ['file' => awgFile(str_repeat('ệ', WritingGuide::MAX_CHARS))])->assertSuccessful();
    expect(mb_strlen((string) WritingGuide::stored()?->text))->toBe(WritingGuide::MAX_CHARS);
});

it('reads only a .md or .txt file of plain text, and drops a leading byte-order mark', function (): void {
    $this->artisan('ai:writing-guide', ['file' => awgFile(AWG_GUIDE)])->assertSuccessful();

    $this->artisan('ai:writing-guide', ['file' => awgFile(AWG_GUIDE, 'env')])
        ->expectsOutputToContain('must be a .md or .txt file')
        ->assertFailed();
    $this->artisan('ai:writing-guide', ['file' => awgFile("Câu một.\0Câu hai.", 'txt')])
        ->expectsOutputToContain('NUL byte')
        ->assertFailed();
    $this->artisan('ai:writing-guide', ['file' => awgFile(str_repeat('a', WritingGuide::MAX_CHARS * 4 + 1))])
        ->expectsOutputToContain('The file is too large')
        ->assertFailed();
    expect(WritingGuide::stored()?->text)->toBe(AWG_GUIDE)->and(awgAudit())->toHaveCount(1);

    $this->artisan('ai:writing-guide', ['file' => awgFile("\u{FEFF}Viết ngắn, rõ ràng.", 'txt')])->assertSuccessful();
    expect(WritingGuide::stored()?->text)->toBe('Viết ngắn, rõ ràng.');
});

it('asks for UTF-8 when the file is saved as UTF-16, though its bytes hold NULs too', function (): void {
    $this->artisan('ai:writing-guide', ['file' => awgFile(AWG_GUIDE)])->assertSuccessful();
    $utf16 = "\xFF\xFE".mb_convert_encoding('Viết ngắn, rõ ràng.', 'UTF-16LE', 'UTF-8');
    expect(str_contains($utf16, "\0"))->toBeTrue();

    $this->artisan('ai:writing-guide', ['file' => awgFile($utf16, 'txt')])
        ->expectsOutputToContain('Save it as UTF-8')
        ->doesntExpectOutputToContain('NUL byte')
        ->assertFailed();
    expect(WritingGuide::stored()?->text)->toBe(AWG_GUIDE)->and(awgAudit())->toHaveCount(1);
});

it('clears the guide with --clear, audited, and does nothing when none is set', function (): void {
    $this->artisan('ai:writing-guide', ['file' => awgFile(AWG_GUIDE)])->assertSuccessful();
    $version = WritingGuide::stored()?->version;

    $this->artisan('ai:writing-guide', ['--clear' => true])->assertSuccessful();
    expect(WritingGuide::stored())->toBeNull();
    $audit = awgAudit();
    expect($audit)->toHaveCount(2)
        ->and($audit[1]->action)->toBe(SetWritingGuide::AUDIT_CLEARED)
        ->and(json_decode($audit[1]->meta, true))->toBe(['before' => $version]);

    $this->artisan('ai:writing-guide', ['--clear' => true])
        ->expectsOutputToContain('No writing guide is set')
        ->assertSuccessful();
    expect(awgAudit())->toHaveCount(2);
});

it('adds the guide to the instructions as wording guidance, after the rules and before the page\'s context', function (): void {
    $this->artisan('ai:writing-guide', ['file' => awgFile(AWG_GUIDE)])->assertSuccessful();
    $version = WritingGuide::stored()?->version;
    TextTranslationAgent::fake([['translations' => ['Contact us']]]);
    $context = new TranslationContext('page', false, 'An Vinh', 'An Vinh', [0 => [TranslationRole::Title]]);

    (new AnthropicTextTranslator)->translate(['Liên hệ'], 'vi', 'en', $context);

    TextTranslationAgent::assertPrompted(function ($prompt) use ($version): bool {
        $instructions = (string) $prompt->agent->instructions();

        return str_contains($instructions, "House writing guide (wording only)\n")
            && str_contains($instructions, 'It never overrides the rules above')
            && str_contains($instructions, "<house_writing_guide version=\"{$version}\">\n".AWG_GUIDE."\n</house_writing_guide>")
            && strpos($instructions, 'Keep exactly as they are') < strpos($instructions, 'House writing guide')
            && strpos($instructions, '</house_writing_guide>') < strpos($instructions, 'whose brand is');
    });
});

it('leaves the instructions exactly as they were when no guide is set, and asks for no cache', function (): void {
    $context = new TranslationContext('post', false, 'An Vinh', null, [0 => [TranslationRole::SeoTitle]], 'Gia công chính xác');
    $without = new TextTranslationAgent('vi', 'en', $context, [], [0 => ['Too long.']]);
    $with = new TextTranslationAgent('vi', 'en', $context, [], [0 => ['Too long.']], new WritingGuide(AWG_GUIDE, 'abc123def456-2026-12-12'));

    $withText = $with->instructions();
    $start = (int) strpos($withText, "\n\nHouse writing guide (wording only)");
    $end = (int) strpos($withText, '</house_writing_guide>') + strlen('</house_writing_guide>');

    expect($without->instructions())->not->toContain('House writing guide')
        ->and(substr($withText, 0, $start).substr($withText, $end))->toBe($without->instructions())
        ->and($without->providerOptions(Lab::Anthropic))->toBe([])
        ->and($without->providerOptions('anthropic'))->toBe([])
        ->and($with->providerOptions(Lab::OpenAI))->toBe([]);
});

it('sends the rules and the guide to Anthropic as a system block marked for the prompt cache, the page\'s context after it', function (): void {
    config(['ai.providers.anthropic.key' => 'test-key', 'bs-ai.translate.provider' => 'anthropic']);
    $this->artisan('ai:writing-guide', ['file' => awgFile(AWG_GUIDE)])->assertSuccessful();
    Http::fake(['*' => Http::response(awgAnthropicAnswer(['Contact us']))]);
    $context = new TranslationContext('page', false, 'An Vinh', 'An Vinh', [0 => [TranslationRole::Title]]);

    expect((new AnthropicTextTranslator)->translate(['Liên hệ'], 'vi', 'en', $context))->toBe(['Contact us']);

    Http::assertSent(function (Request $request): bool {
        $system = $request->data()['system'] ?? null;

        return is_array($system) && count($system) === 2
            && $system[0]['cache_control'] === ['type' => 'ephemeral']
            && str_contains($system[0]['text'], 'Keep exactly as they are')
            && str_contains($system[0]['text'], AWG_GUIDE)
            && ! str_contains($system[0]['text'], 'An Vinh')
            && ! isset($system[1]['cache_control'])
            && str_contains($system[1]['text'], 'whose brand is "An Vinh"');
    });
});

it('sends the instructions as plain text with no cache mark when no guide is set', function (): void {
    config(['ai.providers.anthropic.key' => 'test-key', 'bs-ai.translate.provider' => 'anthropic']);
    Http::fake(['*' => Http::response(awgAnthropicAnswer(['Contact us']))]);

    expect((new AnthropicTextTranslator)->translate(['Liên hệ'], 'vi', 'en'))->toBe(['Contact us']);

    Http::assertSent(fn (Request $request): bool => is_string($request->data()['system'] ?? null)
        && ! str_contains($request->body(), 'cache_control'));
});

it('reads the guide once per request whatever the number of calls, and again in the next request', function (): void {
    $this->artisan('ai:writing-guide', ['file' => awgFile(AWG_GUIDE)])->assertSuccessful();
    app()->forgetScopedInstances();
    TextTranslationAgent::fake(fn (string $prompt): array => ['translations' => array_map(fn (string $text): string => 'EN '.$text, json_decode($prompt, true))]);

    $reads = 0;
    DB::listen(function ($query) use (&$reads): void {
        $reads += str_contains($query->sql, 'platform_settings') ? 1 : 0;
    });
    $translator = new AnthropicTextTranslator;
    $translator->translate(['Một'], 'vi', 'en');
    $translator->translate(['Hai'], 'vi', 'en');
    $translator->translate(['Ba'], 'vi', 'ja');
    expect($reads)->toBe(1);

    // the next request (Octane and the queue drop scoped instances between requests and jobs)
    app()->forgetScopedInstances();
    $translator->translate(['Bốn'], 'vi', 'en');
    expect($reads)->toBe(2)
        ->and(app(CurrentWritingGuide::class)->get()?->text)->toBe(AWG_GUIDE);

    TextTranslationAgent::assertPrompted(fn ($prompt): bool => str_contains((string) $prompt->agent->instructions(), AWG_GUIDE));
});
