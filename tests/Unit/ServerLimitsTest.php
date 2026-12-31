<?php

declare(strict_types=1);

use App\Modules\Forms\Support\FormFieldTypes;
use App\Modules\Media\Actions\UploadMedia;
use Symfony\Component\Yaml\Yaml;

/*
 * The production limits that stand in front of the app: the size of a request at the gateway (Caddy) and the memory
 * of Valkey. Each has to fit what the app and PHP take, in files that know nothing of each other.
 */

/**
 * @return list<string> the lines of a file of the repository, trimmed, without comments and empty lines
 */
function limitLines(string $path): array
{
    $lines = array_map(trim(...), explode("\n", (string) file_get_contents(dirname(__DIR__, 2).'/'.$path)));

    return array_values(array_filter($lines, fn (string $line): bool => $line !== '' && ! str_starts_with($line, '#') && ! str_starts_with($line, ';')));
}

/**
 * @return string the body of the top-level Caddyfile block that opens with $address, one trimmed line each
 */
function gatewayBlock(string $address): string
{
    $caddyfile = implode("\n", limitLines('docker/caddy/Caddyfile'));
    // the block's own braces balance; a placeholder like {remote_host} balances by itself
    expect(preg_match('/^'.preg_quote($address, '/').' (\{(?:[^{}]|(?1))*\})$/m', $caddyfile, $found))->toBe(1, "block {$address} not found");

    return $found[1] ?? '';
}

/**
 * Bytes of a size as Caddy reads it: MB is a million, MiB is 1024 × 1024.
 */
function gatewayBytes(string $size): int
{
    expect(preg_match('/^(\d+)(MB|MiB)$/', $size, $m))->toBe(1, "size {$size} not understood");

    return (int) ($m[1] ?? 0) * (($m[2] ?? '') === 'MiB' ? 1024 * 1024 : 1_000_000);
}

/**
 * @return array<string, int> matcher name => ceiling in bytes
 */
function gatewayCeilings(): array
{
    preg_match_all('/^request_body (@\w+) \{\nmax_size (\S+)\n\}$/m', gatewayBlock('(body_limits)'), $found, PREG_SET_ORDER);

    return array_combine(array_column($found, 1), array_map(gatewayBytes(...), array_column($found, 2)));
}

/**
 * Bytes of a size as PHP and Valkey read it: every unit is a power of 1024.
 */
function binaryBytes(string $size): int
{
    expect(preg_match('/^(\d+)([kmg])b?$/i', $size, $m))->toBe(1, "size {$size} not understood");

    return (int) ($m[1] ?? 0) * 1024 ** (int) strpos(' kmg', strtolower($m[2] ?? 'k'));
}

/**
 * @return array<string, mixed>
 */
function valkeyService(): array
{
    $compose = Yaml::parseFile(dirname(__DIR__, 2).'/docker-compose.prod.yml');

    return $compose['services']['valkey'];
}

it('limits the size of a request on both app hosts', function (string $host): void {
    expect(explode("\n", gatewayBlock($host)))->toContain('import body_limits');
})->with(['website.baoson.net', ':443']);

it('closes a refused request over HTTP/3 and leaves every other answer alone', function (string $host): void {
    $block = gatewayBlock($host);

    expect($block)->toContain("\nhandle_errors 413 {\n@h3 protocol http/3\nabort @h3\n}\n")
        ->and(substr_count($block, 'handle_errors'))->toBe(1)
        ->and(substr_count($block, 'abort'))->toBe(1);
})->with(['website.baoson.net', ':443']);

it('puts every request under exactly one ceiling', function (): void {
    $limits = gatewayBlock('(body_limits)');

    expect(array_keys(gatewayCeilings()))->toBe(['@form_files', '@form_text', '@not_form'])
        ->and(substr_count($limits, 'request_body'))->toBe(3)
        ->and($limits)->toContain("@form_files {\npath /forms/*\nheader Content-Type multipart/form-data*\n}")
        ->and($limits)->toContain("@form_text {\npath /forms/*\nnot header Content-Type multipart/form-data*\n}")
        ->and($limits)->toContain("\n@not_form not path /forms/*\n");
});

it('lets a website form with files a little over what PHP takes through to the app, which answers it itself', function (): void {
    $php = array_values(preg_grep('/^post_max_size\s*=/', limitLines('docker/frankenphp/conf.d/app.ini')) ?: []);

    expect($php)->toHaveCount(1)
        ->and(gatewayCeilings()['@form_files'])->toBe(128 * 1024 * 1024)
        ->toBeGreaterThan(binaryBytes(trim(explode('=', $php[0])[1])));
});

it('lets one file field through to the app with all its files at their largest, and room for the form around them', function (): void {
    preg_match("/env\('FORMS_FILE_MAX_MB', (\d+)\)/", (string) file_get_contents(dirname(__DIR__, 2).'/config/forms.php'), $largest);

    expect($largest)->toHaveCount(2)
        ->and(gatewayCeilings()['@form_files'])->toBeGreaterThan((FormFieldTypes::MAX_FILES * (int) $largest[1] + 1) * 1024 * 1024);
});

it('keeps a website form without files small', function (): void {
    expect(gatewayCeilings()['@form_text'])->toBe(1_000_000);
});

it('takes the largest file of the media library everywhere else, with room for the form around it', function (): void {
    expect(gatewayCeilings()['@not_form'])->toBe(12_000_000)
        ->toBeGreaterThan(UploadMedia::MAX_KB * 1024 + 1_000_000);
});

it('gives Valkey a ceiling at which it refuses writes and drops nothing', function (): void {
    $command = valkeyService()['command'];

    expect($command)->toContain(' --maxmemory 512mb ')
        ->and($command)->toEndWith(' --maxmemory-policy noeviction')
        ->and(substr_count($command, '--maxmemory'))->toBe(2)
        ->and($command)->toContain(' --appendonly yes ');
});

it('gives the Valkey container three times the ceiling, and no swap', function (): void {
    $valkey = valkeyService();
    preg_match('/--maxmemory (\S+)/', $valkey['command'], $ceiling);

    expect(binaryBytes($valkey['mem_limit']))->toBeGreaterThanOrEqual(3 * binaryBytes($ceiling[1]))
        ->and($valkey['memswap_limit'])->toBe($valkey['mem_limit']);
});
