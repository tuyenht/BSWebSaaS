<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Http\Controllers;

use App\Modules\Shared\Contracts\BotChallenge;
use App\Modules\Shared\Support\BotCheck\BotCheckGauge;
use App\Modules\Shared\Support\BotCheck\BotCheckScope;
use App\Modules\Storefront\Support\VisitorLimit;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * A challenge for the background bot check, asked by the page's own script when a visitor starts on a contact
 * form (`?form={key}`) or a sign-in page. A page may come from a cache, so the challenge is never printed in it.
 * It is bound to the host's website (the platform's own host has none) and carries no id. No session, no cookie,
 * never stored; past VisitorLimit the answer is 429, and that is counted. The page goes on without a challenge whatever this answers.
 */
final readonly class IssueBotCheck
{
    public const string PATH = '/_check';

    /** Challenges one visitor may ask a website for in a minute. */
    public const int MAX_ATTEMPTS = 60;

    private const int MAX_FORM_KEY = 255;

    /** The current site and the driver arrive per call, never through the constructor (Octane). */
    public function __invoke(Request $request, CurrentSite $site, BotChallenge $challenge, BotCheckGauge $gauge, string $scope): JsonResponse
    {
        $scope = BotCheckScope::from($scope);
        $form = $request->query('form', '');
        if (! is_string($form) || strlen($form) > self::MAX_FORM_KEY) {
            return $this->answer([], 404);
        }
        $website = $site->hasId() ? $site->id() : null;

        try {
            if (VisitorLimit::wait($request, 'bot-check:'.($website ?? 'platform').':', self::MAX_ATTEMPTS) > 0) {
                $gauge->limited($scope, $website);

                return $this->answer([], 429);
            }
            $issued = $challenge->issue($scope, $website, $scope === BotCheckScope::Contact ? $form : '');
        } catch (Throwable $e) {
            report($e);

            return $this->answer([], 503);
        }
        if ($issued === null) {
            return $this->answer([], 404);
        }
        $gauge->issued($scope, $website);

        return $this->answer($issued);
    }

    /** @param  array<string, mixed>  $body */
    private function answer(array $body, int $status = 200): JsonResponse
    {
        return new JsonResponse((object) $body, $status, ['Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex'], JSON_UNESCAPED_SLASHES);
    }
}
