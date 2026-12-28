<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

/**
 * Parts of a character class (PCRE, with the u flag) that name a script. The plain name of a script (`\p{Han}`) means
 * every sign used with it, a list that grows with the library: newer ones count signs in it that other texts use too,
 * such as the loose marks of «ạ» and «ã», «·» or «《». So a pattern names a script by its own characters
 * (`\p{sc:Thai}`, `\p{sc:Latin}`), and those whose shared signs matter as here. Hiragana shares none that Katakana
 * does not have.
 */
final class ScriptSigns
{
    /** Han with the signs it shares with other scripts («、», «。», «「»…), as Unicode 15 has them. */
    public const string HAN = '\p{sc:Han}\x{3001}-\x{3003}\x{3006}\x{3008}-\x{3011}\x{3013}-\x{301F}\x{302A}-\x{302D}\x{3030}\x{3037}\x{303C}-\x{303F}\x{30FB}\x{3190}-\x{319F}\x{31C0}-\x{31E3}\x{3220}-\x{3247}\x{3280}-\x{32B0}\x{32C0}-\x{32CB}\x{32FF}\x{3358}-\x{3370}\x{337B}-\x{337F}\x{33E0}-\x{33FE}\x{A700}-\x{A707}\x{FE45}-\x{FE46}\x{FF61}-\x{FF65}\x{1D360}-\x{1D371}\x{1F250}-\x{1F251}';

    /** Katakana with the signs Japanese shares with other scripts («ー», «、», «・», «「»…), as Unicode 15 has them. */
    public const string KATAKANA = '\p{sc:Katakana}\x{3001}-\x{3003}\x{3008}-\x{3011}\x{3013}-\x{301F}\x{3030}-\x{3035}\x{3037}\x{303C}-\x{303D}\x{3099}-\x{309C}\x{30A0}\x{30FB}-\x{30FC}\x{FE45}-\x{FE46}\x{FF61}-\x{FF65}\x{FF70}\x{FF9E}-\x{FF9F}';

    /** Hangul with the signs it shares with other scripts («、», «。», «「»…), as Unicode 15 has them. */
    public const string HANGUL = '\p{sc:Hangul}\x{3001}-\x{3003}\x{3008}-\x{3011}\x{3013}-\x{301F}\x{3030}\x{3037}\x{30FB}\x{FE45}-\x{FE46}\x{FF61}-\x{FF65}';
}
