<?php

declare(strict_types=1);

it('marks the admin search box as a search, so saved-login fillers leave it empty', function (): void {
    $html = (string) $this->blade('<x-bs-admin::search id="leads-search" label="Tìm theo tên, email hoặc số điện thoại" />');

    expect($html)->toContain('type="search"')
        ->toContain('autocomplete="off"')
        ->toContain('data-1p-ignore')
        ->toContain('data-lpignore="true"')
        ->toContain('data-bwignore="true"')
        ->toContain('data-form-type="other"');
});
