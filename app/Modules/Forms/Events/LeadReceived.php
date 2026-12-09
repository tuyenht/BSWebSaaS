<?php

declare(strict_types=1);

namespace App\Modules\Forms\Events;

use App\Modules\Forms\Models\FormSubmission;

/**
 * A clean lead (not spam) with a valid email address was saved, inside the request's website and
 * transaction. Fired synchronously by SubmitForm, so a listener can still read the website's settings
 * under RLS; anything it sends must wait for the commit itself (DB::afterCommit).
 *
 * `locale` is the language of the page the visitor sent the form from (StoreLeadRequest).
 */
final readonly class LeadReceived
{
    public function __construct(
        public FormSubmission $submission,
        public string $email,
        public string $locale,
    ) {}
}
