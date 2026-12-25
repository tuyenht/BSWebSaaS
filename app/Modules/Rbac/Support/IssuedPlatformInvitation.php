<?php

declare(strict_types=1);

namespace App\Modules\Rbac\Support;

use App\Modules\Rbac\Models\PlatformInvitation;
use SensitiveParameter;

/** An invitation just issued, with the plain token its mail carries: the only moment it exists here. */
final readonly class IssuedPlatformInvitation
{
    public function __construct(
        public PlatformInvitation $invitation,
        #[SensitiveParameter] public string $token,
    ) {}
}
