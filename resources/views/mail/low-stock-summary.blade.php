<x-mail::message>
# {{ __('Low stock today') }}

{{ __('Everything at or below its minimum as of :time.', ['time' => now()->format('j M Y H:i')]) }}

@foreach ($byLocation as $place => $alerts)
## {{ $place }}

<x-mail::table>
| {{ __('Product') }} | {{ __('Left') }} | {{ __('Minimum') }} | {{ __('Low since') }} |
|:--|--:|--:|:--|
@foreach ($alerts as $alert)
| {{ $alert->product?->name }} | {{ $alert->level() }} | {{ $alert->minimum() }} | {{ $alert->raised_at->format('j M') }} |
@endforeach
</x-mail::table>
@endforeach

<x-mail::button :url="route('tracking.reports', ['tab' => 'alerts'])">
{{ __('See low stock') }}
</x-mail::button>

{{ config('app.name') }}
</x-mail::message>
