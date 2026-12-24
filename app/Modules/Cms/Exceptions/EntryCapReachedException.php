<?php

declare(strict_types=1);

namespace App\Modules\Cms\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;

/**
 * A new page or post refused because the website holds as many as its plan allows (EntryCap: the free
 * trial's cap, or the plan's number of pages). A refusal of the request like any other (403 when nothing
 * catches it), carrying the sentence a member reads; its own class so a bulk run can say why instead of
 * counting it as skipped.
 */
final class EntryCapReachedException extends AuthorizationException {}
