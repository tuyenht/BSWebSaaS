<?php

declare(strict_types=1);

namespace App\Modules\Shared\Providers;

use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\AnthropicPostWriter;
use App\Modules\Shared\Ai\AnthropicSeoSuggester;
use App\Modules\Shared\Ai\AnthropicTextEditor;
use App\Modules\Shared\Ai\AnthropicTextTranslator;
use App\Modules\Shared\Ai\AnthropicVoiceLearner;
use App\Modules\Shared\Ai\ConfiguredAiKeys;
use App\Modules\Shared\Ai\Console\AiEvalCommand;
use App\Modules\Shared\Ai\CurrentWritingGuide;
use App\Modules\Shared\Contracts\AiKeySource;
use App\Modules\Shared\Contracts\BotChallenge;
use App\Modules\Shared\Contracts\PostWriter;
use App\Modules\Shared\Contracts\SeoSuggester;
use App\Modules\Shared\Contracts\TextEditor;
use App\Modules\Shared\Contracts\TextTranslator;
use App\Modules\Shared\Contracts\VoiceLearner;
use App\Modules\Shared\Support\BotCheck\AltchaChallenge;
use App\Modules\Shared\Support\BotCheck\Console\BotCheckRatesCommand;
use App\Modules\Shared\Support\BotCheck\NoChallenge;
use App\Modules\Shared\Support\BotCheck\TurnstileChallenge;
use App\Modules\Shared\Support\CacheServer\LoadingAwareConnector;
use App\Modules\Shared\Support\CacheServer\LoadingWait;
use App\Modules\Shared\Support\NoPostWriter;
use App\Modules\Shared\Support\NoSeoSuggester;
use App\Modules\Shared\Support\PlainTextMarkdown;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Shared\Support\RichTextSanitizer;
use App\Modules\Shared\Support\UntranslatedTextTranslator;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Mail\Markdown;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\ServiceProvider;
use Illuminate\Translation\Translator;

/**
 * Binds the shared services that more than one module resolves, so each one is registered where it
 * lives rather than by whichever consumer happened to need it first. Shared depends on no module,
 * so neither does this provider.
 */
final class SharedServiceProvider extends ServiceProvider
{
    #[\Override]
    public function register(): void
    {
        // Every connection to the cache server (sessions, cache, locks, queues, Horizon) waits a moment when
        // the server is still reading its data back after a restart (`loading_wait`, config/database.php).
        $this->app->scoped(LoadingWait::class);
        $this->callAfterResolving('redis', function (RedisManager $redis): void {
            // not static: the manager binds the callback to itself
            $redis->extend('phpredis', fn (): LoadingAwareConnector => new LoadingAwareConnector);
        });

        // One per worker: it holds only the purifier built for each profile from constants (no
        // request state), so sharing it across Octane requests is safe, and building HTMLPurifier
        // once per worker instead of once per save is the point. Catalog, Cms (the body casts),
        // Theme (the print check) and Provisioning all resolve it.
        $this->app->singleton(RichTextSanitizer::class);

        // Where an AI call's key comes from: the server configuration, unless a module binds stored keys over it
        $this->app->bindIf(AiKeySource::class, ConfiguredAiKeys::class);

        // The AI translator (laravel/ai → Anthropic) while its provider may be called; else the default that
        // translates nothing (every text is kept and reported as still to translate). Decided at each
        // resolve, never cached in a singleton: neither holds state, and a key set or removed
        // takes effect at the next request of every Octane worker.
        $this->app->bind(TextTranslator::class, static fn (): TextTranslator => AnthropicTextTranslator::configured()
            ? new AnthropicTextTranslator
            : new UntranslatedTextTranslator);

        // «Gợi ý tiêu đề & mô tả», decided at each resolve for the same reason
        $this->app->bind(SeoSuggester::class, static fn (): SeoSuggester => AnthropicSeoSuggester::configured()
            ? new AnthropicSeoSuggester
            : new NoSeoSuggester);

        // «Viết bài bằng AI», decided at each resolve; without its switch or its key nothing is written
        $this->app->bind(PostWriter::class, static fn (): PostWriter => AnthropicPostWriter::configured()
            ? new AnthropicPostWriter
            : new NoPostWriter);

        // Editing passages of a text and checking one, each behind its own switch, decided at each resolve;
        // what is off refuses without a call
        $this->app->bind(TextEditor::class, static fn (): TextEditor => new AnthropicTextEditor(
            edits: AnthropicTextEditor::configured(AiTask::Rewrite),
            checks: AnthropicTextEditor::configured(AiTask::Check),
        ));

        // Learning a website's manner of writing, behind its own switch, decided at each resolve
        $this->app->bind(VoiceLearner::class, static fn (): VoiceLearner => new AnthropicVoiceLearner(on: AnthropicVoiceLearner::configured()));

        // The house writing guide, read once per request or queued job by the first translation that
        // needs it; scoped, so it never outlives either (a guide set or cleared is seen at the next one).
        $this->app->scoped(CurrentWritingGuide::class);

        // The platform's name, tagline and support channels, read when first asked for and kept for
        // one request or queued job, for the same reason.
        $this->app->scoped(PlatformBrand::class);

        // The background bot check, by config (`botcheck.driver`); no driver holds any state.
        $this->app->bind(BotChallenge::class, static fn (Application $app): BotChallenge => match (config('botcheck.driver')) {
            'altcha' => $app->make(AltchaChallenge::class),
            'turnstile' => $app->make(TurnstileChallenge::class),
            default => $app->make(NoChallenge::class),
        });

        // The mail renderer whose plain-text part carries no Markdown marks (the HTML part is the
        // framework's own). Replaces the framework's instance with the same options.
        $this->app->extend(Markdown::class, static function (Markdown $markdown, Application $app): Markdown {
            $config = $app->make(ConfigRepository::class);

            return new PlainTextMarkdown($app->make(ViewFactory::class), [
                'theme' => $config->get('mail.markdown.theme', 'default'),
                'paths' => $config->get('mail.markdown.paths', []),
                'extensions' => $config->get('mail.markdown.extensions', []),
            ]);
        });
    }

    public function boot(): void
    {
        // A website may write its content in a language the product has no words of its own in (config/locales.php
        // `content` lists more languages than lang/ has files): those words are then the fallback language's. Laravel
        // falls back only for its PHP files, and would print the key itself. The translator turns this off while it
        // runs, so a key that no language has still comes back as it is, and has() still answers for one language.
        $this->callAfterResolving('translator', function (Translator $translator): void {
            $translator->handleMissingKeysUsing(static function (string $key, array $replace, ?string $locale, bool $fallback) use ($translator): string {
                $line = $fallback ? $translator->get($key, [], $translator->getFallback()) : $key;

                return is_string($line) ? $line : $key;
            });
        });

        if ($this->app->runningInConsole()) {
            // `ai:eval <task>`: compares AI models on a job's fixed samples (Shared\Ai\AiGateway::probe)
            // `bot-check:rates`: how the background bot check would have judged the last days
            $this->commands([AiEvalCommand::class, BotCheckRatesCommand::class]);
        }
    }
}
