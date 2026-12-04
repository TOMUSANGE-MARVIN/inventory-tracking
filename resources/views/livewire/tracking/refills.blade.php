@php
    $th = 'px-4 py-2.5 text-left text-xs font-medium text-gray-500 dark:text-gray-400 whitespace-nowrap';
    $td = 'px-4 py-2.5 text-sm text-gray-800 dark:text-gray-200';
    $atHq = $rows->filter(fn ($r) => $r['item']->warehouse_id === $hqId)->count();
@endphp

<div class="space-y-5">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold tracking-tight text-gray-900 dark:text-white">{{ __('Refills') }}</h1>
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Refillable items that are used up. Refill one and it goes back into stock with the same barcode.') }}</p>
        </div>
        @can('transfer_create')
            <a href="{{ route('tracking.dispatch') }}" wire:navigate class="btn-secondary py-2"><i class="fas fa-truck"></i>{{ __('Send empties to Head Office') }}</a>
        @endcan
    </div>

    <div class="grid grid-cols-2 xl:grid-cols-4 gap-4">
        @foreach ([
            [__('Need refill'), $rows->count(), 'redo-alt', 'bg-[#eda100]/15 text-[#a06d00] dark:text-[#f2c45a]'],
            [__('At Head Office'), $atHq, 'warehouse', 'bg-[#2a78d6]/12 text-[#1f62b3] dark:text-[#8db8f0]'],
            [__('At branches'), $rows->count() - $atHq, 'store', 'bg-[#6250d6]/12 text-[#4f3fb8] dark:text-[#b0a6f0]'],
            [__('Refilled this month'), $refilledThisMonth, 'check-circle', 'bg-[#1baf7a]/12 text-[#13805a] dark:text-[#7fd6b5]'],
        ] as [$label, $value, $icon, $chip])
            <div class="panel p-4 flex items-start justify-between gap-2">
                <div>
                    <div class="text-xs sm:text-sm text-gray-600 dark:text-gray-300">{{ $label }}</div>
                    <div class="mt-1 text-lg sm:text-2xl font-bold text-gray-900 dark:text-white">{{ number_format($value) }}</div>
                </div>
                <span class="w-9 h-9 shrink-0 rounded-lg grid place-items-center {{ $chip }}"><i class="fas fa-{{ $icon }} text-sm"></i></span>
            </div>
        @endforeach
    </div>

    <div class="grid grid-cols-1 xl:grid-cols-12 gap-4">
        <div class="xl:col-span-5 space-y-4">
            <x-tracking.scanner id="refill-reader" />
            <x-tracking.flash :flash="$flash" />
            @if ($refilling)
                @php
                    $unit = $refilling->product?->baseUnit();
                @endphp
                <div class="panel p-4 space-y-3 ring-2 ring-primary-500/40">
                    <div class="flex items-start justify-between gap-2">
                        <div>
                            <div class="font-semibold text-gray-900 dark:text-white"><span class="font-mono">{{ $refilling->code }}</span> · {{ $refilling->product?->name }}</div>
                            <div class="text-xs text-gray-500">{{ $refilling->warehouse?->name }} · {{ __('holds :n', ['n' => \App\Support\Quantity::format($refilling->capacity(), $unit)]) }}</div>
                        </div>
                        <button type="button" wire:click="cancel" class="text-gray-400 hover:text-gray-600" aria-label="{{ __('Cancel') }}"><i class="fas fa-times"></i></button>
                    </div>
                    <div class="grid grid-cols-2 gap-2">
                        @foreach ([\App\Models\ItemRefill::REPACK => ['box-open', __('Repacked from bulk')], \App\Models\ItemRefill::PURCHASED => ['shopping-bag', __('Bought refill')]] as $value => [$icon, $label])
                            <button type="button" wire:click="$set('type', '{{ $value }}')" @class(['px-3 py-2 rounded-lg text-sm font-medium border-2 inline-flex items-center justify-center gap-2',
                                'border-primary-600 bg-primary-50 text-primary-800 dark:bg-primary-900/30 dark:text-primary-200' => $type === $value,
                                'border-gray-200 dark:border-gray-700 text-gray-700 dark:text-gray-300' => $type !== $value])><i class="fas fa-{{ $icon }}"></i>{{ $label }}</button>
                        @endforeach
                    </div>
                    @if ($type === \App\Models\ItemRefill::REPACK)
                        <label class="block text-xs text-gray-600 dark:text-gray-300">{{ __('Filled from (scan the bulk item\'s label)') }}
                            <input type="text" wire:model.live.debounce.400ms="sourceCode" placeholder="SP-…" class="form-field mt-0.5 w-full font-mono">
                        </label>
                        @if ($source)
                            <p class="text-xs text-gray-600 dark:text-gray-300">{{ $source->product?->name }} · {{ __(':left left', ['left' => \App\Support\Quantity::format($source->remainingQuantity(), $source->product?->baseUnit())]) }} · {{ $source->warehouse?->name }}</p>
                        @endif
                    @endif
                    <div class="flex flex-wrap gap-2 items-end">
                        <label class="text-xs text-gray-600 dark:text-gray-300">{{ __('Amount filled (:unit)', ['unit' => $unit]) }}
                            <input type="number" min="0" step="any" wire:model="quantity" class="form-field mt-0.5 w-32 block">
                        </label>
                        <input type="text" wire:model="note" placeholder="{{ __('Note (optional)') }}" class="form-field flex-1 min-w-40">
                    </div>
                    <button type="button" wire:click="save" wire:loading.attr="disabled" class="btn-primary w-full"><i class="fas fa-fill-drip"></i>{{ __('Save refill') }}</button>
                </div>
            @else
                <p class="text-xs text-gray-500">{{ __('Scan a container that is marked “Needs refill”, then (if repacking) the bulk item it was filled from.') }}</p>
            @endif

            <x-dash.card :title="__('Recently refilled')">
                <ul class="divide-y divide-gray-100 dark:divide-gray-800 text-sm -my-2">
                    @forelse ($refilled as $refill)
                        <li wire:key="rf-{{ $refill->id }}" class="py-2 flex items-center justify-between gap-2">
                            <div class="min-w-0">
                                <div class="truncate"><span class="font-mono">{{ $refill->item?->code }}</span> · {{ $refill->item?->product?->name }}</div>
                                <div class="text-xs text-gray-500">
                                    {{ $refill->typeLabel() }}@if ($refill->source) {{ __('from :code', ['code' => $refill->source->code]) }}@endif
                                    · {{ \App\Support\Quantity::format((float) $refill->quantity_base, $refill->item?->product?->baseUnit()) }}
                                    · {{ $refill->warehouse?->name }} · {{ $refill->created_at->format('d M H:i') }} · {{ $refill->user?->name }}
                                </div>
                            </div>
                            <span class="whitespace-nowrap px-2 py-0.5 rounded-full text-xs font-medium {{ \App\Enums\ScanAction::REFILLED->color() }}">{{ __('Refill no. :n', ['n' => $refill->refill_no]) }}</span>
                        </li>
                    @empty
                        <li class="py-6 text-center text-gray-500">{{ __('Nothing refilled yet.') }}</li>
                    @endforelse
                </ul>
            </x-dash.card>
        </div>

        <x-dash.card :title="__('Waiting for a refill')" :subtitle="__('Grouped by where they are now')" class="xl:col-span-7">
            <div class="flex flex-wrap gap-2 mb-3">
                <input type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('Search code or product…') }}" class="form-field flex-1 min-w-40 py-1.5">
                @if ($locations->count() > 1)
                    <select wire:model.live="warehouse" class="form-field py-1.5">
                        <option value="">{{ __('All locations') }}</option>
                        @foreach ($locations as $w)
                            <option value="{{ $w->id }}">{{ $w->name }}</option>
                        @endforeach
                    </select>
                @endif
            </div>
            @forelse ($byLocation as $location => $group)
                <h3 class="mt-4 first:mt-0 mb-1 text-sm font-semibold text-gray-900 dark:text-white"><i class="fas fa-map-marker-alt text-gray-400 mr-1"></i>{{ $location }} <span class="font-normal text-gray-500">· {{ $group->count() }}</span></h3>
                <div class="-mx-4 sm:-mx-5 overflow-x-auto">
                    <table class="w-full">
                        <thead class="border-y border-gray-100 dark:border-gray-800"><tr>
                            <th class="{{ $th }}">{{ __('Item') }}</th><th class="{{ $th }}">{{ __('Product') }}</th><th class="{{ $th }}">{{ __('Emptied') }}</th><th class="{{ $th }} text-right">{{ __('Clients last fill') }}</th><th class="{{ $th }} text-right">{{ __('Refills so far') }}</th><th class="{{ $th }}"></th>
                        </tr></thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @foreach ($group as $r)
                                <tr wire:key="w-{{ $r['item']->id }}">
                                    <td class="{{ $td }}"><a href="{{ route('tracking.lookup', ['code' => $r['item']->code]) }}" wire:navigate class="font-mono whitespace-nowrap text-primary-600 hover:underline">{{ $r['item']->code }}</a></td>
                                    <td class="{{ $td }}">{{ $r['item']->product?->name }}</td>
                                    <td class="{{ $td }} whitespace-nowrap">{{ $r['emptied_at']?->format('d M Y') ?? '—' }}</td>
                                    <td class="{{ $td }} text-right tabular-nums">{{ $r['clients'] }}</td>
                                    <td class="{{ $td }} text-right tabular-nums">{{ $r['item']->refill_count }}</td>
                                    <td class="{{ $td }} text-right"><button type="button" wire:click="start({{ $r['item']->id }})" class="btn-primary px-3 py-1.5 text-xs"><i class="fas fa-fill-drip"></i>{{ __('Refill') }}</button></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @empty
                <p class="py-10 text-center text-sm text-gray-500"><i class="fas fa-check-circle text-[#1baf7a] mr-1"></i>{{ __('Nothing is waiting for a refill.') }}</p>
            @endforelse
        </x-dash.card>
    </div>
</div>
