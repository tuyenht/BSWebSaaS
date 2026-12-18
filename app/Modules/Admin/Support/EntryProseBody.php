<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Cms\Support\EntryProseBody as ContentProseBody;

/**
 * The editor's «Soạn thảo» body under the name the admin screens use. The whole behaviour is the
 * content module's (Cms\Support\EntryProseBody), so a body written by the editor and one written by a
 * content action (CreateEntryDraft) are stored the same way.
 */
final readonly class EntryProseBody extends ContentProseBody {}
