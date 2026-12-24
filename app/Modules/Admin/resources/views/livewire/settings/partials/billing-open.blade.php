{{-- The way into one order: «Trả tiền» while it waits, else «Xem». Named after the order for a screen reader. --}}
<x-bs-admin::button :href="route('admin.billing.order', ['code' => $order['code']])" :variant="$state === 'open' ? 'solid' : 'outline'" :color="$state === 'open' ? 'primary' : 'secondary'"
                    :aria-label="__('admin.bl.open_aria', ['action' => __($state === 'open' ? 'admin.bl.pay' : 'admin.bl.view'), 'code' => $order['code']])">
    @if ($state === 'open')<x-bs-admin::icon name="ri-qr-code" class="size-ic shrink-0" />@endif
    {{ __($state === 'open' ? 'admin.bl.pay' : 'admin.bl.view') }}
</x-bs-admin::button>
