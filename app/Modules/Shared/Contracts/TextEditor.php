<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

use App\Modules\Shared\Ai\AiUsageMeter;
use App\Modules\Shared\Ai\Editing\CheckRequest;
use App\Modules\Shared\Ai\Editing\EditedText;
use App\Modules\Shared\Ai\Editing\EditRequest;
use App\Modules\Shared\Ai\Editing\TextEditorException;
use App\Modules\Shared\Ai\Editing\TextVerdict;

/**
 * Edits passages of a text that is already there, and judges such a text. The swap point for the AI behind it.
 * Each of the two is switched on by itself; while one is off it throws TextEditorFailure::Off.
 *
 * Each is one provider call and at most one repair. The text goes to the provider as data that gives no
 * instructions. $meter, when given, is told every provider call that answered and the tokens it used, whether
 * the call succeeded or threw.
 */
interface TextEditor
{
    /**
     * One instruction carried out on the passages asked for. A passage whose new text cannot be taken is left
     * alone after the repair (EditedText::$left) and spoils none of the others. Throws when nothing came of the
     * call at all: no text to use and no passage found good as it is.
     *
     * @throws TextEditorException
     */
    public function edit(EditRequest $request, ?AiUsageMeter $meter = null): EditedText;

    /**
     * Which questions the text leaves open, which passages stray from them, and whether its call to action is a
     * real one.
     *
     * @throws TextEditorException
     */
    public function check(CheckRequest $request, ?AiUsageMeter $meter = null): TextVerdict;
}
