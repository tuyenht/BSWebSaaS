{{-- The top bar's bell, a website's and the platform console's: the shared bell frame (partials/bell-frame)
     with this component's unread count, list and actions ($platform: the console's). --}}
@include('admin::partials.bell-frame', ['still' => false])
