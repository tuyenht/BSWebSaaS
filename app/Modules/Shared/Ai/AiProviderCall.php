<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

use App\Modules\Shared\Contracts\AiKeySource;
use App\Modules\Shared\Support\Cast;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Ai\AiManager;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Providers\AnthropicProvider;
use Laravel\Ai\Providers\GeminiProvider;
use Laravel\Ai\Providers\OpenAiProvider;
use Laravel\Ai\Responses\StructuredAgentResponse;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

/**
 * The one place an agent is sent to its provider, with the key AiKeySource names for the call.
 *
 * With the server configuration the SDK resolves the provider itself, as ever. With a stored key the
 * provider object is made here, for this call alone, and handed to the SDK directly: the SDK's manager is a
 * singleton that keeps every provider it resolves or builds, so a key given to it would outlive the call in
 * an Octane or Horizon worker, and go on being used after a change. The object keeps the provider's own
 * name, so an agent's providerOptions() (prompt caching) see the provider they expect.
 */
final readonly class AiProviderCall
{
    /** The drivers a stored key can be used with. */
    private const array DRIVERS = ['anthropic', 'openai', 'gemini'];

    /** Whether the provider of the job $task (`bs-ai.<task>.provider`) may be called. */
    public static function possible(string $task): bool
    {
        return app(AiKeySource::class)->mayCall(self::providerOf($task));
    }

    /** Whether no call of the job $task was made in this request or job, because the provider may not be called: no key, a pause, its daily ceiling. */
    public static function refused(string $task): bool
    {
        return app(AiKeySource::class)->refused(self::providerOf($task));
    }

    /** Whether calls to the provider $name can be made with a stored key. */
    public static function takesStoredKey(string $name): bool
    {
        return in_array(self::driverOf($name), self::DRIVERS, true);
    }

    /** $meter: the running part's; it learns that a call was sent, and with which key, whatever comes of the call. */
    public static function send(Agent&HasStructuredOutput $agent, string $prompt, string $task, string $model, int $timeout, ?AiUsageMeter $meter = null): StructuredAgentResponse
    {
        $name = self::providerOf($task);
        $key = app(AiKeySource::class)->keyFor($name);
        $meter?->sent($key?->keyId, $key?->providerId);
        $response = $key === null
            ? $agent->prompt($prompt, provider: $name, model: $model, timeout: $timeout)
            : self::withStoredKey($agent, $prompt, $name, $model, $timeout, $key);

        return $response instanceof StructuredAgentResponse ? $response : throw new UnexpectedValueException('The AI provider gave no structured answer.');
    }

    /** The provider the job $task calls: a name of `ai.providers`. */
    public static function providerOf(string $task): string
    {
        return Cast::string(config("bs-ai.{$task}.provider"), 'anthropic');
    }

    private static function driverOf(string $name): string
    {
        return Cast::string(config("ai.providers.{$name}.driver"), $name);
    }

    private static function withStoredKey(Agent&HasStructuredOutput $agent, string $prompt, string $name, string $model, int $timeout, AiStoredKey $key): object
    {
        $manager = app(AiManager::class);
        $provider = self::provider($manager, $name, $key);
        if ($manager->hasFakeGatewayFor($agent)) {
            $provider = (clone $provider)->useTextGateway($manager->fakeGatewayFor($agent));
        }
        $failure = null;
        try {
            return $provider->prompt(new AgentPrompt($agent, $prompt, [], $provider, $model, $timeout, invocationId: (string) Str::uuid7()));
        } catch (Throwable $e) {
            // an answer that repeats the key is not passed on, neither its message nor the exception that holds it;
            // an HTTP error quotes the start of the answer, where a key may be cut in two, and a lost connection
            // holds the request with its key, so neither ever is
            for ($at = $e; $at !== null; $at = $at->getPrevious()) {
                $failure = $at instanceof HttpClientException || str_contains($at->getMessage(), $key->secret->reveal())
                    ? new RuntimeException('The AI provider failed ('.$e::class.', code '.$e->getCode().').', (int) $e->getCode())
                    : $failure;
            }
            if ($failure !== null) {
                // the jobs log the class of what they catch, which is no longer the one that says what went wrong
                Log::warning('AI provider call failed', ['provider' => $name, 'error' => $e::class, 'code' => $e->getCode()]);
            }
            $failure ??= $e;
        }

        throw $failure;
    }

    private static function provider(AiManager $manager, string $name, AiStoredKey $key): AnthropicProvider|OpenAiProvider|GeminiProvider
    {
        $settings = Cast::arr(config("ai.providers.{$name}"));
        // the key goes to the address it was stored for, never to the server configuration's
        unset($settings['url']);
        $driver = self::driverOf($name);
        $config = [...$settings, 'driver' => $driver, 'name' => $name, 'key' => $key->secret->reveal(), ...($key->baseUrl === null ? [] : ['url' => $key->baseUrl])];

        // the create…Driver() methods make an object and keep nothing
        return match ($driver) {
            'anthropic' => $manager->createAnthropicDriver($config),
            'openai' => $manager->createOpenaiDriver($config),
            'gemini' => $manager->createGeminiDriver($config),
            default => throw new AiKeyUnavailable("No stored key can be used with the driver {$driver}."),
        };
    }
}
