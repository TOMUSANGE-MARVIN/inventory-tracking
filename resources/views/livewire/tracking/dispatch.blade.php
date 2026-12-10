<div>
    <x-page-container title="{{ __('Dispatch to branch') }}" :breadcrumbs="[['label' => __('Stock tracking'), 'url' => route('tracking.overview')], ['label' => __('Transfers'), 'url' => route('tracking.transfers')], ['label' => __('Dispatch')]]">
        <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
            <div class="space-y-4">
                <div class="panel p-4 grid gap-3 sm:grid-cols-2">
                    <label class="block text-sm">
                        <span class="text-gray-700 dark:text-gray-300">{{ __('From') }}</span>
                        <select wire:model.live="fromWarehouseId" class="mt-1 w-full form-field">
                            @foreach ($fromWarehouses as $w)
                                <option value="{{ $w->id }}">{{ $w->name }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="block text-sm">
                        <span class="text-gray-700 dark:text-gray-300">{{ __('To') }}</span>
                        <select wire:model.live="toWarehouseId" class="mt-1 w-full form-field">
                            <option value="">{{ __('Select location…') }}</option>
                            @foreach ($warehouses as $w)
                                @if ($w->id != $fromWarehouseId)
                                    <option value="{{ $w->id }}">{{ $w->name }}</option>
                                @endif
                            @endforeach
                        </select>
                    </label>
                    @if ($requests->isNotEmpty() || $requestId)
                        <label class="block text-sm sm:col-span-2">
                            <span class="text-gray-700 dark:text-gray-300">{{ __('For their requisition or transfer order') }}</span>
                            <select wire:model.live="requestId" class="mt-1 w-full form-field">
                                <option value="">{{ __('None – not asked for in the existing system') }}</option>
                                @foreach ($requests as $r)
                                    <option value="{{ $r->id }}">{{ $r->reference }} · {{ $r->kindLabel() }} · {{ $r->toWarehouse?->name ?? '—' }}@if ($r->requested_at) · {{ $r->requested_at->format('j M') }}@endif</option>
                                @endforeach
                            </select>
                        </label>
                    @endif
                </div>

                @if ($request)
                    <div wire:key="req-{{ $request->id }}" class="panel p-4">
                        <h3 class="text-sm font-semibold text-gray-900 dark:text-white">{{ __(':ref asks for', ['ref' => $request->reference]) }}</h3>
                        <ul class="mt-2 divide-y divide-gray-100 dark:divide-gray-800 text-sm">
                            @foreach ($requestLines as $l)
                                <li class="py-1.5 flex justify-between gap-2">
                                    <span>{{ $l['product'] }}</span>
                                    <span @class(['whitespace-nowrap', 'text-green-700 font-medium' => $l['asked'] !== null && $l['scanned'] >= $l['asked'], 'text-gray-600 dark:text-gray-300' => $l['asked'] === null || $l['scanned'] < $l['asked']])>
                                        {{ $l['scanned'] }} / {{ $l['asked'] !== null ? rtrim(rtrim(number_format($l['asked'], 2, '.', ''), '0'), '.') : '—' }} {{ __('packs') }}
                                    </span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <x-tracking.scanner id="dispatch-reader" />
                <x-tracking.flash :flash="$flash" />
            </div>

            <div class="panel p-4 space-y-3">
                <h3 class="font-semibold text-gray-900 dark:text-white">{{ __('To dispatch') }}
                    <span class="text-sm font-normal text-gray-500">({{ count($items) }} {{ __('units') }}@if ($counted) · {{ array_sum($counted) }} {{ __('counted packs') }}@endif)</span></h3>

                {{-- Units, grouped by product --}}
                @foreach ($grouped as $product => $group)
                    <div wire:key="grp-{{ md5($product) }}" class="rounded-xl border border-dashed border-gray-200 dark:border-gray-800 p-3">
                        <div class="flex justify-between text-sm font-medium text-gray-900 dark:text-white">
                            <span><i class="fas fa-tag text-xs text-gray-400 mr-1"></i>{{ $product }}</span><span>× {{ $group->count() }}</span>
                        </div>
                        <div class="mt-1.5 flex flex-wrap gap-1">
                            @foreach ($group as $item)
                                <span wire:key="it-{{ $item['id'] }}" class="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-gray-100 dark:bg-gray-800 text-xs font-mono text-gray-700 dark:text-gray-200">
                                    {{ $item['code'] }}
                                    <button type="button" wire:click="remove({{ $item['id'] }})" class="text-gray-400 hover:text-red-600"><i class="fas fa-times"></i></button>
                                </span>
                            @endforeach
                        </div>
                    </div>
                @endforeach

                {{-- Counted products: no labels, just how many packs --}}
                @foreach ($counted as $pid => $n)
                    @php($cp = $countedProducts[$pid] ?? null)
                    <div wire:key="cnt-{{ $pid }}" class="flex items-center gap-2 rounded-xl border border-dashed border-amber-300 dark:border-amber-700 p-3">
                        <span class="flex-1 min-w-0 text-sm">
                            <span class="font-medium text-gray-900 dark:text-white">{{ $cp?->name }}</span>
                            <span class="ml-1 px-1.5 py-0.5 rounded text-[10px] font-semibold bg-amber-100 text-amber-800">{{ __('Counted') }}</span>
                            @if ($cp)<span class="block text-xs text-gray-500">{{ $n }} × {{ \App\Support\Quantity::format($cp->netQuantity(), $cp->baseUnit()) }} = {{ \App\Support\Quantity::format($n * $cp->netQuantity(), $cp->baseUnit()) }}</span>@endif
                        </span>
                        <input type="number" min="0" inputmode="numeric" value="{{ $n }}" wire:change="setCounted('{{ $pid }}', $event.target.value)" aria-label="{{ __('Packs') }}" class="form-field w-20 py-1 text-center">
                        <button type="button" wire:click="setCounted('{{ $pid }}', 0)" class="text-gray-400 hover:text-red-600" title="{{ __('Remove') }}"><i class="fas fa-times"></i></button>
                    </div>
                @endforeach

                @if (empty($items) && empty($counted))
                    <p class="py-6 text-center text-sm text-gray-500">{{ __('Scan the barcode on each unit you are sending. For counted products, scan the product barcode and set how many packs.') }}</p>
                @endif

                <textarea wire:model="note" rows="2" placeholder="{{ __('Note (optional)') }}" class="w-full form-field"></textarea>

                <button type="button" wire:click="dispatchTransfer" wire:loading.attr="disabled"
                    @disabled((empty($items) && empty($counted)) || ! $toWarehouseId)
                    class="btn-primary w-full">
                    <i class="fas fa-truck"></i>{{ __('Dispatch – mark as in transit') }}
                </button>
            </div>
        </div>
    </x-page-container>
</div>
