<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use DomainException;

/**
 * A page template that cannot be applied, with the reason in the words the builder shows the member
 * (a picture of the template in the library's Trash, no right to add pictures, a picture not copied).
 * Nothing of the page changed.
 */
final class TemplateRefused extends DomainException {}
