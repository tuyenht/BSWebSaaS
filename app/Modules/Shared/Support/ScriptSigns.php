<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

/**
 * Parts of a character class (PCRE, with the u flag) for scripts whose plain name would take in too much. `\p{Katakana}`
 * and `\p{Thai}` mean every sign used with the script, a list that grows with the library: newer ones count the loose
 * marks of Vietnamese letters in it («ạ» written as a and a dot is Katakana then, «ã» is Thai). So Thai is written
 * `\p{sc:Thai}`, its own characters, and Katakana as here.
 */
final class ScriptSigns
{
    /** Katakana with the signs Japanese shares with other scripts («ー», «、», «・», «「»…), as Unicode 15 has them. */
    public const string KATAKANA = '\p{sc:Katakana}\x{3001}-\x{3003}\x{3008}-\x{3011}\x{3013}-\x{301F}\x{3030}-\x{3035}\x{3037}\x{303C}-\x{303D}\x{3099}-\x{309C}\x{30A0}\x{30FB}-\x{30FC}\x{FE45}-\x{FE46}\x{FF61}-\x{FF65}\x{FF70}\x{FF9E}-\x{FF9F}';
}
