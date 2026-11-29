<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use RuntimeException;

/** A website has no verified platform subdomain to build an account link on (AdminPlane::accountRoute). */
final class AccountHostMissing extends RuntimeException {}
