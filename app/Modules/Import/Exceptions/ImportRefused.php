<?php

declare(strict_types=1);

namespace App\Modules\Import\Exceptions;

use DomainException;

/** One item refused for a reason of the import's own; the message is the sentence the person reads. */
final class ImportRefused extends DomainException {}
