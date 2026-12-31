<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Media;

/** Where a pick of pictures at another service stands (PickTicket). */
enum PickState: string
{
    /** The person is still at the service. */
    case Waiting = 'waiting';
    /** The chosen files can be fetched. */
    case Ready = 'ready';
    /** The person chose nothing. */
    case Cancelled = 'cancelled';
    /** The service, or our side of it, did not finish; PickTicket::$reason says which. */
    case Failed = 'failed';
}
