<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Support\SignupHost;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * «Tiếp tục với Google» on the customer sign-up host: a provider flow of its own purpose, with the
 * platform's shared Google app, through the one canonical callback (OAuthController::callback).
 *
 * It begins and ends on the sign-up host and nowhere else: the origin kept in the state is the configured
 * host, and the callback takes that origin for this purpose alone, only while sign-up is switched on. No
 * website is entered and no account is read or signed in here: the answer goes back to the sign-up host,
 * which decides (Signup's GoogleSignupController). Whatever fails goes back there too, without a token.
 */
final readonly class SocialSignup
{
    public const string PURPOSE = 'signup';

    public const string PROVIDER = 'google';

    /** Whether the platform's app is ready, as the page last found it. */
    public const string READY_CACHE = 'signup:google:ready';

    private const string UNAVAILABLE = 'unavailable';

    /** Seconds a page may go on that answer. */
    private const int READY_SECONDS = 60;

    public function __construct(
        private SocialAuth $social,
        private OAuthRoundTrip $trip,
    ) {}

    /**
     * Whether the button may be shown: sign-up is on and the platform's shared Google app is ready. The
     * answer may be up to a minute old, so the public page reads no table; begin() asks the settings
     * themselves.
     */
    public function ready(): bool
    {
        return self::origin() !== null
            // Valkey gives a stored number back as text
            && Cast::int(Cache::remember(self::READY_CACHE, self::READY_SECONDS, fn (): int => $this->credentials() === null ? 0 : 1)) === 1;
    }

    /** Whether $origin is the sign-up host's, while sign-up is switched on: the whole value, scheme included. */
    public function isOrigin(string $origin): bool
    {
        return self::origin() === $origin;
    }

    /** Sends the browser to Google; null when the platform has no Google app ready. */
    public function begin(Request $request): ?RedirectResponse
    {
        $origin = self::origin();
        $app = $this->credentials();

        return $origin === null || $app === null ? null
            : $this->trip->begin($request, $origin, self::PROVIDER, self::PURPOSE, $app[0], null);
    }

    /**
     * The platform's shared Google app: its client id and secret.
     *
     * @return array{0: string, 1: string}|null
     */
    public function credentials(): ?array
    {
        if (! in_array(self::PURPOSE, Cast::arr(config('oauth.providers.'.self::PROVIDER.'.supports')), true)
            || ! $this->social->sharedReady(self::PROVIDER)) {
            return null;
        }
        $id = Cast::string($this->social->config(self::PROVIDER)['client_id'] ?? null);
        $secret = Cast::string($this->social->clientSecret(self::PROVIDER));

        return $id === '' || $secret === '' ? null : [$id, $secret];
    }

    /**
     * The end of the callback: Google's answer waits for the browser that began. An answer that names no
     * account or no verified email is a failure.
     *
     * @param  array<array-key, mixed>  $info
     */
    public function answer(array $info, string $nonceHash): RedirectResponse
    {
        $sub = Cast::string($info[Cast::string(config('oauth.providers.'.self::PROVIDER.'.subject_field'), 'sub')] ?? null);
        $email = ProviderMailbox::verified($info, self::PROVIDER);
        if ($sub === '' || $email === null) {
            return $this->failed();
        }

        return $this->back('?token='.OAuthRoundTrip::hold([
            'purpose' => self::PURPOSE,
            'origin' => self::origin(),
            'nonce' => $nonceHash,
            'answer' => [
                'sub' => $sub,
                'email' => $email,
                'name' => Cast::string($info['name'] ?? null),
                'vouched' => ProviderMailbox::runs($info, self::PROVIDER),
                'at' => now()->getTimestamp(),
            ],
        ]));
    }

    /** Back to the sign-up host with nothing: it says Google could not be used and offers both ways on. */
    public function failed(): RedirectResponse
    {
        return $this->back('');
    }

    /** Back with nothing because Google, or the platform's app, did not answer: trying again now is no help. */
    public function noAnswer(): RedirectResponse
    {
        return $this->back('?error='.self::UNAVAILABLE);
    }

    /** Whether the browser came back that way (noAnswer()). It only picks the words of the page. */
    public static function unavailable(Request $request): bool
    {
        return $request->query('error') === self::UNAVAILABLE;
    }

    /**
     * Google's answer for this browser, once: null unless the token is a live one of this flow and the
     * browser holds the nonce it began with. The cookie, when there is one, goes out with the response: the
     * nonce is spent whatever follows.
     *
     * @return array{answer: array{sub: string, email: string, name: string, vouched: bool, at: int}|null, cookie: Cookie|null}
     */
    public function take(Request $request): array
    {
        $data = OAuthRoundTrip::take($request->query('token'));
        $cookie = $data === null ? null : OAuthNonces::spend($request, Cast::string($data['nonce'] ?? null), OAuthRoundTrip::nonceMinutes());
        if ($data === null || $cookie === null
            || ($data['purpose'] ?? null) !== self::PURPOSE || ! $this->isOrigin(Cast::string($data['origin'] ?? null))) {
            return ['answer' => null, 'cookie' => $cookie];
        }
        $answer = Cast::arr($data['answer'] ?? null);

        return ['cookie' => $cookie, 'answer' => [
            'sub' => Cast::string($answer['sub'] ?? null),
            'email' => Cast::string($answer['email'] ?? null),
            'name' => Cast::string($answer['name'] ?? null),
            'vouched' => ($answer['vouched'] ?? false) === true,
            'at' => Cast::int($answer['at'] ?? null),
        ]];
    }

    /**
     * Where the form that starts the flow may lead, for the page's content policy (form-action): browsers
     * hold the redirects after a form post to it too. Google's sign-in, and the callback Google may answer
     * to at once.
     *
     * @return list<string>
     */
    public static function formTargets(): array
    {
        return array_values(array_unique(array_filter([
            OAuthRoundTrip::originOf(Cast::string(config('oauth.providers.'.self::PROVIDER.'.authorize_url'))),
            OAuthRoundTrip::originOf(OAuthFlow::callbackUrl()),
        ], is_string(...))));
    }

    /** Always https: the host's cookies are accepted over nothing else. Null while sign-up is off. */
    private static function origin(): ?string
    {
        $host = config('signup.enabled') === true ? SignupHost::host() : null;

        return $host === null ? null : 'https://'.$host;
    }

    private function back(string $query): RedirectResponse
    {
        return redirect()->away(self::origin().route('signup.google.return', [], false).$query);
    }
}
