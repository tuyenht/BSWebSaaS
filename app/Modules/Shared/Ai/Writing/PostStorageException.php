<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

use RuntimeException;

/** A stored part of a post has another shape than its toStorage() writes: none of it is read. Carries no stored text. */
final class PostStorageException extends RuntimeException
{
    public function __construct(string $what)
    {
        parent::__construct("A stored post cannot be read: {$what} is not in the shape it is stored in.");
    }
}
