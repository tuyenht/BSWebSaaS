<?php

/*
 * The «Cài đặt cookie» dialog's buttons as the board (c-dong-y-cookie, part 3) draws them: from 768px they
 * sit at the right of the dialog's foot, each as wide as its words with at least 132px, never stretched
 * into equal columns across the whole foot; on a phone they stack, full width (part 2c).
 */

it('puts the dialog buttons at the right, as wide as their words, from 768px', function (): void {
    $css = (string) file_get_contents(resource_path('css/sf-consent.css'));
    preg_match('/@media \(min-width: 768px\) \{\s*\.sf-cookie-dlg \{.*?\n\}/s', $css, $wide);
    $block = $wide[0] ?? '';

    preg_match('/\.sf-cookie-dlg__foot \{([^}]*)\}/', $block, $foot);
    preg_match('/\.sf-cookie-dlg__foot \.sf-cookie__btn \{([^}]*)\}/', $block, $button);

    expect($block)->not->toBe('')
        ->and($foot[1] ?? '')->toContain('display: flex;')->toContain('justify-content: flex-end;')->toContain('flex-wrap: wrap;')
        ->not->toContain('grid-auto-columns: 1fr')
        ->and($button[1] ?? '')->toContain('width: auto;')->toContain('min-width: 132px;');
});

it('stacks the dialog buttons full width on a phone', function (): void {
    $css = (string) file_get_contents(resource_path('css/sf-consent.css'));
    preg_match('/\n\.sf-cookie-dlg__foot \{([^}]*)\}/', $css, $phone);
    preg_match('/\n\.sf-cookie__btn \{([^}]*)\}/', $css, $button);

    expect($phone[1] ?? '')->toContain('display: grid;')->toContain('grid-auto-rows: 1fr;')
        ->and($button[1] ?? '')->toContain('width: 100%;');
});
