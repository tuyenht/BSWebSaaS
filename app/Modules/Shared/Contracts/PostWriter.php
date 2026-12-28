<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

use App\Modules\Shared\Ai\AiUsageMeter;
use App\Modules\Shared\Ai\Writing\PostBrief;
use App\Modules\Shared\Ai\Writing\PostOutline;
use App\Modules\Shared\Ai\Writing\PostWriterException;
use App\Modules\Shared\Ai\Writing\WrittenFinish;
use App\Modules\Shared\Ai\Writing\WrittenOutline;
use App\Modules\Shared\Ai\Writing\WrittenSection;

/**
 * Writes a post from a customer's brief in three kinds of step: an outline, each of its rows, then the
 * titles and the excerpt (the Google title and description are SeoSuggester's). The swap point for the AI
 * behind it: the default binding (Shared\Support\NoPostWriter) writes nothing, so a caller never assumes
 * an AI service is installed.
 *
 * Every step is one provider call and at most one repair. What comes back is plain text in the language
 * asked, in the shape its type says; a figure the customer's own texts do not hold, and any certificate or
 * standard, is listed beside it (`toRead`, the exact words) for a person to check, and starts no repair. A
 * step that writes nothing throws, with the reason. $meter, when given, is told every provider call that
 * answered and the tokens it used, whether the step succeeded or threw.
 */
interface PostWriter
{
    /**
     * The rows of the post: 3 to 12, their words adding up to the length asked give or take a tenth, one
     * row for each ticked part that has one (PostBrief::rowExtras).
     *
     * @throws PostWriterException
     */
    public function outline(PostBrief $brief, ?AiUsageMeter $meter = null): WrittenOutline;

    /**
     * The blocks of row $index (from 0) of $outline, which the customer may have edited. No figure of
     * $endOfPrevious, $digest or $replaced counts as the customer's: one the brief lacks is listed again. Both
     * $digest and $replaced are held to the digest's limit, so a longer text is shortened by the caller.
     *
     * @param  string  $endOfPrevious  how the section before ends (WrittenSection::ending), so this one follows on
     * @param  string  $digest  the rows written so far in short (PostDigest::of), for a row that sums them up (PostExtra::sumsUp), which is written after them
     * @param  string  $replaced  the row's text so far, when it is written anew
     *
     * @throws PostWriterException
     */
    public function section(PostBrief $brief, PostOutline $outline, int $index, string $endOfPrevious = '', string $digest = '', string $replaced = '', ?AiUsageMeter $meter = null): WrittenSection;

    /**
     * Three titles and one excerpt for the written post.
     *
     * @param  string  $digest  the post in short (PostDigest::of)
     *
     * @throws PostWriterException
     */
    public function finish(PostBrief $brief, PostOutline $outline, string $digest, ?AiUsageMeter $meter = null): WrittenFinish;
}
