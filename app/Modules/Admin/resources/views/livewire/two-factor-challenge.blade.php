{{-- Step two by the authenticator app's code (or a recovery code), or a passkey: the shared part. --}}
@include('admin::partials.step-two', ['email' => false])
