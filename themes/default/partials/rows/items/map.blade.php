{{-- The places on a map ($rwPlaces: BranchMap::mapped), on a light ground ($rwGround); the browser fetches the map when it comes near. --}}
<div class="sf-rw__map{{ $rwGround }}">
@include('theme::partials.branch-map', ['places' => $rwPlaces, 'callLink' => $rwCall, 'uid' => 'ft_map'])
</div>
