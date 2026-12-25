<?php

declare(strict_types=1);

use App\Modules\Mcp\Enums\StopReason;
use App\Modules\Mcp\Models\McpGrant;
use App\Modules\Mcp\Support\ApplicationName;

/*
 * The name an application gave itself, as the platform's screens may show it, and that every code those screens
 * turn into words has them in each language.
 */

it('shows a name as one line of plain text', function (string $given, ?string $shown): void {
    expect(ApplicationName::shown($given))->toBe($shown);
})->with([
    'as it is' => ['Claude Code', 'Claude Code'],
    'markup stays text for the screen to escape' => ['<b>Claude</b> & "Code"', '<b>Claude</b> & "Code"'],
    'several lines' => ["  Claude\n\n\tCode ", 'Claude Code'],
    'turned reading direction' => ["Claude\u{202E}edoC\u{2066}", 'ClaudeedoC'],
    'characters that print nothing' => ["Clau\u{200B}de\u{0007} Code", 'Claude Code'],
    'empty' => ['', null],
    'only blanks' => [" \u{00A0}\n ", null],
    'only characters that print nothing' => ["\u{200B}\u{202E}", null],
]);

it('cuts a name longer than a registration accepts, counting letters and not bytes', function (): void {
    $most = str_repeat('ệ', ApplicationName::MAX);

    expect(ApplicationName::shown($most))->toBe($most)
        ->and(ApplicationName::shown($most.'ệ'))->toBe(str_repeat('ệ', ApplicationName::MAX - 1).'…');
});

it('has words in each language for every scope and every reason of a stop', function (string $locale): void {
    $words = json_decode((string) file_get_contents(dirname(__DIR__, 3)."/lang/{$locale}.json"), true, flags: JSON_THROW_ON_ERROR);

    foreach (McpGrant::SCOPES as $scope) {
        expect($words['mcp.scope.'.substr($scope, strlen('mcp:')).'.name'] ?? '')->not->toBe('');
    }
    foreach (StopReason::cases() as $reason) {
        expect($words['admin.audit.meta.connection_stopped_'.$reason->value] ?? '')->not->toBe('');
    }
})->with(['vi', 'en', 'ja', 'zh']);
