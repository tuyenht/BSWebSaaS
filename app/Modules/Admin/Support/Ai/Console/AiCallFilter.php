<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai\Console;

/** What «Nhật ký gọi AI» is narrowed to: part of a website's name, and how the call ended. */
final readonly class AiCallFilter
{
    public const string OK = 'ok';

    public const string FALLBACK = 'fallback';

    public const string FAILED = 'failed';

    public const string UNUSABLE = 'unusable';

    public const string REFUSED = 'refused';

    /**
     * The screen's results, in its order → the stored statuses each one covers. «Unusable» is a call the
     * provider was paid for whose answer was not written (skipped).
     *
     * @var array<string, non-empty-list<string>>
     */
    public const array RESULTS = [
        self::OK => ['ok'],
        self::FALLBACK => ['fallback'],
        self::FAILED => ['failed'],
        self::UNUSABLE => ['skipped'],
        self::REFUSED => ['refused'],
    ];

    private const int SEARCH_MAX = 100;

    private function __construct(public string $q, public string $result) {}

    /** From what a browser sent: a result that does not exist is none, a name is cut to a sane length. */
    public static function from(string $q, string $result): self
    {
        return new self(
            mb_substr(str_replace("\0", '', mb_scrub($q)), 0, self::SEARCH_MAX),
            array_key_exists($result, self::RESULTS) ? $result : '',
        );
    }

    /** The result a stored status is shown as. */
    public static function resultOf(string $status): string
    {
        foreach (self::RESULTS as $result => $statuses) {
            if (in_array($status, $statuses, true)) {
                return $result;
            }
        }

        return self::FAILED;
    }
}
