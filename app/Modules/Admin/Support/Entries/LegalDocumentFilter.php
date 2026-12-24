<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Entries;

/**
 * What the «Văn bản» list asks for beyond every other list (EntryListFilter::$documents), already cleaned
 * by the screen: the document filters (any of the values within a group, every group together), and the
 * search words read as a document's number: a kind named first («Quyết định số 15») narrows to that kind,
 * and the words after it are looked for in the number and the title.
 */
final readonly class LegalDocumentFilter
{
    /**
     * @param  list<int>  $years  years issued
     * @param  list<string>  $issuers
     * @param  list<string>  $states  as LegalDocumentDetail::whereState() names them
     * @param  list<int>  $searchKinds  category ids of the kind the search names first (and those under it), none when it names none
     * @param  string  $searchRest  the search without that kind
     */
    public function __construct(
        public array $years = [],
        public array $issuers = [],
        public array $states = [],
        public array $searchKinds = [],
        public string $searchRest = '',
    ) {}

    /** Is any document filter on (the search aside)? */
    public function filtering(): bool
    {
        return $this->years !== [] || $this->issuers !== [] || $this->states !== [];
    }
}
