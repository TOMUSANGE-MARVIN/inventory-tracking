<x-mail::message>
# {{ __('Low stock at :place', ['place' => $warehouse->name]) }}

{{ trans_choice('This product has reached its minimum:|These products have reached their minimum:', $alerts->count()) }}

<x-mail::table>
| {{ __('Product') }} | {{ __('Left') }} | {{ __('Minimum') }} |
|:--|--:|--:|
@foreach ($alerts as $alert)
| {{ $alert->product?->name }} | {{ $alert->level() }} | {{ $alert->minimum() }} |
@endforeach
</x-mail::table>

{{ __('Raise a requisition to Head Office in the usual way, or an emergency purchase if it cannot wait.') }}

<x-mail::button :url="route('tracking.reports', ['tab' => 'alerts'])">
{{ __('See low stock') }}
</x-mail::button>

{{ config('app.name') }}
</x-mail::message>
