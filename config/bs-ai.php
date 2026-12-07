<?php

/*
 * The website's AI features (design.md §1: Laravel AI SDK → Anthropic, behind our own interface).
 *
 * AI is on only when the provider's key is set (ANTHROPIC_API_KEY, config/ai.php): without it the
 * TextTranslator stays UntranslatedTextTranslator and «Dịch sang N ngôn ngữ» is shown disabled with
 * the reason. The key is never stored in the database or shown in the admin.
 */
return [

    'translate' => [
        // The provider (a key of config/ai.php's `providers`) and model that translate a version.
        // The model defaults to claude-haiku-4-5, one of the design's two pins (design.md §1): the owner
        // chose it on 04/12/2026 for cost — translation does not need the larger model. Set
        // AI_TRANSLATE_MODEL=claude-sonnet-4-6 for a site that needs more.
        'provider' => env('AI_TRANSLATE_PROVIDER', 'anthropic'),
        'model' => env('AI_TRANSLATE_MODEL', 'claude-haiku-4-5'),

        // Seconds one call may take. A version is translated inside one admin request, which Octane
        // stops after 30 s (config/octane.php max_execution_time): one call, and one retry only when
        // the first failed fast enough for a second to fit in `budget` seconds.
        'timeout' => (int) env('AI_TRANSLATE_TIMEOUT', 20),
        'budget' => (int) env('AI_TRANSLATE_BUDGET', 25),

        // One repair call for the texts that fail the automatic check (Shared\Ai\Content\TranslationLint),
        // inside the time left in `budget` (at least 5 s). Set AI_TRANSLATE_REPAIR=false to turn it off.
        'repair' => (bool) env('AI_TRANSLATE_REPAIR', true),

        // The most source words one version may send (a longer page is refused in plain words, so a
        // call never runs past the request's time limit).
        'max_words' => (int) env('AI_TRANSLATE_MAX_WORDS', 4000),

        // A run of «Dịch sang N ngôn ngữ» sends one part per language (Shared\Ai\AiGateway): how many
        // parts of ONE website may call the AI at once (1–8), and how many across the platform. Each
        // part holds an Octane worker (prod runs 4) and its request's transaction for up to `budget`
        // seconds, so the platform's number stays below the workers; a busy moment is refused in plain
        // words, nothing charged.
        'concurrent' => (int) env('AI_TRANSLATE_CONCURRENT', 2),
        'platform' => (int) env('AI_TRANSLATE_PLATFORM', 2),
    ],

    // AI words a website may use per month (its own time zone) when neither its plan nor a staff
    // override names a number (FeatureRegistry `ai.words_monthly`). Source words sent are counted.
    'words_monthly' => (int) env('AI_WORDS_MONTHLY', 20000),

    // `php artisan ai:eval <task>`: the models compared when no --model is named (comma-separated;
    // the job's own model is always one), and each model's price in micro-USD per million tokens
    // (input, output) to print a cost beside the score. Prices only estimate: P1 reads them from the
    // console's dated price table.
    'eval' => [
        'models' => env('AI_EVAL_MODELS', ''),
        'prices' => [
            'claude-haiku-4-5' => ['input' => 1_000_000, 'output' => 5_000_000],
            'claude-sonnet-4-6' => ['input' => 3_000_000, 'output' => 15_000_000],
        ],
    ],

];
