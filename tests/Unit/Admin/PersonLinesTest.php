<?php

use App\Modules\Admin\Support\PersonLines;

/*
 * «Người tạo» has one line for each way the website names people. The standing is what the database answers:
 * the website's own id for a member, 0 for the platform's staff, null for neither.
 */

it('gives a member a line of their own, the staff one line and everybody else one', function (): void {
    expect(PersonLines::group(7))->toBeNull()
        ->and(PersonLines::group('7'))->toBeNull()
        ->and(PersonLines::group(0))->toBe('staff')
        ->and(PersonLines::group('0'))->toBe('staff')
        ->and(PersonLines::group(null))->toBe('left');
});

it('covers a person by their own code or by the line of their group, never a member by a group', function (): void {
    expect(PersonLines::covers(['A'], 'A', 7))->toBeTrue()
        ->and(PersonLines::covers(['staff', 'left'], 'A', 7))->toBeFalse()
        ->and(PersonLines::covers(['staff'], 'B', 0))->toBeTrue()
        ->and(PersonLines::covers(['left'], 'B', 0))->toBeFalse()
        ->and(PersonLines::covers(['left'], 'C', null))->toBeTrue()
        ->and(PersonLines::covers(['support', '0', ''], 'C', null))->toBeFalse()
        ->and(PersonLines::covers([], 'C', null))->toBeFalse();
});

it('reads the code of one person of a group as the group\'s line, but the reader\'s own', function (): void {
    $here = ['MEMBER' => 7, 'STAFF1' => 0, 'STAFF2' => 0, 'GONE' => null];

    expect(PersonLines::settle(['STAFF1', 'MEMBER', 'STAFF2', 'GONE', 'nobody', 'left'], $here, 'MEMBER'))->toBe(['staff', 'MEMBER', 'left', 'nobody'])
        ->and(PersonLines::settle(['STAFF1', 'STAFF2'], $here, 'STAFF1'))->toBe(['STAFF1', 'staff'])
        ->and(PersonLines::settle([], $here, 'MEMBER'))->toBe([]);
});
