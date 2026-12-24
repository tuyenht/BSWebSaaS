{{-- Board c-dat-lai-mat-khau, «lời mời thành viên đang chờ»: what the account sent, to withdraw. The first
     three rows, then «Xem thêm» opens the rest in place. A row keeps its place once withdrawn, or once it
     turns out the person accepted first. The button is busy, never disabled, while it works: a disabled one
     would drop the focus.
     With nothing to list there is no box; an account on more websites than were read still gets the line
     that says so, as the page cannot tell what was sent on the others. For such an account the heading
     counts the websites read, not the account.
     «reload within … of the block»: every page with this box follows the press, and the right to the list
     runs from that press; opening the page again does not extend it.
     $invitations, $moreInvitations, $moreSites: SentInvitations::list() · $back: the sign-in address, for the pages that end here. --}}
@php
    $total = count($invitations);
    $sites = \App\Modules\Admin\Support\SentInvitations::SITES;
    $sitesLine = $moreSites ? __('auth.not_me_inv_sites', ['n' => $sites]) : null;
    $heading = ($moreSites ? 'auth.not_me_inv_read_' : 'auth.not_me_inv_').match (true) {
        $moreInvitations => 'over',
        $total === 1 => 'one',
        default => 'n',
    };
@endphp
@if ($total > 0)
<section class="rp-inv" aria-labelledby="rp-inv-h" x-data="{ all: false }" wire:key="rp-inv">
    <b id="rp-inv-h"><x-bs-admin::icon name="ri-user-shared" /><span>{{ __($heading, ['n' => $total, 'sites' => $sites]) }}</span></b>
    <p class="rp-hint">{{ __('auth.not_me_inv_hint', ['hours' => \App\Modules\Admin\Support\EmailChangeReversals::LOOKBACK_HOURS]) }}</p>
    <ul class="rp-inv-list" x-ref="rows">
        @foreach ($invitations as $row)
            @php
                $press = "withdrawInvitation('{$row['ulid']}')";
                $groups = implode(', ', array_map(static fn (array $g): string => \App\Modules\Rbac\Support\RoleLabel::forName($g['name'], $g['system']), $row['groups']));
                $again = in_array($row['state'], ['failed', 'too_fast'], true);
            @endphp
            <li class="rp-inv-row" wire:key="inv-row-{{ $row['ulid'] }}" @if ($loop->index >= 3) x-show="all" x-cloak @endif>
                <div class="rp-inv-who">{{ $row['email'] }}<small>{{ $groups === ''
                    ? __('auth.not_me_inv_meta_no_group', ['site' => $row['site'], 'at' => $row['at']])
                    : __('auth.not_me_inv_meta', ['site' => $row['site'], 'groups' => $groups, 'at' => $row['at']]) }}</small></div>
                @if ($row['state'] === 'withdrawn')
                    <p class="rp-inv-ok" role="status" id="inv-{{ $row['ulid'] }}" tabindex="-1"><x-bs-admin::icon name="ri-checkbox-circle" /><span>{{ __('admin.members.inv_revoked', ['email' => $row['email']]) }}</span></p>
                @elseif ($row['state'] === 'joined')
                    <p class="rp-inv-note" role="status" id="inv-{{ $row['ulid'] }}" tabindex="-1"><x-bs-admin::icon name="ri-user-follow" /><span>{{ __('auth.not_me_inv_joined', ['email' => $row['email'], 'site' => $row['site']]) }}</span></p>
                @else
                    <button type="button" class="rp-inv-btn" aria-busy="false" wire:click="{{ $press }}" wire:target="{{ $press }}" wire:loading.attr="aria-busy"
                            aria-label="{{ __($again ? 'auth.not_me_inv_retry_aria' : 'auth.not_me_inv_cancel_aria', ['email' => $row['email']]) }}">
                        <x-bs-admin::icon :name="$again ? 'ri-refresh' : 'ri-close-circle'" wire:loading.remove wire:target="{{ $press }}" />
                        <x-bs-admin::icon name="ri-loader-4" wire:loading wire:target="{{ $press }}" />
                        <span wire:loading.remove wire:target="{{ $press }}">{{ $again ? __('auth.not_me_inv_retry') : __('auth.not_me_inv_cancel') }}</span>
                        <span wire:loading wire:target="{{ $press }}">{{ __('auth.not_me_inv_cancelling') }}</span>
                    </button>
                    @if ($again)
                        <p class="rp-inv-err" role="alert"><x-bs-admin::icon name="ri-error-warning" /><span>{{ $row['state'] === 'too_fast'
                            ? __('auth.too_many_attempts', ['seconds' => $this->invitationWait()])
                            : __('auth.not_me_inv_failed') }}</span></p>
                    @endif
                @endif
            </li>
        @endforeach
    </ul>
    @if ($moreInvitations)
        <p class="rp-hint">{{ __('auth.not_me_inv_cut', ['n' => $total, 'minutes' => \App\Modules\Admin\Support\SentInvitations::MINUTES]) }}</p>
    @endif
    @if ($sitesLine !== null)
        <p class="rp-hint">{{ $sitesLine }}</p>
    @endif
    @if ($total > 3)
        <button type="button" class="rp-alt" aria-expanded="false" x-show="!all"
                x-on:click="all = true; $nextTick(() => $refs.rows.children[3]?.querySelector('button')?.focus())"><x-bs-admin::icon name="ri-arrow-down-s" />{{ __('auth.not_me_inv_more', ['n' => $total - 3]) }}</button>
    @endif
    @if ($back !== null)
        <div class="rp-acts">
            <a href="{{ $back }}" class="rp-back"><x-bs-admin::icon name="ri-arrow-left" />{{ __('auth.not_me_to_login') }}</a>
        </div>
    @endif
</section>
@elseif ($sitesLine !== null)
    <p class="rp-hint" wire:key="rp-inv-sites">{{ $sitesLine }}</p>
@endif
