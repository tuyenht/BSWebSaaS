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
        // The model defaults to the design's pin (design.md §1); newer models exist — changing the
        // default is the owner's call.
        'provider' => env('AI_TRANSLATE_PROVIDER', 'anthropic'),
        'model' => env('AI_TRANSLATE_MODEL', 'claude-sonnet-4-6'),

        // Seconds one call may take. A version is translated inside one admin request, which Octane
        // stops after 30 s (config/octane.php max_execution_time): one call, and one retry only when
        // the first failed fast enough for a second to fit in `budget` seconds.
        'timeout' => (int) env('AI_TRANSLATE_TIMEOUT', 20),
        'budget' => (int) env('AI_TRANSLATE_BUDGET', 25),

        // The most source words one version may send (a longer page is refused in plain words, so a
        // call never runs past the request's time limit).
        'max_words' => (int) env('AI_TRANSLATE_MAX_WORDS', 4000),
    ],

    // AI words a website may use per month (its own time zone) when neither its plan nor a staff
    // override names a number (FeatureRegistry `ai.words_monthly`). Source words sent are counted.
    'words_monthly' => (int) env('AI_WORDS_MONTHLY', 20000),

];
