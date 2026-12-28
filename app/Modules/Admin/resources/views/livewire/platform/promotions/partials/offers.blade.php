{{-- board 9a: at most two offers of a promotion, one a line, then how many more there are --}}
@foreach (\App\Modules\Admin\Support\Promotions\PromotionText::benefits(array_slice($row['benefits'], 0, 2), $items) as $line)
    <span class="block">{{ $line }}</span>
@endforeach
@if (count($row['benefits']) > 2)
    <span class="block text-text-muted">{{ __('admin.promo_more_benefits', ['n' => count($row['benefits']) - 2]) }}</span>
@endif
