<?php

/*
 * The website's AI features (design.md §1: Laravel AI SDK → Anthropic, behind our own interface).
 *
 * AI is on only when the provider's key is set (ANTHROPIC_API_KEY, config/ai.php): without it the
 * TextTranslator stays UntranslatedTextTranslator and «Dịch sang N ngôn ngữ» is shown disabled with
 * the reason. The translate path (P0) still reads that key from `.env`. The platform console's keys
 * (P1, `ai_provider_keys`) ARE stored in the database, encrypted per row with the settings key
 * (Admin\Support\Ai\AiKeyVault / AiKeyCipher); the app cannot read the ciphertext column, and no
 * key is ever shown again, logged or put in an issue.
 */

// Each model's list price in micro-USD per million tokens. The cost of a call, in the ledger and in what
// `ai:eval` prints (Shared\Ai\AiGateway::modelCostMicroUsd), comes from the platform console's dated price
// table (`ai_model_prices`); these stand in for a model the table does not price, and for the prompt cache
// prices it has not been given while its input price is the one here.
//  - input / output: plain input and output tokens.
//  - cache_write / cache_read: input tokens written to or read from Anthropic's prompt cache (the
//    house writing guide's system block). Anthropic bills a write to the 5-minute cache at 1.25× the
//    input price and a read at 0.1× (docs.claude.com, prompt caching). The translator asks only for
//    the 5-minute cache (`cache_control` without a `ttl`); a 1-hour cache writes at 2× and would need
//    its own price here. A model without these two keys has its cache writes priced at 1.25× input
//    and its reads at the full input price, so the cost is never understated.
$prices = [
    'claude-haiku-4-5' => ['input' => 1_000_000, 'output' => 5_000_000, 'cache_write' => 1_250_000, 'cache_read' => 100_000],
    'claude-sonnet-4-6' => ['input' => 3_000_000, 'output' => 15_000_000, 'cache_write' => 3_750_000, 'cache_read' => 300_000],
    // Same list prices as AiCatalogSeeder (checked 2026-12-07). Haiku 5.5 costs 0.50 / 2.50 USD per 1M
    // above 100k prompt tokens; a translate call stays far below that (bs-ai.translate.max_words).
    'claude-haiku-5-5' => ['input' => 100_000, 'output' => 500_000, 'cache_write' => 125_000, 'cache_read' => 10_000],
    'claude-sonnet-5-5' => ['input' => 2_000_000, 'output' => 10_000_000, 'cache_write' => 2_500_000, 'cache_read' => 200_000],
];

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
        // parts of ONE website may call the AI at once (1–8, and one fewer than the platform's number
        // while that is above 1, so one website never takes every slot), and how many across the platform. Each
        // part holds an Octane worker and its request's transaction for up to `budget` seconds, so it also
        // takes one of the places long waits inside web requests share (Shared\Support\WaitingPlaces: the
        // workers less one, so together they leave one for pages; PER_SITE of them at most for one website, so a
        // higher `concurrent` has its further parts refused); a busy moment is refused in plain words, nothing
        // charged. A running part holds its words in the database ledger
        // (ai_usage_holds) for `budget` + `timeout` + 145 seconds at most (Shared\Ai\AiGateway::holdSeconds;
        // its slot's locks last `budget` + `timeout` + 25 s, AiGateway::lockSeconds): a worker that dies
        // mid-call never keeps them longer.
        'concurrent' => (int) env('AI_TRANSLATE_CONCURRENT', 2),
        'platform' => (int) env('AI_TRANSLATE_PLATFORM', 2),
    ],

    // «Gợi ý tiêu đề & mô tả» (Shared\Ai\AnthropicSeoSuggester): a Google title and description for the
    // post or page open in the editor, previewed before they go into the form. Optional environment names,
    // each with the default below: AI_SEO_PROVIDER, AI_SEO_MODEL, AI_SEO_TIMEOUT, AI_SEO_BUDGET,
    // AI_SEO_REPAIR, AI_SEO_CONCURRENT, AI_SEO_PLATFORM, AI_SEO_SOURCE_WORDS, AI_SEO_UNITS.
    'seo_pair' => [
        'provider' => env('AI_SEO_PROVIDER', 'anthropic'),
        'model' => env('AI_SEO_MODEL', 'claude-haiku-4-5'),

        // Seconds one call may take, and the first call with its one repair call together (a repair needs
        // at least 3 s left): the request waits for them.
        'timeout' => (int) env('AI_SEO_TIMEOUT', 10),
        'budget' => (int) env('AI_SEO_BUDGET', 12),
        'repair' => (bool) env('AI_SEO_REPAIR', true),

        // How many may run at once for one website and across the platform. Each holds an Octane worker, so
        // it also takes one of the places all long waits share, as a translation does (Shared\Support\
        // WaitingPlaces); a busy moment is refused in plain words, nothing charged. A running one
        // holds its slot for `budget` + `timeout` + 25 s at most and its words for `budget` + `timeout`
        // + 145 s at most (Shared\Ai\AiGateway::lockSeconds, ::holdSeconds).
        'concurrent' => (int) env('AI_SEO_CONCURRENT', 1),
        'platform' => (int) env('AI_SEO_PLATFORM', 1),

        // The most words of the body sent (its beginning): the charge does not grow with the page, so
        // neither may the cost.
        'source_words' => (int) env('AI_SEO_SOURCE_WORDS', 400),

        // AI words held before the call, and the most one suggestion is charged: the words of the pair
        // that comes back, at least 20 (Admin\Support\Ai\AiSeoRun::MIN_CHARGE) and never more than this.
        'units' => (int) env('AI_SEO_UNITS', 45),
    ],

    // «Viết bài bằng AI» (Shared\Ai\AnthropicPostWriter): the outline of a post, each of its rows, then
    // its titles and excerpt, one step per call. Off until `enabled` is true, key or not. Optional environment
    // names, each with the default below: AI_WRITE_POST_ENABLED, AI_WRITE_POST_PROVIDER, AI_WRITE_POST_MODEL,
    // AI_WRITE_POST_TIMEOUT, AI_WRITE_POST_BUDGET, AI_WRITE_POST_REPAIR, AI_WRITE_POST_MAX_TOKENS,
    // AI_WRITE_POST_CONCURRENT, AI_WRITE_POST_PLATFORM.
    'write_post' => [
        'enabled' => filter_var(env('AI_WRITE_POST_ENABLED', false), FILTER_VALIDATE_BOOL),
        'provider' => env('AI_WRITE_POST_PROVIDER', 'anthropic'),
        'model' => env('AI_WRITE_POST_MODEL', 'claude-sonnet-5-5'),

        // Seconds one call may take, and a step's call with its one repair call together (a repair needs at
        // least 20 s left). For a queued job, never a web request: Octane stops a request after 30 s. A
        // running step holds its slot for `budget` + `timeout` + 25 s at most and its words for `budget` +
        // `timeout` + 145 s at most (Shared\Ai\AiGateway::lockSeconds, ::holdSeconds): the job's own
        // timeout has to be longer than the first.
        'timeout' => (int) env('AI_WRITE_POST_TIMEOUT', 90),
        'budget' => (int) env('AI_WRITE_POST_BUDGET', 150),
        'repair' => filter_var(env('AI_WRITE_POST_REPAIR', true), FILTER_VALIDATE_BOOL),

        // The most tokens one answer may take. The longest row is 1,200 words, at most twice that is
        // accepted, and a Vietnamese word is 2 to 3 tokens; the rest is room for the answer's JSON.
        'max_tokens' => (int) env('AI_WRITE_POST_MAX_TOKENS', 16000),

        // How many steps may run at once for one website and across the platform. A post's steps follow each
        // other, so one per website; two for the platform, so one website's long post never stops another's.
        'concurrent' => (int) env('AI_WRITE_POST_CONCURRENT', 1),
        'platform' => (int) env('AI_WRITE_POST_PLATFORM', 2),

        // What a post costs in AI words. A written row: its words times `words_per_word`, held before the call as
        // the words planned and never charged more than was held; the outline: `outline_words`, whatever its
        // length. The titles and the excerpt cost nothing.
        'words_per_word' => 6,
        'outline_words' => 120,

        // The most characters (and entries) of what is sent (Shared\Ai\Writing\PostBriefLimits). Over a
        // limit is refused with the field and the number, never shortened.
        'limits' => [
            // a topic is one or two sentences; a keyword what someone types into a search box
            'topic' => 300,
            'keyword' => 100,
            'further_keywords' => 10,
            // about 800 Vietnamese words of notes; a pasted reference about 1,200, some two pages
            'notes' => 4000,
            'references' => 3,
            'reference' => 6000,
            // more sources than this is a list nobody reads
            'links' => 10,
            'link_title' => 200,
            // the website's name, tagline and short description
            'about' => 5,
            'about_line' => 400,
            // Everything together, less than the most of each. It is sent again with every row, so its cost is
            // paid up to 14 times in a post.
            'total' => 16000,
            // the last paragraph or two of the section before, enough to follow on from
            'previous' => 1200,
            // 12 rows of about 650 characters, for the titles, the excerpt and a row that sums the post up;
            // also the most a row's text may hold when it is sent to be written anew
            'digest' => 8000,
        ],
    ],

    // Editing passages of a text that is there already (Shared\Ai\AnthropicTextEditor::edit): the fixes of the
    // quality check and the jobs of the upgrade box, one instruction per call. Off until `enabled` is true, key
    // or not. Optional environment names, each with the default below: AI_REWRITE_ENABLED, AI_REWRITE_PROVIDER,
    // AI_REWRITE_MODEL, AI_REWRITE_TIMEOUT, AI_REWRITE_BUDGET, AI_REWRITE_REPAIR, AI_REWRITE_MAX_TOKENS,
    // AI_REWRITE_CONCURRENT, AI_REWRITE_PLATFORM.
    'rewrite' => [
        'enabled' => filter_var(env('AI_REWRITE_ENABLED', false), FILTER_VALIDATE_BOOL),
        'provider' => env('AI_REWRITE_PROVIDER', 'anthropic'),
        'model' => env('AI_REWRITE_MODEL', 'claude-sonnet-5-5'),

        // Seconds one call may take, and a call with its one repair call together (a repair needs at least 20 s
        // left). For a queued job, never a web request; the times a slot and its words are held follow from them
        // as for `write_post`.
        'timeout' => (int) env('AI_REWRITE_TIMEOUT', 90),
        'budget' => (int) env('AI_REWRITE_BUDGET', 150),
        'repair' => filter_var(env('AI_REWRITE_REPAIR', true), FILTER_VALIDATE_BOOL),

        // The most tokens one answer may take: 800 words at 2 to 3 tokens a Vietnamese word, a text that came out
        // longer, the tags and the answer's JSON.
        'max_tokens' => (int) env('AI_REWRITE_MAX_TOKENS', 8000),

        // Slots of its own, so a small fix never waits for a long post: one per website, one for the platform.
        'concurrent' => (int) env('AI_REWRITE_CONCURRENT', 1),
        'platform' => (int) env('AI_REWRITE_PLATFORM', 1),

        // What an edit costs in AI words: the words that come back and are used, times this, never more than was
        // held before the call. Unchanged, refused or failed costs nothing.
        'words_per_word' => 6,

        // The most of one request (Shared\Ai\Editing\EditLimits); over a limit is refused, never shortened. A
        // longer text is sent in parts.
        'limits' => [
            // the words one call may write, so its answer fits in `timeout`
            'words' => 800,
            'passages' => 200,
            // questions, and sources
            'lines' => 20,
            // everything sent, tags included: about 8,000 tokens of Vietnamese
            'characters' => 24000,
        ],
    ],

    // The one question the quality check of a text asks a model (Shared\Ai\AnthropicTextEditor::check): which
    // of the reader's questions are open, which passages stray, whether the call to action is a real one. Free for
    // the customer, so it runs on the small model; its cost is recorded in the ledger as `rewrite`. Off until
    // `enabled` is true, key or not. Optional environment names: AI_CHECK_ENABLED, AI_CHECK_PROVIDER,
    // AI_CHECK_MODEL, AI_CHECK_TIMEOUT, AI_CHECK_BUDGET, AI_CHECK_REPAIR, AI_CHECK_MAX_TOKENS,
    // AI_CHECK_CONCURRENT, AI_CHECK_PLATFORM.
    'check' => [
        'enabled' => filter_var(env('AI_CHECK_ENABLED', false), FILTER_VALIDATE_BOOL),
        'provider' => env('AI_CHECK_PROVIDER', 'anthropic'),
        'model' => env('AI_CHECK_MODEL', 'claude-haiku-4-5'),

        // as for `rewrite`; asked in the background too
        'timeout' => (int) env('AI_CHECK_TIMEOUT', 30),
        'budget' => (int) env('AI_CHECK_BUDGET', 45),
        'repair' => filter_var(env('AI_CHECK_REPAIR', true), FILTER_VALIDATE_BOOL),
        'max_tokens' => (int) env('AI_CHECK_MAX_TOKENS', 1000),
        'concurrent' => (int) env('AI_CHECK_CONCURRENT', 1),
        'platform' => (int) env('AI_CHECK_PLATFORM', 1),

        // a whole post and its questions
        'limits' => [
            'passages' => 400,
            'lines' => 40,
            'characters' => 32000,
        ],
    ],

    // Learning a website's manner of writing from its own posts (Shared\Ai\AnthropicVoiceLearner): choices from a
    // closed list, made once and kept with the website's settings. Free for the customer, so it runs on the small
    // model, a few times a day at most (Admin\Support\Ai\AiVoiceRuns); its cost is recorded in the ledger as
    // `write_post`. Off until `enabled` is true, key or not. Optional environment names: AI_LEARN_VOICE_ENABLED,
    // AI_LEARN_VOICE_PROVIDER, AI_LEARN_VOICE_MODEL, AI_LEARN_VOICE_TIMEOUT, AI_LEARN_VOICE_MAX_TOKENS,
    // AI_LEARN_VOICE_CONCURRENT, AI_LEARN_VOICE_PLATFORM.
    'learn_voice' => [
        'enabled' => filter_var(env('AI_LEARN_VOICE_ENABLED', false), FILTER_VALIDATE_BOOL),
        'provider' => env('AI_LEARN_VOICE_PROVIDER', 'anthropic'),
        'model' => env('AI_LEARN_VOICE_MODEL', 'claude-haiku-4-5'),

        // one call and no repair, so the budget is the call's own time; asked in the background
        'timeout' => (int) env('AI_LEARN_VOICE_TIMEOUT', 40),
        'budget' => (int) env('AI_LEARN_VOICE_TIMEOUT', 40),
        // one short code for each of ten fields
        'max_tokens' => (int) env('AI_LEARN_VOICE_MAX_TOKENS', 600),
        'concurrent' => (int) env('AI_LEARN_VOICE_CONCURRENT', 1),
        'platform' => (int) env('AI_LEARN_VOICE_PLATFORM', 1),
    ],

    // AI words one plan brings a month (Asia/Ho_Chi_Minh) when it names no number, and a customer with
    // no plan has (FeatureRegistry `ai.words_monthly`, pooled over the customer's websites: no website
    // override).
    // Source words sent are counted, pooled per customer (ai_usage_monthly).
    'words_monthly' => (int) env('AI_WORDS_MONTHLY', 20000),

    // Each model's list price (see $prices above).
    'prices' => $prices,

    // `php artisan ai:eval <task>`: the models compared when no --model is named (comma-separated;
    // the job's own model is always one).
    'eval' => [
        'models' => env('AI_EVAL_MODELS', ''),
    ],

];
