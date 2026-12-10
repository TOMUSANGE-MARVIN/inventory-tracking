@php
    $i = fn (string $icon) => "<i class='fas fa-{$icon}'></i>";
@endphp

<x-perfect-scrollbar as="nav" aria-label="main" wire:navigate:scroll class="flex flex-col flex-1 gap-0.5 px-3 pb-4">

    <x-sidebar.link title="{{ __('Dashboard') }}" href="{{ route('dashboard') }}" :isActive="request()->routeIs('dashboard', 'tracking.overview')" :icon="$i('th-large')" />

    @can('transfer_access')
        <x-sidebar.section :title="__('Stock tracking')" />
        @if (\App\Support\Branches::allows(app(\App\Services\StockTrackingService::class)->headOffice()?->id))
            <x-sidebar.link title="{{ __('Receive purchase order') }}" href="{{ route('tracking.purchase-orders') }}" :isActive="request()->routeIs('tracking.purchase-orders')" :icon="$i('clipboard-check')" />
        @endif
        <x-sidebar.link title="{{ __('Receive new stock') }}" href="{{ route('tracking.arrivals') }}" :isActive="request()->routeIs('tracking.arrivals')" :icon="$i('box-open')" />
        <x-sidebar.link title="{{ __('Transfers') }}" href="{{ route('tracking.transfers') }}" :isActive="request()->routeIs('tracking.transfers', 'tracking.dispatch', 'tracking.receive')" :icon="$i('truck')" />
        <x-sidebar.link title="{{ __('Scan station') }}" href="{{ route('tracking.station') }}" :isActive="request()->routeIs('tracking.station')" :icon="$i('qrcode')" />
        <x-sidebar.link title="{{ __('Where is this item?') }}" href="{{ route('tracking.lookup') }}" :isActive="request()->routeIs('tracking.lookup')" :icon="$i('map-marker-alt')" />
        <x-sidebar.link title="{{ __('Emergency purchases') }}" href="{{ route('tracking.emergency') }}" :isActive="request()->routeIs('tracking.emergency')" :icon="$i('shopping-basket')" />
        <x-sidebar.link title="{{ __('Client requests') }}" href="{{ route('tracking.client-requests') }}" :isActive="request()->routeIs('tracking.client-requests')" :icon="$i('concierge-bell')" />
        <x-sidebar.link title="{{ __('Stock take') }}" href="{{ route('tracking.stocktake') }}" :isActive="request()->routeIs('tracking.stocktake')" :icon="$i('clipboard-list')" />
        <x-sidebar.link title="{{ __('Missing items') }}" href="{{ route('tracking.missing') }}" :isActive="request()->routeIs('tracking.missing')" :icon="$i('exclamation-triangle')" />
        <x-sidebar.link title="{{ __('Refills') }}" href="{{ route('tracking.refills') }}" :isActive="request()->routeIs('tracking.refills')" :icon="$i('redo-alt')" />
        <x-sidebar.link title="{{ __('Movement history') }}" href="{{ route('tracking.history') }}" :isActive="request()->routeIs('tracking.history')" :icon="$i('history')" />
        <x-sidebar.link title="{{ __('Reports') }}" href="{{ route('tracking.reports') }}" :isActive="request()->routeIs('tracking.reports') && request('tab') !== 'activity'" :icon="$i('chart-line')" />
        <x-sidebar.link title="{{ __('Activity log') }}" href="{{ route('tracking.reports', ['tab' => 'activity']) }}" :isActive="request()->routeIs('tracking.reports') && request('tab') === 'activity'" :icon="$i('stream')" />
        <x-sidebar.link title="{{ __('Print labels') }}" href="{{ route('tracking.labels') }}" :isActive="request()->routeIs('tracking.labels')" :icon="$i('tags')" />
    @endcan

    @role('admin')
        <x-sidebar.section :title="__('Administration')" />
        <x-sidebar.link title="{{ __('Team & access') }}" href="{{ route('team.index') }}" :isActive="request()->routeIs('team.index')" :icon="$i('users')" />
        <x-sidebar.link title="{{ __('Locations') }}" href="{{ route('warehouses.index') }}" :isActive="request()->routeIs('warehouses.index')" :icon="$i('warehouse')" />
        <x-sidebar.link title="{{ __('Existing system link') }}" href="{{ route('integration.status') }}" :isActive="request()->routeIs('integration.status')" :icon="$i('exchange-alt')" />
        <x-sidebar.link title="{{ __('Backups') }}" href="{{ route('backup.index') }}" :isActive="request()->routeIs('backup.index')" :icon="$i('database')" />
    @endrole
</x-perfect-scrollbar>
