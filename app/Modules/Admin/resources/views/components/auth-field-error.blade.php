{{--
    The error line under a field of the sign-in pages (board c-dat-lai-mat-khau, .rp-ferr), read out as
    soon as it appears. The field names it in aria-describedby.
--}}
<p {{ $attributes->merge(['class' => 'rp-ferr', 'role' => 'alert']) }}><x-bs-admin::icon name="ri-error-warning" /><span>{{ $slot }}</span></p>
