<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Catalog;

use RuntimeException;

/**
 * A save of a product's language version refused because that language's draft changed since the form
 * opened (Catalog\Editor::persistTranslation): another tab published it with «Đăng», or AI wrote one
 * while the form showed the language empty. Nothing was written; the member reloads the page to see
 * what is stored. The message is the plain-language sentence to show, already translated.
 */
final class LangDraftChanged extends RuntimeException {}
